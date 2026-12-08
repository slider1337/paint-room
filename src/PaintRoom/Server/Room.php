<?php

declare(strict_types=1);

namespace PaintRoom\Server;

use Closure;
use JsonException;

final class Room
{
    /** @var array<int, array{name: string, send: Closure(string): void}> */
    private array $members = [];

    /** @var list<string> Encoded strokes in drawing order. */
    private array $picture = [];

    /** @param Closure(string): void $send */
    public function receive(int $id, string $frame, Closure $send): void
    {
        try {
            $message = json_decode($frame, true, 8, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return;
        }

        if (!is_array($message)) {
            return;
        }

        $path = $message['path'] ?? null;
        $data = $message['data'] ?? null;
        if ($path === 'user/login') {
            $this->login($id, is_array($data) ? ($data['username'] ?? null) : null, $send);
            return;
        }

        if (!isset($this->members[$id])) {
            return;
        }

        if ($path === 'paint/clear') {
            $this->picture = [];
            $this->broadcast($id, self::message('paint/clear'));
        } elseif ($path === 'paint' && ($stroke = Stroke::parse($data)) !== null) {
            $paint = self::message('paint', [
                'username' => $this->members[$id]['name'],
                'type' => 'pencil',
                'positionStart' => $stroke->start,
                'positionEnd' => $stroke->end,
            ]);
            $this->picture[] = $paint;
            $this->broadcast($id, $paint);
        }
    }

    /** @param Closure(string): void $send */
    private function login(int $id, mixed $name, Closure $send): void
    {
        if (isset($this->members[$id]) || !is_string($name)
            || !preg_match('/\A[a-zA-Z0-9]{1,64}\z/', $name)
            || in_array($name, array_column($this->members, 'name'), true)
        ) {
            $send(self::message('text', ['text' => 'This username is not valid!']));
            return;
        }

        $this->members[$id] = ['name' => $name, 'send' => $send];
        $send(self::message('user/login', ['username' => $name]));
        foreach ($this->picture as $paint) {
            $send($paint);
        }
        $this->broadcast($id, self::message('user/add', ['username' => $name, 'isMe' => false]));
        foreach ($this->members as $otherId => $member) {
            $send(self::message('user/add', ['username' => $member['name'], 'isMe' => $id === $otherId]));
        }
    }

    public function leave(int $id): void
    {
        if (!isset($this->members[$id])) {
            return;
        }
        $name = $this->members[$id]['name'];
        unset($this->members[$id]);
        $this->broadcast($id, self::message('user/remove', ['username' => $name]));
    }

    private function broadcast(int $except, string $message): void
    {
        foreach ($this->members as $id => $member) {
            if ($id !== $except) {
                ($member['send'])($message);
            }
        }
    }

    /** @param array<string, mixed>|null $data */
    private static function message(string $path, ?array $data = null): string
    {
        return json_encode(['path' => $path, 'data' => $data], JSON_THROW_ON_ERROR);
    }
}
