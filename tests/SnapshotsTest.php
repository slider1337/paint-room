<?php

declare(strict_types=1);

use PaintRoom\Server\Room;
use PaintRoom\Server\Rooms;
use PaintRoom\Server\Storage;
use PaintRoom\Server\Snapshots;
use PHPUnit\Framework\TestCase;

final class SnapshotsTest extends TestCase
{
    private Storage $db;
    private Rooms $rooms;
    private Snapshots $snapshots;
    private const OWNER=['id'=>1,'name'=>'Anna','superadmin'=>false];
    private const ARTIST=['id'=>2,'name'=>'Lena','superadmin'=>false];

    protected function setUp(): void
    {
        $this->db=new Storage(':memory:');
        $this->rooms=new Rooms($this->db);
        $this->snapshots=new Snapshots($this->db);
        $this->db->signIn(11,'Anna');
        $this->db->signIn(12,'Lena');
    }

    private function stroke(int $x): string
    {
        return json_encode(['path'=>'paint','data'=>['type'=>'pencil','color'=>'#2e9e4f','positionStart'=>['x'=>$x,'y'=>2],
            'positionEnd'=>['x'=>8,'y'=>5]]],JSON_THROW_ON_ERROR);
    }

    public function testRestoreAndForkKeepIndependentPicturesAndBackup(): void
    {
        $room=$this->rooms->create(self::OWNER,'Original',false);
        $this->db->append($room,$this->stroke(1));
        $id=$this->snapshots->save($room,'Anna');
        self::assertNotNull($this->snapshots->thumbnail($room,$id));
        self::assertNull($this->snapshots->thumbnail('main',$id));
        $this->db->append($room,$this->stroke(2));
        $fork=$this->snapshots->fork($room,$id,self::ARTIST,'Kopie',0);
        self::assertSame('admin',$this->rooms->role($fork,self::ARTIST));
        self::assertNull($this->rooms->role($fork,self::OWNER));
        $this->db->append($fork,$this->stroke(3));
        $this->snapshots->restore($room,$id);
        self::assertSame([$this->stroke(1)],iterator_to_array($this->db->picture($room)));
        self::assertSame([$this->stroke(1),$this->stroke(3)],iterator_to_array($this->db->picture($fork)));
        $backup=$this->snapshots->entries($room)[0];
        self::assertSame('restore',$backup['kind']);
        self::assertIsInt($backup['id']);
        $this->snapshots->restore($room,$backup['id']);
        self::assertCount(2,iterator_to_array($this->db->picture($room)));
        $this->snapshots->clear($room,true);
        self::assertSame('clear',$this->snapshots->entries($room)[0]['kind']);
        $this->snapshots->clear($fork,false);
        self::assertSame([],$this->snapshots->entries($fork));
        $this->expectException(DomainException::class);
        $this->snapshots->restore($fork,$id);
    }

    public function testPrivateSwitchRevokesOnlyImplicitAccess(): void
    {
        $room=$this->rooms->create(self::OWNER,'Projekt',true);
        $guest=['id'=>3,'name'=>'Gast','superadmin'=>false];
        $this->db->signIn(13,'Gast');
        $this->rooms->redeem(self::ARTIST,$this->rooms->invite($room,self::OWNER,'viewer'));
        $live=new Room($this->db,$room);
        $received=[];
        $capture=static function(string $frame) use (&$received): void {$received[]=$frame;};
        $ignore=static function(string $frame): void {};
        $live->receive(1,'{"path":"user/login"}',self::OWNER,$ignore);
        $live->receive(2,'{"path":"user/login"}',self::ARTIST,$ignore);
        $live->receive(3,'{"path":"user/login"}',$guest,$capture);
        $live->receive(1,'{"path":"room/visibility","data":{"visibility":0}}',self::OWNER,$ignore);
        $last = end($received);
        self::assertIsString($last);
        self::assertSame(['path'=>'access/lost','data'=>null],json_decode($last,true,flags: JSON_THROW_ON_ERROR));
        self::assertNull($this->rooms->role($room,$guest));
        self::assertNotContains($room,array_column($this->rooms->directory($guest),'id'));
        self::assertNotContains($room,array_column($this->rooms->visible($guest),'id'));
        self::assertSame('viewer',$this->rooms->role($room,self::ARTIST));
        $received=[];
        $live->receive(3,'{"path":"user/login"}',$guest,$capture);
        $live->receive(1,'{"path":"paint/clear"}',self::OWNER,$ignore);
        self::assertSame([],$received);
    }

    public function testSnapshotLimitsKeepCanvasAndBackupsIntact(): void
    {
        $room='main';
        $this->db->append($room,$this->stroke(1));
        $id=$this->snapshots->save($room,'Anna');
        self::assertSame($id,$this->snapshots->save($room,'Anna'));
        $this->db->query('UPDATE snapshots SET bytes=?',[Snapshots::MAX_BYTES]);
        try {
            $this->snapshots->clear($room,true);
            self::fail('Snapshot byte limit expected');
        } catch (DomainException) {
            self::assertCount(1,$this->snapshots->entries($room));
            self::assertSame([$this->stroke(1)],iterator_to_array($this->db->picture($room)));
        }
        $this->snapshots->clear($room,false);
        self::assertSame([] ,iterator_to_array($this->db->picture($room)));
    }

    public function testAdministrationAndRoleHandover(): void
    {
        $id=$this->rooms->create(self::OWNER,'Atelier',true);
        $this->rooms->join($id,self::OWNER);
        $this->rooms->join($id,self::ARTIST);
        self::assertCount(2,$this->rooms->members($id,self::OWNER));
        $this->rooms->memberRole($id,self::OWNER,2,'admin',[1,2]);
        $this->rooms->memberRole($id,self::OWNER,1,'artist',[1,2]);
        self::assertSame('artist',$this->rooms->role($id,self::OWNER));
        $this->rooms->visibility($id,self::ARTIST,0);
        $this->rooms->reassign($id,self::ARTIST);
        $this->rooms->memberRole($id,self::ARTIST,1,'removed',[1,2]);
        self::assertNull($this->rooms->role($id,self::OWNER));
        $this->expectException(DomainException::class);
        $this->rooms->memberRole($id,self::ARTIST,2,'viewer',[2]);
    }

    public function testSocketSnapshotSyncAndRevocation(): void
    {
        $id=$this->rooms->create(self::OWNER,'Live',true);
        $room=new Room($this->db,$id);
        $frames=[];
        $send=static function(string $frame) use (&$frames): void {$frames[]=$frame;};
        $command=static function(string $path,mixed $data=null,bool $guest=false) use ($room,$send): void {
            $actor=$guest ? self::ARTIST : self::OWNER;
            $room->receive($actor['id'],json_encode(['path'=>$path,'data'=>$data],JSON_THROW_ON_ERROR),$actor,$send);
        };
        $command('user/login');
        $command('user/login',null,true);
        $command('room/snapshot-save',null,true);
        self::assertSame([],$this->snapshots->entries($id));
        $command('room/admin');
        $command('room/member',['role'=>'artist','account'=>2]);
        $command('room/distribute');
        $command('room/snapshot-save',null,true);
        $snapshot=$this->snapshots->entries($id)[0]['id'];
        $command('room/snapshot-fork',['id'=>$snapshot,'name'=>'Neu'],true);
        $this->db->append($id,$this->stroke(5));
        $command('room/snapshot-restore',['id'=>$snapshot],true);
        self::assertCount(1,iterator_to_array($this->db->picture($id)));
        $command('room/snapshot-restore',['id'=>$snapshot]);
        self::assertSame([],iterator_to_array($this->db->picture($id)));
        $command('room/snapshots');
        $watch=[];
        self::assertTrue($room->watch(4,static function(string $frame) use (&$watch):void {$watch[]=$frame;}));
        $command('room/visibility',['visibility'=>0]);
        $last=end($watch);
        self::assertIsString($last);
        self::assertSame(['path'=>'access/lost','data'=>null],json_decode($last,true));
        $command('paint/clear');
        self::assertSame($last,end($watch));
    }
}
