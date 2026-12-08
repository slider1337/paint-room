<?php

declare(strict_types=1);

use PaintRoom\Server\Room;
use Workerman\Connection\TcpConnection;
use Workerman\Protocols\Http\Request;
use Workerman\Worker;

require dirname(__DIR__) . '/vendor/autoload.php';

if (($argc ?? 1) === 1) {
    Worker::$command = 'start';
}

$room = new Room();
$worker = new Worker('websocket://' . (getenv('PAINT_LISTEN') ?: '0.0.0.0:8080'));
$worker->name = 'Paint Room';
$worker->onWebSocketConnect = static function (TcpConnection $client, Request $request): void {
    if (!in_array($request->path(), ['/paintroom', '/wss2/paintroom'], true)) {
        $client->close("HTTP/1.1 404 Not Found\r\nConnection: close\r\n\r\n", true);
    }
};
$worker->onMessage = static function (TcpConnection $client, string $frame) use ($room): void {
    $room->receive($client->id, $frame, static function (string $message) use ($client): void {
        $client->send($message);
    });
};
$worker->onClose = static function (TcpConnection $client) use ($room): void {
    $room->leave($client->id);
};

Worker::runAll();
