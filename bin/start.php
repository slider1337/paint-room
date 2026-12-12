<?php

declare(strict_types=1);

use PaintRoom\Server\Auth;
use PaintRoom\Server\Room;
use PaintRoom\Server\Rooms;
use PaintRoom\Server\Storage;
use Workerman\Connection\TcpConnection;
use Workerman\Protocols\Http\Request;
use Workerman\Worker;

require dirname(__DIR__) . '/vendor/autoload.php';

if (($argc ?? 1) === 1) {
    Worker::$command = 'start';
}

TcpConnection::$defaultMaxPackageSize = 16384;
$worker = new Worker('websocket://' . (getenv('PAINT_LISTEN') ?: '0.0.0.0:8080'));
$worker->name = 'Paint Room';
$worker->onWorkerStart = static function (Worker $worker): void {
    $storage = new Storage(getenv('PAINT_DB') ?: '/data/paint.sqlite');
    $storage->query('DELETE FROM presence');
    $rooms = [];
    $directory = new Rooms($storage);
    $admin = getenv('PAINT_ADMIN_GITHUB_ID') ?: '';
    $sessions = [];
    $worker->onWebSocketConnect = static function (TcpConnection $client, Request $request) use ($storage, $directory, $admin, &$rooms, &$sessions): void {
        if (count($sessions) >= 256) {
            $client->close("HTTP/1.1 503 Service Unavailable\r\nConnection: close\r\n\r\n",true);
            return;
        }
        if (preg_match('~^/live/(main|[a-f0-9]{24})/socket$~D',$request->path(),$match)) {
            $roomId = $match[1];
            if ($directory->liveTitle($roomId) === null) {
                $client->close("HTTP/1.1 404 Not Found\r\nConnection: close\r\n\r\n",true);
                return;
            }
            if (count(array_keys(array_column($sessions,1),$roomId,true)) >= 32) {
                $client->close("HTTP/1.1 503 Service Unavailable\r\nConnection: close\r\n\r\n",true);
                return;
            }
            $rooms[$roomId] ??= new Room($storage,$roomId);
            $sessions[$client->id] = [null,$roomId];
            return;
        }
        $roomId = 'main';
        if (preg_match('~^/rooms/(main|[a-f0-9]{24})/socket$~D',$request->path(),$match)) {
            $roomId = $match[1];
        } elseif (!in_array($request->path(), ['/paintroom', '/wss2/paintroom'], true)) {
            $client->close("HTTP/1.1 404 Not Found\r\nConnection: close\r\n\r\n", true);
            return;
        }
        $token = $request->cookie(Auth::SESSION);
        $account = is_string($token) ? $storage->account($token,$admin) : null;
        if (!is_string($token) || $account === null) {
            $client->close("HTTP/1.1 401 Unauthorized\r\nConnection: close\r\n\r\n", true);
            return;
        }
        if ($directory->role($roomId,$account) === null) {
            $client->close("HTTP/1.1 403 Forbidden\r\nConnection: close\r\n\r\n", true);
            return;
        }
        if (count(array_keys(array_column($sessions,1),$roomId,true)) >= 32) {
            $client->close("HTTP/1.1 503 Service Unavailable\r\nConnection: close\r\n\r\n",true);
            return;
        }
        $rooms[$roomId] ??= new Room($storage,$roomId);
        $sessions[$client->id] = [$token,$roomId];
    };
    $worker->onMessage = static function (TcpConnection $client, string $frame) use (&$rooms, $storage, $admin, &$sessions): void {
        if (!isset($sessions[$client->id])) {
            $client->close();
            return;
        }
        [$token,$roomId] = $sessions[$client->id];
        $room = $rooms[$roomId];
        if ($token === null) {
            if (preg_match('/^next:([0-9]+)$/D',$frame,$match)) {
                $room->nextPart($client->id,(int)$match[1]);
            } elseif ($frame === 'watch' || $frame === 'watch-delta') {
                if (!$room->watch($client->id,static function (string $message) use ($client): void {
                    if ($client->send($message) === false) {
                        $client->close();
                    }
                },$frame === 'watch-delta')) {
                    $client->close();
                }
            }
            return;
        }
        $account = $storage->account($token,$admin);
        if ($account === null) {
            $room->leave($client->id);
            $client->close();
            return;
        }
        $room->receive($client->id, $frame, $account, static function (string $message) use ($client,$storage,$token,$admin): void {
            if ($storage->account($token,$admin) === null || $client->send($message) === false) {
                $client->close();
            }
        });
    };
    $worker->onClose = static function (TcpConnection $client) use (&$rooms, &$sessions): void {
        if (isset($sessions[$client->id])) {
            $roomId = $sessions[$client->id][1];
            unset($sessions[$client->id]);
            $rooms[$roomId]->leave($client->id);
            if (!in_array($roomId,array_column($sessions,1),true)) {
                unset($rooms[$roomId]);
            }
        }
    };
};

Worker::runAll();
