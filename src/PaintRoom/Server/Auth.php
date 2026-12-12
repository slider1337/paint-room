<?php

declare(strict_types=1);

namespace PaintRoom\Server;

use Closure;
use Workerman\Protocols\Http\Request;
use Workerman\Protocols\Http\Response;

final readonly class Auth
{
    public const string SESSION = '__Host-paint-session';
    private const string FLOW = '__Host-paint-flow';

    private const PROVIDERS = [
        'github' => ['https://github.com/login/oauth/authorize', 'https://github.com/login/oauth/access_token', 'https://api.github.com/user'],
        'google' => ['https://accounts.google.com/o/oauth2/v2/auth', 'https://oauth2.googleapis.com/token', 'https://openidconnect.googleapis.com/v1/userinfo'],
        'facebook' => ['https://www.facebook.com/v27.0/dialog/oauth', 'https://graph.facebook.com/v27.0/oauth/access_token', 'https://graph.facebook.com/v27.0/me?fields=id,name,email'],
    ];

    /** @param array<string,array{string,string}> $credentials
     * @param Closure(string, array<string,string>, array<string,string>):array<string,mixed> $fetch */
    public function __construct(
        private Storage $storage,
        private string $origin,
        private string $clientId,
        private string $secret,
        private string $adminId,
        private Closure $fetch,
        private array $credentials = [],
        private ?EmailAccess $email = null,
    ) {
    }

    public function handle(Request $request): Response
    {
        try {
            return $this->dispatch($request);
        } catch (\DomainException $error) {
            return new Response(429, ['Retry-After'=>'60'], $error->getMessage());
        }
    }

    private function dispatch(Request $request): Response
    {
        $path = $request->path();
        $session = $request->cookie(self::SESSION);
        $session = is_string($session) ? $session : '';
        if ($path === '/auth/session' && $request->method() === 'GET') {
            return new Response(200, ['Content-Type' => 'application/json'], json_encode(
                $this->storage->account($session, $this->adminId), JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR
            ));
        }
        if ($path==='/auth/invitation' && $request->method()==='POST') {
            $actor=$this->storage->account($session,$this->adminId);
            if ($actor===null || $request->header('origin')!==$this->origin) {
                return new Response(403);
            }
            $token=$request->post('token');
            try {
                $id=(new Rooms($this->storage))->redeem($actor,is_string($token) ? $token : '');
                return new Response(200,['Content-Type'=>'application/json'],json_encode(['id'=>$id],JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR));
            } catch (\DomainException) {
                return new Response(410,[],'Diese Einladung ist abgelaufen oder ungültig.');
            }
        }
        if ($path === '/auth/rooms' && in_array($request->method(),['GET','POST'],true)) {
            $actor = $this->storage->account($session,$this->adminId);
            $rooms = new Rooms($this->storage);
            if ($request->method() === 'GET') {
                return new Response(200,['Content-Type'=>'application/json'],json_encode($rooms->directory($actor),JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR));
            }
            if ($actor === null || $request->header('origin') !== $this->origin) {
                return new Response(403);
            }
            $name = $request->post('name');
            try {
                $id = $rooms->create($actor,is_string($name) ? $name : '',$request->post('visibility')==='public');
                if ($request->post('visibility') === 'link') {
                    $this->storage->query('UPDATE rooms SET public=2 WHERE id=?',[$id]);
                }
                return new Response(201,['Content-Type'=>'application/json'],json_encode(['id'=>$id],JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR));
            } catch (\DomainException $error) {
                return new Response(400,[],$error->getMessage());
            }
        }
        if ($request->method()==='GET' && preg_match('~^/auth/snapshot/(main|[a-f0-9]{24})/(current|[0-9]+)$~D',$path,$match)) {
            $actor=$this->storage->account($session,$this->adminId);
            if ($actor===null || !in_array((new Rooms($this->storage))->role($match[1],$actor),['admin','artist'],true)) {
                return new Response(403);
            }
            $image=$match[2]==='current' ? (new Preview($this->storage))->image($match[1]) : (new Snapshots($this->storage))->thumbnail($match[1],(int)$match[2]);
            return $image===null ? new Response(404) : new Response(200,['Content-Type'=>'image/webp'],$image);
        }
        if ($request->method()==='GET' && preg_match('~^/auth/preview/(main|[a-f0-9]{24})$~D',$path,$match)) {
            $rooms = new Rooms($this->storage);
            $actor = $this->storage->account($session,$this->adminId);
            if ($rooms->liveTitle($match[1])===null && ($actor===null || $rooms->role($match[1],$actor)===null)) {
                return new Response(404);
            }
            return new Response(200,['Content-Type'=>'image/webp'],(new Preview($this->storage))->image($match[1]));
        }
        if (str_starts_with($path,'/auth/email/') && $request->method()==='POST' && $this->email !== null) {
            if ($request->header('origin') !== $this->origin) {
                return new Response(403);
            }
            $fields = [];
            foreach (['email','password','token','name','consent'] as $key) {
                $value = $request->post($key);
                $fields[$key] = is_string($value) ? $value : '';
            }
            try {
                $token = $this->email->submit(substr($path,12),$fields);
            } catch (\DomainException $error) {
                return new Response(400,[], $error->getMessage());
            }
            $reply = new Response(204);
            return $token === null ? $reply : self::cookie($reply,self::SESSION,$token,86400);
        }
        if ($path === '/auth/logout' && $request->method() === 'POST') {
            if ($request->header('origin') !== $this->origin) {
                return new Response(403);
            }
            $this->storage->logout($session);
            return self::cookie(new Response(204), self::SESSION, '', 0);
        }
        $clients = ['github' => [$this->clientId, $this->secret]] + $this->credentials;
        if ($path === '/auth/providers' && $request->method() === 'GET') {
            $enabled = array_keys(array_filter($clients, static fn (array $pair): bool => $pair[0] !== '' && $pair[1] !== ''));
            return new Response(200, ['Content-Type' => 'application/json'], json_encode($enabled, JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR));
        }
        if ($request->method() !== 'GET' || !preg_match('~^/auth/(login|callback)(?:/(google|facebook))?$~D', $path, $parts)) {
            return new Response(404);
        }
        $provider = $parts[2] ?? 'github';
        [$clientId, $secret] = $clients[$provider] ?? ['', ''];
        if ($clientId === '' || $secret === '') {
            return new Response(503, [], 'This sign-in provider is unavailable.');
        }
        [$authorize, $exchange, $profile] = self::PROVIDERS[$provider];
        $callback = $this->origin . '/auth/callback' . ($provider === 'github' ? '' : '/' . $provider);
        if ($parts[1] === 'login') {
            if ($request->header('host') !== parse_url($this->origin, PHP_URL_HOST)) {
                return new Response(302, ['Location' => $this->origin . $path]);
            }
            $verifier = bin2hex(random_bytes(32));
            $state = time() . '.' . $verifier;
            $parameters = ['client_id' => $clientId, 'redirect_uri' => $callback, 'response_type' => 'code',
                'state' => hash_hmac('sha256', $provider . ':' . $state, $secret)];
            if ($provider !== 'facebook') {
                $parameters['code_challenge'] = rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '=');
                $parameters['code_challenge_method'] = 'S256';
            }
            if ($provider !== 'github') {
                $parameters['scope'] = $provider === 'google' ? 'openid profile email' : 'public_profile email';
            }
            return self::cookie(new Response(302, ['Location' => $authorize . '?' . http_build_query($parameters)]), self::FLOW, $state, 600);
        }
        $flow = $request->cookie(self::FLOW);
        $state = $request->get('state');
        $code = $request->get('code');
        if (!is_string($flow) || !preg_match('/\A([0-9]+)\.([a-f0-9]{64})\z/', $flow, $matches)
            || (int) $matches[1] < time() - 600 || !is_string($code) || $code === '' || !is_string($state)
            || !hash_equals(hash_hmac('sha256', $provider . ':' . $flow, $secret), $state)) {
            return new Response(400, [], 'Login expired or cancelled. Return to the room and try again.');
        }
        $form = ['client_id' => $clientId, 'client_secret' => $secret, 'code' => $code, 'redirect_uri' => $callback];
        if ($provider !== 'facebook') {
            $form['code_verifier'] = $matches[2];
        }
        if ($provider === 'google') {
            $form['grant_type'] = 'authorization_code';
        }
        $result = ($this->fetch)($exchange, $form, []);
        $bearer = $result['access_token'] ?? null;
        if (!is_string($bearer) || $bearer === '' || strpbrk($bearer, "\r\n") !== false) {
            return new Response(502, [], 'Sign-in failed. Please try again.');
        }
        if ($provider === 'facebook') {
            $profile .= '&appsecret_proof=' . hash_hmac('sha256', $bearer, $secret);
        }
        $user = ($this->fetch)($profile, [], ['Authorization' => 'Bearer ' . $bearer]);
        $subject = $user[$provider === 'google' ? 'sub' : 'id'] ?? null;
        $name = $user[$provider === 'github' ? 'login' : 'name'] ?? null;
        if ($provider === 'github' && is_int($subject) && $subject > 0) {
            $subject = (string) $subject;
        }
        if (!is_string($subject) || $subject === '' || !is_string($name) || trim($name) === '') {
            return new Response(502, [], 'Account details unavailable. Please try again.');
        }
        $email = $user['email'] ?? null;
        if ($provider === 'facebook' && $this->email !== null && is_string($email) && filter_var($email,FILTER_VALIDATE_EMAIL)
            && !$this->storage->query('SELECT 1 FROM linked_providers WHERE provider=? AND subject=?',[$provider,$subject])->fetchColumn()) {
            try {
                $this->email->confirmProvider($subject,$name,$email);
            } catch (\RuntimeException) {
                return new Response(503,[],'Bestätigungsmail konnte nicht versendet werden.');
            }
            return self::cookie(new Response(303,['Location'=>'/#confirm-facebook']),self::FLOW,'',0);
        }
        $verified = $provider === 'google' && ($user['email_verified'] ?? false) === true && is_string($email) && filter_var($email,FILTER_VALIDATE_EMAIL);
        $token = $this->storage->signInWithProvider($provider, $subject, $name,$verified ? $email : null);
        $this->storage->logout($session);
        $redirect = self::cookie(new Response(303, ['Location' => '/']), self::FLOW, '', 0);
        return self::cookie($redirect, self::SESSION, $token, 86400);
    }

    private static function cookie(Response $response, string $key, string $value, int $seconds): Response
    {
        return $response->cookie($key, $value, $seconds, '/', '', true, true, 'Lax');
    }
}
