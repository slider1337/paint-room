<?php

declare(strict_types=1);

use PaintRoom\Server\Room;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class RoomTest extends TestCase
{
    private Room $room;

    /** @var array<int, list<mixed>> */
    private array $messages = [];

    protected function setUp(): void
    {
        $this->room = new Room();
    }

    private function send(int $id, string $frame): void
    {
        $this->room->receive($id, $frame, function (string $reply) use ($id): void {
            $this->messages[$id][] = json_decode($reply, true, flags: JSON_THROW_ON_ERROR);
        });
    }

    private function login(int $id, string $name): void
    {
        $this->send($id, json_encode(['path' => 'user/login', 'data' => ['username' => $name]], JSON_THROW_ON_ERROR));
    }

    /** @return array{path: string, data: array<string, mixed>} */
    private function stroke(int $x, string $name = 'Alice'): array
    {
        return ['path' => 'paint', 'data' => [
            'username' => $name, 'type' => 'pencil',
            'positionStart' => ['x' => $x, 'y' => 3.5],
            'positionEnd' => ['x' => 42, 'y' => 0],
        ]];
    }

    public function testMembershipAndDisconnect(): void
    {
        $this->login(1, 'Alice');
        $this->login(2, 'Bob2');
        self::assertSame([
            ['path' => 'user/login', 'data' => ['username' => 'Alice']],
            ['path' => 'user/add', 'data' => ['username' => 'Alice', 'isMe' => true]],
            ['path' => 'user/add', 'data' => ['username' => 'Bob2', 'isMe' => false]],
        ], $this->messages[1]);
        self::assertSame([
            ['path' => 'user/login', 'data' => ['username' => 'Bob2']],
            ['path' => 'user/add', 'data' => ['username' => 'Alice', 'isMe' => false]],
            ['path' => 'user/add', 'data' => ['username' => 'Bob2', 'isMe' => true]],
        ], $this->messages[2]);
        $this->messages = [];
        $this->room->leave(1);
        $this->room->leave(1);
        self::assertSame([2 => [['path' => 'user/remove', 'data' => ['username' => 'Alice']]]], $this->messages);
        $this->login(3, 'Alice');
        self::assertSame(['path' => 'user/login', 'data' => ['username' => 'Alice']], $this->messages[3][0]);
    }

    public function testInvalidAndDuplicateLoginsLeaveMembershipIntact(): void
    {
        $this->login(1, 'Alice');
        $this->messages = [];
        foreach (['Alice', '', '<script>', "Bob\n", str_repeat('x', 65)] as $name) {
            $this->login(2, $name);
        }
        $this->send(2, '{"path":"user/login","data":{"username":1}}');
        $this->login(1, 'Bob');
        $error = ['path' => 'text', 'data' => ['text' => 'This username is not valid!']];
        self::assertSame([2 => array_fill(0, 6, $error), 1 => [$error]], $this->messages);
        $this->login(2, 'Bob');
        self::assertCount(2, $this->messages[1]);
    }

    public function testPaintIsAttributedByServerAndReplayedInOrderWithoutEcho(): void
    {
        $this->login(1, 'Alice');
        $this->login(2, 'Bob');
        $this->messages = [];
        foreach ([1, 2] as $x) {
            $this->send(1, json_encode($this->stroke($x, 'Fake'), JSON_THROW_ON_ERROR));
        }
        $this->send(9, '{"path":"paint/clear"}');
        self::assertSame([2 => [$this->stroke(1), $this->stroke(2)]], $this->messages);
        $this->login(3, 'Carol');
        self::assertSame([$this->stroke(1), $this->stroke(2)], array_slice($this->messages[3], 1, 2));
    }

    public function testClearAlsoResetsReplay(): void
    {
        $this->login(1, 'Alice');
        $this->login(2, 'Bob');
        $this->send(1, json_encode($this->stroke(4), JSON_THROW_ON_ERROR));
        $this->messages = [];
        $this->send(2, '{"path":"paint/clear"}');
        self::assertSame([1 => [['path' => 'paint/clear', 'data' => null]]], $this->messages);
        $this->login(3, 'Carol');
        self::assertCount(4, $this->messages[3]);
    }

    /** @return iterable<array{string}> */
    public static function invalidFrames(): iterable
    {
        foreach (['{', 'null', '[]', '{"path":"system/connection/close"}', '{"path":"paint"}',
            '{"path":"paint","data":{"type":"image"}}', '{"path":"paint","data":{"type":"pencil"}}',
            '{"path":"paint","data":{"type":"pencil","positionStart":{"x":1,"y":0},"positionEnd":{"x":1e999,"y":0}}}',
            '{"path":"paint","data":{"type":"pencil","positionStart":{"x":"x","y":0},"positionEnd":{"x":1,"y":0}}}',
        ] as $frame) {
            yield [$frame];
        }
    }

    #[DataProvider('invalidFrames')]
    public function testInvalidFramesCannotChangeTheRoom(string $frame): void
    {
        $this->login(1, 'Alice');
        $this->login(2, 'Bob');
        $this->messages = [];
        $this->send(1, $frame);
        $this->send(9, json_encode($this->stroke(1), JSON_THROW_ON_ERROR));
        self::assertSame([], $this->messages);
        $this->login(3, 'Carol');
        self::assertCount(4, $this->messages[3]);
    }
}
