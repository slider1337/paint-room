<?php

declare(strict_types=1);

use PaintRoom\Server\Auth;
use PaintRoom\Server\EmailAccess;
use PaintRoom\Server\Preview;
use PaintRoom\Server\Room;
use PaintRoom\Server\Rooms;
use PaintRoom\Server\Storage;
use PHPUnit\Framework\TestCase;
use Workerman\Protocols\Http\Request;

final class EntryTest extends TestCase
{
    private Storage $db;
    private EmailAccess $email;
    private string $token = '';
    private int $deliveries = 0;
    private const FORM = ['name'=>'Alex','email'=>'alex@example.org','consent'=>'yes','password'=>'secret-123'];

    protected function setUp(): void
    {
        $this->db = new Storage(':memory:');
        $this->email = new EmailAccess($this->db,function(string $email,string $kind,string $token): void {
            self::assertSame(self::FORM['email'],$email);
            self::assertContains($kind,['reset','verify']);
            $this->deliveries++;
            $this->token=$token;
        });
    }

    private function confirm(): string
    {
        $this->email->submit('register',self::FORM);
        $session=$this->email->submit('verify',['token'=>$this->token]);
        self::assertIsString($session);
        return $session;
    }

    public function testVerificationResendResetAndProviderLinking(): void
    {
        $this->email->submit('register',self::FORM);
        $first=$this->token;
        $this->email->submit('resend',self::FORM);
        self::assertSame(1,$this->deliveries);
        $this->db->query('UPDATE email_tokens SET issued=0');
        $this->email->submit('resend',self::FORM);
        self::assertNotSame($first,$this->token);
        $session=$this->email->submit('verify',['token'=>$this->token]);
        self::assertIsString($session);
        $account=$this->db->account($session,'');
        self::assertNotNull($account);
        $login=$this->email->submit('login',self::FORM);
        self::assertIsString($login);
        self::assertSame($account,$this->db->account($login,''));
        $google=$this->db->signInWithProvider('google','g123','Alex',self::FORM['email']);
        self::assertSame($account,$this->db->account($google,''));
        $this->email->confirmProvider('f123','Alex',self::FORM['email']);
        $facebook=$this->email->submit('verify',['token'=>$this->token]);
        self::assertIsString($facebook);
        self::assertSame($account,$this->db->account($facebook,''));
        self::assertSame($account,$this->db->account($this->db->signInWithProvider('facebook','f123','Alex'),''));
        $this->email->submit('forgot',self::FORM);
        $fresh=$this->email->submit('reset',['token'=>$this->token,'password'=>'replacement1']);
        self::assertIsString($fresh);
        self::assertNull($this->db->account($session,''));
        self::assertSame($account,$this->db->account($fresh,''));
        $this->expectException(DomainException::class);
        $this->email->submit('reset',['token'=>$this->token,'password'=>'replacement2']);
    }

    public function testMailFailureAndInvalidFields(): void
    {
        foreach ([['email'=>'bad'],['password'=>'short'],['consent'=>'no']] as $invalid) {
            try {
                $this->email->submit('register',array_replace(self::FORM,$invalid));
                self::fail('Rejected field expected');
            } catch (DomainException $error) {
                self::assertNotSame('',$error->getMessage());
            }
        }
        $this->email->submit('forgot',self::FORM);
        self::assertSame(0,$this->deliveries);
        $broken=new EmailAccess($this->db,static function(): void {throw new RuntimeException();});
        try {
            $broken->submit('register',self::FORM);
            self::fail('Delivery error expected');
        } catch (DomainException) {
            $this->email->submit('resend',self::FORM);
        }
        self::assertSame(1,$this->deliveries);
        $this->expectException(DomainException::class);
        $this->email->submit('login',self::FORM);
    }

    public function testEntryRoutesAndPrivateRoomPreview(): void
    {
        $session=$this->confirm();
        $auth=new Auth($this->db,'https://paint-room.de','','','',static fn(): array=>[],[],$this->email);
        $request=static function(string $path,string $method='GET',string $body='',string $cookie=''): Request {
            return new Request("$method $path HTTP/1.1\r\nHost: paint-room.de\r\nOrigin: https://paint-room.de\r\nCookie: ".Auth::SESSION."=$cookie\r\nContent-Type: application/x-www-form-urlencoded\r\nContent-Length: ".strlen($body)."\r\n\r\n$body");
        };
        self::assertSame(204,$auth->handle($request('/auth/email/login','POST',http_build_query(self::FORM)))->getStatusCode());
        self::assertSame(400,$auth->handle($request('/auth/email/login','POST','email=no'))->getStatusCode());
        self::assertSame(403,$auth->handle($request('/auth/rooms','POST'))->getStatusCode());
        self::assertSame(400,$auth->handle($request('/auth/rooms','POST','name=%FF&visibility=public',$session))->getStatusCode());
        $this->db->query("INSERT INTO rooms(id,title,owner,public) VALUES('legacy',?,0,1)",["Alt\xff"]);
        $listing=$auth->handle($request('/auth/rooms'));
        self::assertSame(200,$listing->getStatusCode());
        self::assertStringContainsString('Main',$listing->rawBody());
        $created=$auth->handle($request('/auth/rooms','POST','name=Atelier&visibility=private',$session));
        self::assertSame(201,$created->getStatusCode());
        $data=json_decode($created->rawBody(),true);
        self::assertIsArray($data);
        self::assertIsString($data['id']);
        $id=$data['id'];
        self::assertStringNotContainsString('Atelier',$auth->handle($request('/auth/rooms'))->rawBody());
        self::assertStringContainsString('Atelier',$auth->handle($request('/auth/rooms','GET','',$session))->rawBody());
        self::assertSame(404,$auth->handle($request('/auth/preview/'.$id))->getStatusCode());
        self::assertSame(200,$auth->handle($request('/auth/preview/'.$id,'GET','',$session))->getStatusCode());
    }

    public function testLiveViewsAndExpiringArtistInvitation(): void
    {
        $this->db->signIn(1,'A');
        $admin=['id'=>1,'name'=>'A','superadmin'=>true];
        $directory=new Rooms($this->db);
        $id=$directory->create($admin,'Private',false);
        $frames=[];
        $send=static function(string $frame) use (&$frames): void {$frames[]=$frame;};
        self::assertFalse((new Room($this->db,$id))->watch(1,$send));
        $room=new Room($this->db);
        self::assertTrue($room->watch(2,$send));
        $room->receive(3,'{"path":"user/login"}',$admin,$send);
        $room->receive(3,'{"path":"paint","data":{"type":"pencil","positionStart":{"x":1,"y":1},"positionEnd":{"x":4,"y":5}}}',$admin,$send);
        $paths=[];
        foreach ($frames as $frame) {
            $event=json_decode($frame,true,flags: JSON_THROW_ON_ERROR);
            self::assertIsArray($event);
            $paths[]=$event['path'];
        }
        self::assertContains('live/presence',$paths);
        self::assertContains('paint',$paths);
        $room->leave(2);
        $token=$directory->invite($id,$admin,'artist');
        self::assertSame($id,$directory->redeem(['id'=>2,'name'=>'B','superadmin'=>false],$token));
        self::assertSame($id,$directory->redeem(['id'=>3,'name'=>'C','superadmin'=>false],$token));
        $this->db->query('UPDATE invitations SET expires=0');
        $this->expectException(DomainException::class);
        $directory->redeem($admin,$token);
    }

    public function testPreviewsDistinguishShapesAndKeepLegacyRectangles(): void
    {
        $stroke = ['type'=>'shape','gesture'=>'one','width'=>8,'color'=>'#112233',
            'positionStart'=>['x'=>20,'y'=>30],'positionEnd'=>['x'=>180,'y'=>100]];
        $legacy = Preview::render([json_encode(['data'=>$stroke],JSON_THROW_ON_ERROR)]);
        $images = [];
        foreach (['rectangle','circle','ellipse','triangle'] as $shape) {
            $images[$shape] = Preview::render([json_encode(['data'=>$stroke+['shape'=>$shape]],JSON_THROW_ON_ERROR)]);
        }
        self::assertSame($legacy,$images['rectangle']);
        self::assertCount(4,array_unique($images));
    }

    public function testRealPreviewWithShapesAndOwnEraser(): void
    {
        $preview=new Preview($this->db);
        foreach (['shape','line','eraser','fill','text'] as $i=>$type) {
            $this->db->append('main',json_encode(['data'=>['account'=>$i===1?2:1,'gesture'=>'s'.$i,'width'=>8,
                'type'=>$type,'text'=>'Grüße','color'=>$i===1?'#112233':'#aabbcc','positionStart'=>['x'=>1,'y'=>2],'positionEnd'=>['x'=>30,'y'=>50]]],JSON_THROW_ON_ERROR));
        }
        $image=$preview->image('main');
        self::assertSame('WEBP',substr($image,8,4));
        self::assertNotSame($preview->image('empty'),$image);
        self::assertSame([640,400],array_slice(getimagesizefromstring($image) ?: [],0,2));
        self::assertSame($image,$preview->image('main'));
    }
}
