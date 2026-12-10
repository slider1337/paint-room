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

    /** @param Closure(string, array<string,string>, array<string,string>):array<string,mixed> $fetch */
    public function __construct(
        private Storage $storage,
        private string $origin,
        private string $clientId,
        private string $secret,
        private string $adminId,
        private Closure $fetch,
    ) {
    }

    public function handle(Request $request): Response
    {
        $path = $request->path();
        $session = $request->cookie(self::SESSION);
        $session = is_string($session) ? $session : '';
        if ($path === '/auth/session' && $request->method() === 'GET') {
            return new Response(200, ['Content-Type' => 'application/json'], json_encode(
                $this->storage->account($session, $this->adminId), JSON_THROW_ON_ERROR
            ));
        }
        if ($path === '/auth/logout' && $request->method() === 'POST') {
            if ($request->header('origin') !== $this->origin) {
                return new Response(403);
            }
            $this->storage->logout($session);
            return self::cookie(new Response(204), self::SESSION, '', 0);
        }
        if ($request->method() !== 'GET' || !in_array($path, ['/auth/login', '/auth/callback'], true)) {
            return new Response(404);
        }
        if ($this->clientId === '' || $this->secret === '') {
            return new Response(503, [], 'GitHub login has not been configured.');
        }
        $callback = $this->origin . '/auth/callback';
        if ($path === '/auth/login') {
            if ($request->header('host') !== parse_url($this->origin, PHP_URL_HOST)) {
                return new Response(302, ['Location' => $this->origin . '/auth/login']);
            }
            $verifier = bin2hex(random_bytes(32));
            $state = time() . '.' . $verifier;
            $url = 'https://github.com/login/oauth/authorize?' . http_build_query([
                'client_id' => $this->clientId, 'redirect_uri' => $callback,
                'state' => hash_hmac('sha256', $state, $this->secret),
                'code_challenge' => rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '='),
                'code_challenge_method' => 'S256',
            ]);
            return self::cookie(new Response(302, ['Location' => $url]), self::FLOW, $state, 600);
        }
        $flow = $request->cookie(self::FLOW);
        $state = $request->get('state');
        $code = $request->get('code');
        if (!is_string($flow) || !preg_match('/\A([0-9]+)\.([a-f0-9]{64})\z/', $flow, $matches)
            || (int) $matches[1] < time() - 600 || !is_string($code) || $code === '' || !is_string($state)
            || !hash_equals(hash_hmac('sha256', $flow, $this->secret), $state)) {
            return new Response(400, [], 'Login expired or cancelled. Return to the room and try again.');
        }
        $result = ($this->fetch)('https://github.com/login/oauth/access_token', [
            'client_id' => $this->clientId, 'client_secret' => $this->secret, 'code' => $code,
            'redirect_uri' => $callback, 'code_verifier' => $matches[2],
        ], []);
        $bearer = $result['access_token'] ?? null;
        if (!is_string($bearer) || $bearer === '' || strpbrk($bearer, "\r\n") !== false) {
            return new Response(502, [], 'GitHub login failed. Please try again.');
        }
        $user = ($this->fetch)('https://api.github.com/user', [], ['Authorization' => 'Bearer ' . $bearer]);
        if (!is_int($user['id'] ?? null) || $user['id'] < 1 || !is_string($user['login'] ?? null) || $user['login'] === '') {
            return new Response(502, [], 'GitHub account unavailable. Please try again.');
        }
        $token = $this->storage->signIn($user['id'], $user['login']);
        $this->storage->logout($session);
        $redirect = self::cookie(new Response(303, ['Location' => '/']), self::FLOW, '', 0);
        return self::cookie($redirect, self::SESSION, $token, 86400);
    }

    private static function cookie(Response $response, string $key, string $value, int $seconds): Response
    {
        return $response->cookie($key, $value, $seconds, '/', '', true, true, 'Lax');
    }
}
