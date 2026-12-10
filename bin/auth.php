<?php

declare(strict_types=1);

use PaintRoom\Server\Auth;
use PaintRoom\Server\Storage;
use Workerman\Connection\TcpConnection;
use Workerman\Protocols\Http\Request;
use Workerman\Worker;

require dirname(__DIR__) . '/vendor/autoload.php';

/**
 * @param array<string,string> $form
 * @param array<string,string> $headers
 * @return array<string,mixed>
 */
function providerRequest(string $url, array $form, array $headers): array
{
    $headers += ['Accept' => 'application/json', 'User-Agent' => 'Paint-Room'];
    if ($form !== []) {
        $headers['Content-Type'] = 'application/x-www-form-urlencoded';
    }
    $lines = [];
    foreach ($headers as $name => $value) {
        $lines[] = "$name: $value";
    }
    $context = stream_context_create(['http' => [
        'method' => $form === [] ? 'GET' : 'POST', 'header' => $lines, 'content' => http_build_query($form),
        'follow_location' => 0, 'timeout' => 8,
    ]]);
    $body = @file_get_contents($url, false, $context);
    $data = is_string($body) ? json_decode($body, true) : null;
    return is_array($data) ? array_filter($data, 'is_string', ARRAY_FILTER_USE_KEY) : [];
}

$worker = new Worker('http://0.0.0.0:8081');
$worker->onWorkerStart = static function (Worker $worker): void {
    $auth = new Auth(new Storage(getenv('PAINT_DB') ?: '/data/paint.sqlite'),
        getenv('PAINT_ORIGIN') ?: 'https://paint-room.de', getenv('PAINT_CLIENT_ID') ?: '',
        getenv('PAINT_CLIENT_SECRET') ?: '', getenv('PAINT_ADMIN_GITHUB_ID') ?: '', providerRequest(...), [
            'google' => [getenv('PAINT_GOOGLE_CLIENT_ID') ?: '', getenv('PAINT_GOOGLE_CLIENT_SECRET') ?: ''],
            'facebook' => [getenv('PAINT_FACEBOOK_APP_ID') ?: '', getenv('PAINT_FACEBOOK_APP_SECRET') ?: ''],
        ]);
    $worker->onMessage = static function (TcpConnection $connection, Request $request) use ($auth): void {
        $connection->send($auth->handle($request)->header('Cache-Control', 'no-store')->header('Referrer-Policy', 'no-referrer'));
    };
};
Worker::runAll();
