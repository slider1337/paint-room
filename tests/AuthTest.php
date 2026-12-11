<?php

declare(strict_types=1);

use PaintRoom\Server\Auth;
use PaintRoom\Server\Storage;
use PHPUnit\Framework\TestCase;
use Workerman\Protocols\Http\Request;

final class AuthTest extends TestCase
{
    private function request(string $path, string $cookie = '', string $method = 'GET', string $origin = 'https://paint-room.de'): Request
    {
        return new Request("$method $path HTTP/1.1\r\nHost: paint-room.de\r\nOrigin: $origin\r\nCookie: $cookie\r\n\r\n");
    }

    private function capture(string $pattern, string $input): string
    {
        if (preg_match($pattern, $input, $matches) !== 1 || !isset($matches[1])) {
            self::fail('Missing OAuth response parameter');
        }
        return $matches[1];
    }

    public function testOAuthCallbackAndLogout(): void
    {
        $storage = new Storage(':memory:');
        $reply = [];
        $auth = new Auth($storage, 'https://paint-room.de', 'client', 'secret', '42',
            static function (string $url, array $form, array $headers) use (&$reply): array {
                if ($url === 'https://api.github.com/user') {
                    self::assertSame('Bearer token', $headers['Authorization']);
                    return ['id' => 42, 'login' => 'Alice'];
                }
                self::assertSame('code', $form['code']);
                self::assertMatchesRegularExpression('/^[a-f0-9]{64}$/', $form['code_verifier']);
                return $reply;
            });
        $login = (string) $auth->handle($this->request('/auth/login'));
        $flow = $this->capture('/Set-Cookie: (__Host-paint-flow=[^;]+)/i', $login);
        $state = $this->capture('/state=([a-f0-9]{64})/', $login);
        $callback = $this->request('/auth/callback?code=code&state=' . $state, $flow);
        self::assertSame(400, $auth->handle($this->request('/auth/callback?code=code&state=wrong', $flow))->getStatusCode());
        self::assertSame(502, $auth->handle($callback)->getStatusCode());
        $reply = ['access_token' => 'token'];
        $response = $auth->handle($callback);
        self::assertSame(303, $response->getStatusCode());
        $session = $this->capture('/Set-Cookie: (__Host-paint-session=[^;]+)/i', (string) $response);
        $me = $this->request('/auth/session', $session);
        self::assertSame('{"id":1,"name":"Alice","superadmin":true}', $auth->handle($me)->rawBody());
        self::assertSame(403, $auth->handle($this->request('/auth/logout', $session, 'POST', 'https://example.org'))->getStatusCode());
        self::assertSame(404, $auth->handle($this->request('/auth/logout', $session))->getStatusCode());
        self::assertSame(204, $auth->handle($this->request('/auth/logout', $session, 'POST'))->getStatusCode());
        self::assertSame('null', $auth->handle($me)->rawBody());
    }

    public function testGoogleAndFacebookCallbacksKeepSeparateStableIdentities(): void
    {
        $storage = new Storage(':memory:');
        $github = $storage->account($storage->signIn(42, 'Alex'), '42');
        self::assertNotNull($github);
        $name = 'Alex';
        $auth = new Auth($storage, 'https://paint-room.de', '', '', '42',
            static function (string $url, array $form, array $headers) use (&$name): array {
                if ($form !== []) {
                    self::assertSame('code', $form['code']);
                    if ($url === 'https://oauth2.googleapis.com/token') {
                        self::assertSame('authorization_code', $form['grant_type']);
                        self::assertArrayHasKey('code_verifier', $form);
                    } else {
                        self::assertSame('https://graph.facebook.com/v27.0/oauth/access_token', $url);
                    }
                    return ['access_token' => 'test'];
                }
                self::assertSame('Bearer test', $headers['Authorization']);
                if ($url === 'https://openidconnect.googleapis.com/v1/userinfo') {
                    return ['sub' => '42', 'name' => $name];
                }
                self::assertStringStartsWith('https://graph.facebook.com/v27.0/me?fields=id,name,email&appsecret_proof=', $url);
                return ['id' => '42', 'name' => $name];
            }, ['google' => ['google-client','secret'], 'facebook' => ['facebook-client','secret']]);
        self::assertSame('["google","facebook"]', $auth->handle($this->request('/auth/providers'))->rawBody());
        self::assertSame(503, $auth->handle($this->request('/auth/login'))->getStatusCode());
        $ids = [];
        foreach (['google','facebook','google','facebook'] as $provider) {
            $login = (string) $auth->handle($this->request('/auth/login/' . $provider));
            $state = $this->capture('/state=([a-f0-9]{64})/', $login);
            $cookie = $this->capture('/Set-Cookie: (__Host-paint-flow=[^;]+)/i', $login);
            $query = '?code=code&state=' . $state;
            $other = $provider === 'google' ? 'facebook' : 'google';
            self::assertSame(400, $auth->handle($this->request('/auth/callback/' . $other . $query, $cookie))->getStatusCode());
            $result = $auth->handle($this->request('/auth/callback/' . $provider . $query, $cookie));
            self::assertSame(303, $result->getStatusCode());
            $token = $this->capture('/Set-Cookie: __Host-paint-session=([^;]+)/i', (string) $result);
            $account = $storage->account($token, '42');
            self::assertNotNull($account);
            self::assertFalse($account['superadmin']);
            self::assertSame($name, $account['name']);
            self::assertNotSame($github['id'], $account['id']);
            if (isset($ids[$provider])) {
                self::assertSame($ids[$provider], $account['id']);
            }
            $ids[$provider] = $account['id'];
            if (count($ids) === 2) {
                $name = 'New display name';
            }
        }
        self::assertCount(2, array_unique($ids));
    }
}
