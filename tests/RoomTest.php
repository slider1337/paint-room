<?php

declare(strict_types=1);

use PaintRoom\Server\Room;
use PaintRoom\Server\Storage;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class RoomTest extends TestCase
{
    private Room $room;
    private Storage $storage;

    /** @var array<int,string> */
    private array $names = [];

    /** @var array<int,int> */
    private array $accounts = [];

    /** @var array<int, list<mixed>> */
    private array $messages = [];

    protected function setUp(): void
    {
        $this->storage = new Storage(':memory:');
        $this->room = new Room($this->storage);
    }

    private function send(int $id, string $frame): void
    {
        $this->room->receive($id, $frame, ['id' => $this->accounts[$id] ?? $id, 'name' => $this->names[$id] ?? 'Unknown', 'superadmin' => $id === 2], function (string $reply) use ($id): void {
            $this->messages[$id][] = json_decode($reply, true, flags: JSON_THROW_ON_ERROR);
        });
    }

    private function login(int $id, string $name): void
    {
        $this->names[$id] = $name;
        $this->send($id, '{"path":"user/login","data":{"username":"forged"}}');
    }

    /** @return array{path: string, data: array<string, mixed>} */
    private function stroke(int $x, string $name = 'Alice'): array
    {
        return ['path' => 'paint', 'data' => [
            'username' => $name, 'type' => 'pencil', 'color' => (new \PaintRoom\Server\Rooms($this->storage))->color('main',1),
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
            ['path' => 'user/add', 'data' => ['username' => 'Alice', 'account' => 1, 'isMe' => true]],
            ['path' => 'user/add', 'data' => ['username' => 'Bob2', 'account' => 2, 'isMe' => false]],
        ], $this->messages[1]);
        self::assertSame([
            ['path' => 'user/login', 'data' => ['username' => 'Bob2']],
            ['path' => 'user/add', 'data' => ['username' => 'Alice', 'account' => 1, 'isMe' => false]],
            ['path' => 'user/add', 'data' => ['username' => 'Bob2', 'account' => 2, 'isMe' => true]],
        ], $this->messages[2]);
        $this->messages = [];
        $this->room->leave(1);
        $this->room->leave(1);
        self::assertSame([2 => [['path' => 'user/remove', 'data' => ['username' => 'Alice', 'account' => 1]]]], $this->messages);
        $this->login(3, 'Alice');
        self::assertSame(['path' => 'user/login', 'data' => ['username' => 'Alice']], $this->messages[3][0]);
    }

    public function testTwoTabsSharePresenceAndRepeatedLoginCannotReplaceMembership(): void
    {
        $this->login(1, 'Alice');
        $this->login(2, 'Bob');
        $this->messages = [];
        $this->accounts[3] = 1;
        $this->login(3, 'Alice');
        self::assertArrayNotHasKey(2, $this->messages);
        $this->login(3, 'Fake');
        self::assertSame(['path' => 'text', 'data' => ['text' => 'Already joined.']], $this->messages[3][3]);
        $this->room->leave(1);
        self::assertArrayNotHasKey(2, $this->messages);
        $this->room->leave(3);
        self::assertSame(['path' => 'user/remove', 'data' => ['username' => 'Alice', 'account' => 1]], $this->messages[2][0]);
    }

    public function testPaintIsAttributedByServerAndReplayedInCommitOrder(): void
    {
        $this->login(1, 'Alice');
        $this->login(2, 'Bob');
        $this->messages = [];
        foreach ([1, 2] as $x) {
            $this->send(1, json_encode($this->stroke($x, 'Fake'), JSON_THROW_ON_ERROR));
        }
        $this->send(9, '{"path":"paint/clear"}');
        self::assertSame([$this->stroke(1), $this->stroke(2)], $this->messages[2]);
        self::assertSame($this->messages[2], $this->messages[1]);
        $this->login(3, 'Carol');
        self::assertSame([$this->stroke(1), $this->stroke(2)], array_slice($this->messages[3], 1, 2));
    }

    public function testSelectedShapeIsBroadcastAndReplayed(): void
    {
        $this->login(1,'Alice');
        $this->login(2,'Bob');
        $this->messages = [];
        $stroke = $this->stroke(4);
        $stroke['data']['type'] = 'shape';
        $stroke['data'] += ['shape'=>'ellipse','gesture'=>'oval','width'=>8];
        $this->send(1,json_encode($stroke,JSON_THROW_ON_ERROR));
        $stroke['data']['account'] = 1;
        self::assertEquals([$stroke],$this->messages[2]);
        $this->login(3,'Carol');
        self::assertEquals($stroke,$this->messages[3][1]);
    }

    public function testEraserDiameterIsBroadcastAndRestoredOnJoin(): void
    {
        $this->login(1,'Alice');
        $this->login(2,'Bob');
        $this->messages = [];
        $stroke = $this->stroke(4);
        $stroke['data'] += ['gesture'=>'pen','width'=>8];
        $this->send(1,json_encode($stroke,JSON_THROW_ON_ERROR));
        $stroke['data']['type'] = 'eraser';
        $stroke['data']['gesture'] = 'erase';
        $stroke['data']['width'] = 68;
        $this->send(1,json_encode($stroke,JSON_THROW_ON_ERROR));
        $stroke['data']['account'] = 1;
        self::assertEquals($stroke,$this->messages[2][1]);
        $this->login(3,'Carol');
        self::assertEquals($stroke,$this->messages[3][2]);
    }

    public function testContinuousDrawingPersistsEverySegment(): void
    {
        $this->login(1,'Alice');
        $this->messages = [];
        for ($i=0; $i<300; ++$i) {
            $this->send(1,json_encode($this->stroke($i),JSON_THROW_ON_ERROR));
        }
        self::assertCount(300,iterator_to_array($this->storage->picture('main')));
        self::assertSame($this->stroke(299),$this->messages[1][299]);
    }

    public function testClearAlsoResetsReplay(): void
    {
        $this->login(1, 'Alice');
        $this->login(2, 'Bob');
        $this->send(1, json_encode($this->stroke(4), JSON_THROW_ON_ERROR));
        $this->messages = [];
        $this->send(2, '{"path":"paint/clear"}');
        self::assertSame([['path' => 'paint/clear', 'data' => null]], $this->messages[1]);
        self::assertSame($this->messages[1], $this->messages[2]);
        $this->login(3, 'Carol');
        self::assertCount(4, $this->messages[3]);
    }

    public function testLivePictureArrivesInRequestedParts(): void
    {
        $frame=json_encode($this->stroke(1),JSON_THROW_ON_ERROR);
        // Keep the first batch large enough to exercise acknowledgement.
        $this->storage->append('main',$frame.str_repeat(' ',49152));
        $this->storage->append('main',$frame);
        $messages=[];
        $send=static function(string $message) use (&$messages): void {
            /** @var array{path:string,data:array{version?:int,done?:bool,frames?:list<string>}} $decoded */
            $decoded=json_decode($message,true,flags: JSON_THROW_ON_ERROR);
            $messages[]=$decoded;
        };
        $this->room->watch(4,$send,true);
        self::assertSame('paint/sync',$messages[1]['path'] ?? null);
        self::assertSame(false,$messages[2]['data']['done'] ?? null);
        $version=$messages[1]['data']['version'] ?? null;
        self::assertIsInt($version);
        $this->room->nextPart(4,$version);
        self::assertSame(['version'=>$version,'frames'=>[$frame],'done'=>true],$messages[array_key_last($messages)]['data'] ?? null);
    }

    public function testUndoSendsOnlyGestureToDeltaClient(): void
    {
        $this->send(1,'{"path":"user/login","data":{"delta":true}}');
        $this->login(2,'Bob');
        $this->login(3,'Carol');
        $stroke=$this->stroke(4);
        $stroke['data'] += ['gesture'=>'mine','width'=>4];
        $this->send(1,json_encode($stroke,JSON_THROW_ON_ERROR));
        $this->messages=[];
        $this->send(1,'{"path":"paint/undo"}');
        self::assertSame([['path'=>'paint/undo','data'=>['account'=>1,'gesture'=>'mine']]],$this->messages[1]);
        self::assertSame([['path'=>'paint/clear','data'=>null]],$this->messages[2]);
    }

    public function testCursorAndHistoryAreRoomAndAccountScoped(): void
    {
        $this->login(1,'Alice');
        $this->login(2,'Bob');
        $this->messages = [];
        $this->send(1,'{"path":"cursor","data":{"x":120,"y":80,"account":2}}');
        self::assertSame(['path'=>'cursor','data'=>['x'=>120,'y'=>80,'account'=>1]],$this->messages[2][0]);
        self::assertArrayNotHasKey(1,$this->messages);
        $stroke = $this->stroke(4);
        $stroke['data'] += ['gesture'=>'first','width'=>8];
        $this->send(1,json_encode($stroke,JSON_THROW_ON_ERROR));
        $this->send(2,'{"path":"paint/undo"}');
        self::assertCount(1,iterator_to_array($this->storage->picture('main')));
        $this->send(1,'{"path":"paint/undo"}');
        self::assertSame([],iterator_to_array($this->storage->picture('main')));
        foreach ([1 => true, 2 => false] as $id => $expected) {
            $this->messages[$id] = [];
            $this->send($id,'{"path":"room/state"}');
            $message = $this->messages[$id][0] ?? null;
            self::assertIsArray($message);
            $state = $message['data'] ?? null;
            self::assertIsArray($state);
            self::assertSame($expected,$state['canRedo'] ?? null);
        }
        $this->send(1,'{"path":"paint/redo"}');
        self::assertCount(1,iterator_to_array($this->storage->picture('main')));
        $this->send(1,'{"path":"paint/undo"}');
        $stroke['data']['gesture']='second';
        $this->send(1,json_encode($stroke,JSON_THROW_ON_ERROR));
        $this->send(1,'{"path":"paint/redo"}');
        self::assertCount(1,iterator_to_array($this->storage->picture('main')));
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
