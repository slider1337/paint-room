<?php

declare(strict_types=1);

use PaintRoom\Server\Auth;
use PaintRoom\Server\Room;
use PaintRoom\Server\Storage;
use Workerman\Connection\TcpConnection;
use Workerman\Protocols\Http\Request;
use Workerman\Worker;

require dirname(__DIR__) . '/vendor/autoload.php';

if (($argc ?? 1) === 1) {
    Worker::$command = 'start';
}

$worker = new Worker('websocket://' . (getenv('PAINT_LISTEN') ?: '0.0.0.0:8080'));
$worker->name = 'Paint Room';
$worker->onWorkerStart = static function (Worker $worker): void {
    $storage = new Storage(getenv('PAINT_DB') ?: '/data/paint.sqlite');
    $room = new Room($storage);
    $sessions = [];
    $worker->onWebSocketConnect = static function (TcpConnection $client, Request $request) use ($storage, &$sessions): void {
        if (!in_array($request->path(), ['/paintroom', '/wss2/paintroom', '/rooms/main/socket'], true)) {
            $client->close("HTTP/1.1 404 Not Found\r\nConnection: close\r\n\r\n", true);
            return;
        }
        $token = $request->cookie(Auth::SESSION);
        if (!is_string($token) || $storage->account($token, '') === null) {
            $client->close("HTTP/1.1 401 Unauthorized\r\nConnection: close\r\n\r\n", true);
            return;
        }
        $sessions[$client->id] = $token;
    };
    $worker->onMessage = static function (TcpConnection $client, string $frame) use ($room, $storage, &$sessions): void {
        $account = $storage->account($sessions[$client->id] ?? '', '');
        if ($account === null) {
            $room->leave($client->id);
            $client->close();
            return;
        }
        $room->receive($client->id, $frame, $account['name'], static function (string $message) use ($client): void {
            if ($client->send($message) === false) {
                $client->close();
            }
        });
    };
    $worker->onClose = static function (TcpConnection $client) use ($room, &$sessions): void {
        unset($sessions[$client->id]);
        $room->leave($client->id);
    };
};

Worker::runAll();
