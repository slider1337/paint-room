<?php

declare(strict_types=1);

use PaintRoom\Server\Room;
use PaintRoom\Server\Rooms;
use PaintRoom\Server\Storage;
use PHPUnit\Framework\TestCase;

final class RoomsTest extends TestCase
{
    /** @var list<string> */
    private array $frames = [];
    private Storage $db;
    private Rooms $rooms;
    private const OWNER = ['id'=>1,'name'=>'Owner','superadmin'=>false];
    private const GUEST = ['id'=>2,'name'=>'Guest','superadmin'=>false];
    private const ADMIN = ['id'=>3,'name'=>'Global','superadmin'=>true];
    private const RULES = ['pencil'=>false,'brush'=>true,'change'=>true,'exclusive'=>true,'size'=>3];

    protected function setUp(): void
    {
        $this->db = new Storage(':memory:');
        $this->rooms = new Rooms($this->db);
        foreach (['Owner','Guest','Global'] as $index => $name) {
            $this->db->signIn($index + 1,$name);
        }
    }

    public function testPrivateInvitationAndScopedAdministration(): void
    {
        $id = $this->rooms->create(self::OWNER,'Private',false);
        $other = $this->rooms->create(self::GUEST,'Public',true);
        self::assertNull($this->rooms->role($id,self::GUEST));
        self::assertNull($this->rooms->role('missing',self::ADMIN));
        self::assertSame('viewer',$this->rooms->role($other,self::OWNER));
        self::assertSame('admin',$this->rooms->role($id,self::ADMIN));
        self::assertNotContains($id,array_column($this->rooms->visible(self::GUEST),'id'));
        self::assertContains($id,array_column($this->rooms->visible(self::ADMIN),'id'));
        $invite = $this->rooms->invite($id,self::OWNER,'viewer');
        self::assertSame($id,$this->rooms->redeem(self::GUEST,$invite));
        self::assertSame('viewer',$this->rooms->role($id,self::GUEST));
        self::assertContains($id,array_column($this->rooms->visible(self::GUEST),'id'));
        $this->rooms->redeem(self::GUEST,$this->rooms->invite($id,self::OWNER,'artist'));
        self::assertSame('artist',$this->rooms->role($id,self::GUEST));
        $this->expectException(DomainException::class);
        $this->rooms->redeem(self::ADMIN,$invite);
    }

    public function testPaletteSurvivesJoinAndRulesAreAppliedToExistingArtists(): void
    {
        $id = $this->rooms->create(self::OWNER,'Palette',true);
        $this->rooms->join($id,self::OWNER);
        $this->rooms->join($id,self::ADMIN);
        $this->rooms->change($id,self::OWNER,'#123456');
        $this->rooms->change($id,self::ADMIN,'#123456');
        $this->rooms->configure($id,self::OWNER,self::RULES);
        $this->rooms->join($id,self::GUEST);
        $all = [];
        foreach ($this->rooms->palettes($id) as $row) {
            self::assertIsString($row['palette']);
            $palette = json_decode($row['palette'],true);
            self::assertIsArray($palette);
            self::assertCount(3,$palette);
            foreach ($palette as $entry) {
                self::assertIsString($entry);
                $all[] = $entry;
            }
        }
        self::assertCount(9,array_unique($all));
        $this->rooms->join($id,self::OWNER);
        self::assertSame('#123456',$this->rooms->color($id,1));
        $this->rooms->configure($id,self::OWNER,array_replace(self::RULES,['size'=>1,'change'=>false]));
        self::assertSame('#123456',$this->rooms->color($id,1));
        $this->expectException(DomainException::class);
        $this->rooms->change($id,self::OWNER,'#123456');
    }

    /** @return array<string,mixed> */
    private function lastFrame(): array
    {
        $frame = end($this->frames);
        self::assertIsString($frame);
        /** @var array<string,mixed> $message */
        $message = json_decode($frame,true,flags: JSON_THROW_ON_ERROR);
        return $message;
    }

    public function testSocketCommandsAndLiveIsolation(): void
    {
        $main = new Room($this->db);
        $capture = function (string $message): void {
            $this->frames[] = $message;
        };
        $send = static function (Room $room,string $path,mixed $data = null,bool $guest = false) use ($capture): void {
            $actor = $guest ? self::GUEST : self::OWNER;
            $room->receive($actor['id'],json_encode(['path'=>$path,'data'=>$data],JSON_THROW_ON_ERROR),$actor,$capture);
        };
        $send($main,'user/login');
        $send($main,'room/create',['title'=>'A','public'=>true]);
        /** @var array{data:array{id:string}} $opened */
        $opened = $this->lastFrame();
        $id = $opened['data']['id'];
        $room = new Room($this->db,$id);
        $send($room,'user/login');
        $send($room,'user/login',null,true);
        $send($room,'room/list');
        $send($room,'room/state');
        $send($room,'room/invite',['role'=>'artist']);
        /** @var array{data:array{token:string}} $invite */
        $invite = $this->lastFrame();
        $send($room,'room/settings',self::RULES);
        $brush = ['type'=>'brush','positionStart'=>['x'=>0,'y'=>0],'positionEnd'=>['x'=>1,'y'=>1]];
        $send($room,'paint',$brush,true);
        $send($room,'paint',array_replace($brush,['type'=>'pencil']));
        $send($room,'paint',$brush + ['color'=>'invalid']);
        self::assertSame([],iterator_to_array($this->db->picture($id)));
        $this->frames = [];
        $send($room,'paint',$brush);
        self::assertCount(2,$this->frames);
        self::assertSame($this->frames[0],$this->frames[1]);
        $send($room,'paint/clear',null,true);
        self::assertCount(1,iterator_to_array($this->db->picture($id)));
        self::assertSame([],iterator_to_array($this->db->picture('main')));
        $send($main,'user/login',null,true);
        $send($main,'room/redeem',$invite['data'],true);
        $send($room,'room/color',['color'=>$this->rooms->color($id,2)],true);
        $send($room,'paint',$brush,true);
        self::assertCount(2,iterator_to_array($this->db->picture($id)));
        $send($room,'room/settings',self::RULES,true);
        /** @var array{path:string} $denied */
        $denied = $this->lastFrame();
        self::assertSame('text',$denied['path']);
    }
}
