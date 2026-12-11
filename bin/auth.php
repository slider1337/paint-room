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
    $storage = new Storage(getenv('PAINT_DB') ?: '/data/paint.sqlite');
    $origin = getenv('PAINT_ORIGIN') ?: 'https://paint-room.de';
    $email = new \PaintRoom\Server\EmailAccess($storage,static function (string $address,string $kind,string $token) use ($origin): void {
        $key = getenv('BREVO_API_KEY');
        $sender = getenv('BREVO_SENDER_EMAIL');
        if (!$key || !$sender) {
            throw new RuntimeException('Brevo ist nicht eingerichtet.');
        }
        $subject = $kind === 'verify' ? 'E-Mail-Adresse bestätigen' : 'Passwort zurücksetzen';
        $payload = ['sender'=>['email'=>$sender,'name'=>'Paint Room'],'to'=>[['email'=>$address]],
            'subject'=>'Paint Room · '.$subject,'textContent'=>$subject.":\n".$origin.'/#'.$kind.'='.$token];
        $context = stream_context_create(['http'=>['method'=>'POST','timeout'=>8,'follow_location'=>0,
            'header'=>['Content-Type: application/json','api-key: '.$key],'content'=>json_encode($payload,JSON_THROW_ON_ERROR)]]);
        if (@file_get_contents('https://api.brevo.com/v3/smtp/email',false,$context) === false) {
            throw new RuntimeException('Brevo-Versand fehlgeschlagen.');
        }
    });
    $auth = new Auth($storage,
        getenv('PAINT_ORIGIN') ?: 'https://paint-room.de', getenv('PAINT_CLIENT_ID') ?: '',
        getenv('PAINT_CLIENT_SECRET') ?: '', getenv('PAINT_ADMIN_GITHUB_ID') ?: '', providerRequest(...), [
            'google' => [getenv('PAINT_GOOGLE_CLIENT_ID') ?: '', getenv('PAINT_GOOGLE_CLIENT_SECRET') ?: ''],
            'facebook' => [getenv('PAINT_FACEBOOK_APP_ID') ?: '', getenv('PAINT_FACEBOOK_APP_SECRET') ?: ''],
        ], $email);
    $worker->onMessage = static function (TcpConnection $connection, Request $request) use ($auth): void {
        $connection->send($auth->handle($request)->header('Cache-Control', 'no-store')->header('Referrer-Policy', 'no-referrer'));
    };
};
Worker::runAll();
