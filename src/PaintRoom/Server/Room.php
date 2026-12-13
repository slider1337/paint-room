<?php

declare(strict_types=1);

namespace PaintRoom\Server;

use Closure;
use JsonException;

/** @phpstan-import-type Actor from Rooms */
final class Room
{
    /** @var array<int, array{account: int, name: string, superadmin: bool, send: Closure(string): void}> */
    private array $members = [];

    /** @var array<int,float> */
    private array $lastCursor = [];

    /** @var array<int,Closure(string):void> */
    private array $watchers = [];

    /** @var array<int,bool> */
    private array $deltaClients = [];
    /** @var array<int,array{int,\SplTempFileObject,int}> */
    private array $transfers = [];
    private int $transferId = 0;
    private readonly Rooms $rooms;

    /** @param Closure(string):void $send */
    public function watch(int $id, Closure $send,bool $delta = false): bool
    {
        $title = $this->rooms->liveTitle($this->roomId);
        if ($title === null || isset($this->watchers[$id])) {
            return false;
        }
        $this->deltaClients[$id] = $delta;
        $this->watchers[$id] = $send;
        $send(self::message('live/title',['title'=>$title]));
        $this->sendPicture($id,$send);
        $this->livePresence();
        return true;
    }

    private function livePresence(): void
    {
        $accounts = array_column($this->members,'account');
        $artists = array_values(array_filter($this->rooms->palettes($this->roomId),
            static fn(array $p): bool => in_array($p['account'],$accounts,true) && $p['role'] !== 'viewer'));
        $count = count($this->watchers);
        $viewers = $count+count(array_unique($accounts))-count($artists);
        $avatars = array_map(static fn(array $p): array => ['name'=>$p['name'],'color'=>$p['color']],array_slice($artists,0,4));
        $this->storage->query('INSERT OR REPLACE INTO presence(room,artists,viewers,avatars) VALUES(?,?,?,?)',
            [$this->roomId,count($artists),$viewers,json_encode($avatars,JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR)]);
        if ($count === 0) {
            return;
        }
        $message = self::message('live/presence',['artists'=>$artists,'watchers'=>$count,
            'viewers'=>$viewers]);
        foreach ($this->watchers as $send) {
            $send($message);
        }
        foreach ($this->members as $member) {
            ($member['send'])(self::message('live/count',['watchers'=>$count]));
        }
    }

    public function __construct(private readonly Storage $storage, private readonly string $roomId = 'main')
    {
        $this->rooms = new Rooms($storage);
    }

    /** @param Closure(string): void $send
     * @param Actor $actor
     */
    public function receive(int $id, string $frame, array $actor, Closure $send): void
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
        $role = $this->rooms->role($this->roomId,$actor);
        if ($role === null) {
            return;
        }
        try {
            if ($path === 'user/login') {
                $this->deltaClients[$id] = is_array($data) && ($data['delta'] ?? false) === true;
                $this->rooms->join($this->roomId,$actor,array_column($this->members,'account'));
                $this->login($id, $actor['id'], $actor['name'], $actor['superadmin'], $send);
                return;
            }
            if (!isset($this->members[$id])) {
                return;
            }
            if ($path === 'paint/next' && is_int($data)) {
                $this->nextPart($id,$data);
                return;
            }
            if ($path === 'paint/redraw' && $role === 'admin') {
                $this->broadcast(null,self::message('paint/animate'));
                return;
            }
            if (is_string($path) && str_starts_with($path,'room/')) {
                $options = is_array($data) ? $data : [];
                switch ($path) {
                    case 'room/list':
                        $send(self::message($path,['rooms' => $this->rooms->visible($actor)]));
                        break;
                    case 'room/create':
                        $target = $this->rooms->create($actor,is_string($options['title'] ?? null) ? $options['title'] : '',($options['public'] ?? false) === true);
                        $send(self::message('room/open',['id' => $target]));
                        break;
                    case 'room/invite':
                        $roleName = $options['role'] ?? null;
                        $token = $this->rooms->invite($this->roomId,$actor,is_string($roleName) ? $roleName : '');
                        $send(self::message($path,['token' => $token]));
                        break;
                    case 'room/redeem':
                        $token = $options['token'] ?? null;
                        $target = $this->rooms->redeem($actor,is_string($token) ? $token : '');
                        $send(self::message('room/open',['id' => $target]));
                        break;
                    case 'room/visibility':
                        $this->rooms->visibility($this->roomId,$actor,is_int($options['visibility'] ?? null) ? $options['visibility'] : -1);
                        $this->refreshAccess();
                        break;
                    case 'room/member':
                        $this->rooms->memberRole($this->roomId,$actor,is_int($options['account'] ?? null) ? $options['account'] : -1,
                            is_string($options['role'] ?? null) ? $options['role'] : '',array_column($this->members,'account'));
                        $this->refreshAccess();
                        break;
                    case 'room/admin':
                        $send(self::message($path,['members'=>$this->rooms->members($this->roomId,$actor)]));
                        break;
                    case 'room/distribute':
                        $this->rooms->reassign($this->roomId,$actor);
                        $this->broadcast(null,self::message('room/refresh'));
                        break;
                    case 'room/snapshots':
                    case 'room/snapshot-save':
                    case 'room/snapshot-restore':
                    case 'room/snapshot-fork':
                        if ($role === 'viewer' || ($path==='room/snapshot-restore' && $role!=='admin')) {
                            throw new \DomainException('Für diese Aktion fehlt dir die Berechtigung.');
                        }
                        $snapshots=new Snapshots($this->storage);
                        $snapshot=is_int($options['id'] ?? null) ? $options['id'] : -1;
                        if ($path==='room/snapshot-fork') {
                            $target=$snapshots->fork($this->roomId,$snapshot,$actor,is_string($options['name'] ?? null) ? $options['name'] : '',
                                is_int($options['visibility'] ?? null) ? $options['visibility'] : 0);
                            $send(self::message('room/open',['id'=>$target,'fromSnapshot'=>true]));
                            break;
                        }
                        if ($path==='room/snapshot-save') {
                            $snapshot=$snapshots->save($this->roomId,$actor['name']);
                        } elseif ($path==='room/snapshot-restore') {
                            $snapshots->restore($this->roomId,$snapshot);
                            $this->replay();
                        }
                        $send(self::message('room/snapshots',['entries'=>$snapshots->entries($this->roomId),'selected'=>$snapshot,'action'=>$path]));
                        break;
                    case 'room/settings':
                        $this->rooms->configure($this->roomId,$actor,$data);
                        $this->broadcast(null,self::message('room/refresh'));
                        break;
                    case 'room/color':
                        $color = $options['color'] ?? null;
                        $this->rooms->change($this->roomId,$actor,is_string($color) ? $color : '');
                        $this->broadcast(null,self::message('room/refresh'));
                        break;
                    case 'room/state':
                        $send(self::message($path,['role' => $role,'rules' => $this->rooms->rules($this->roomId),
                            'canRedo' => (bool)$this->storage->query('SELECT 1 FROM actions WHERE room=? AND account=? AND undone=1 LIMIT 1',[$this->roomId,$actor['id']])->fetchColumn(),
                            'watchers' => count($this->watchers),'palettes' => $this->rooms->palettes($this->roomId)]));
                        break;
                }
                return;
            }
        } catch (\DomainException $error) {
            $send(self::message('text',['text' => $error->getMessage()]));
            return;
        }
        try {
            $this->draw($id,$path,$data,$actor,$role);
        } catch (\DomainException $error) {
            $send(self::message('paint/rejected',['text'=>$error->getMessage()]));
        }
    }

    /** @param Actor $actor */
    private function draw(int $id,mixed $path,mixed $data,array $actor,string $role): void
    {
        if ($path === 'cursor' && $role !== 'viewer' && ($point = Stroke::point($data)) !== null) {
            $now = microtime(true);
            if ($now - ($this->lastCursor[$id] ?? 0) >= 1 / 30) {
                $this->lastCursor[$id] = $now;
                $this->broadcast($id,self::message('cursor',$point + ['account'=>$actor['id']]));
            }
            return;
        }
        if (($path === 'paint/undo' || $path === 'paint/redo') && $role !== 'viewer') {
            $gesture = $this->storage->history($this->roomId,$actor['id'],$path === 'paint/redo');
            if ($gesture !== null) {
                if ($path === 'paint/undo') {
                    $this->undo($actor['id'],$gesture);
                } else {
                    $this->replay();
                }
            }
            return;
        }
        if ($path === 'paint/clear' && $role === 'admin') {
            (new Snapshots($this->storage))->clear($this->roomId,!is_array($data) || ($data['backup'] ?? true) !== false);
            $this->broadcast(null, self::message('paint/clear'));
        } elseif ($path === 'paint' && $role !== 'viewer' && ($stroke = Stroke::parse($data)) !== null) {
            $color = $this->rooms->color($this->roomId,$actor['id']);
            if (!$this->rooms->rules($this->roomId)[$stroke->tool] || !is_array($data)
                || (array_key_exists('color',$data) && $data['color'] !== $color)) {
                return;
            }
            $extra = [];
            $gesture = $data['gesture'] ?? null;
            if ($gesture !== null) {
                $width = $data['width'] ?? null;
                if (!is_string($gesture) || !preg_match('/^[a-zA-Z0-9-]{1,64}$/D',$gesture)
                    || (!in_array($width,[2,4,8,14,24],true) && !($stroke->tool==='eraser' && $width===68))) {
                    return;
                }
                if ($stroke->tool === 'shape') {
                    $shape = $data['shape'] ?? 'rectangle';
                    if (!in_array($shape,['rectangle','circle','ellipse','triangle'],true)) {
                        return;
                    }
                    $extra['shape'] = $shape;
                }
                if ($stroke->tool === 'text') {
                    $text = $data['text'] ?? null;
                    if (!is_string($text) || trim($text) === '' || !preg_match('/^[^\p{Cc}]{1,120}$/uD',$text)) {
                        return;
                    }
                    $extra['text'] = $text;
                }
                $extra += ['account'=>$actor['id'],'gesture'=>$gesture,'width'=>$width];
            } elseif (!in_array($stroke->tool,['brush','pencil'],true)) {
                return;
            }
            $paint = self::message('paint', [
                'username' => $this->members[$id]['name'],
                'type' => $stroke->tool,
                'color' => $color,
                'positionStart' => $stroke->start,
                'positionEnd' => $stroke->end,
            ] + $extra);
            if (is_string($gesture)) {
                $this->storage->record($this->roomId,$actor['id'],$gesture,$paint);
            } else {
                $this->storage->append($this->roomId,$paint);
            }
            $this->storage->query('UPDATE visits SET edited=? WHERE room=? AND account=? AND (edited IS NULL OR edited<?)',
                [time(),$this->roomId,$actor['id'],time()-5]);
            $this->broadcast(null, $paint);
        }
    }

    /** @param Closure(string):void $send */
    private function sendPicture(int $id,Closure $send): void
    {
        if (!($this->deltaClients[$id] ?? false)) {
            foreach ($this->storage->picture($this->roomId) as $frame) {
                $send($frame);
            }
            return;
        }

        // Capture a consistent baseline. Large transfers spill to a temporary file.
        // No SQLite cursor or write lock survives the WebSocket callback.
        $file = new \SplTempFileObject();
        $length=0;
        foreach ($this->storage->picture($this->roomId) as $frame) {
            $line=$frame."\n";
            $written=$file->fwrite($line);
            if ($written !== strlen($line)) {
                throw new \RuntimeException('Bildübertragung konnte nicht vorbereitet werden.');
            }
            $length+=$written;
        }
        $file->rewind();
        $version = ++$this->transferId;
        $this->transfers[$id] = [$version,$file,$length];
        $send(self::message('paint/sync',['version'=>$version]));
        $this->nextPart($id,$version);
    }

    public function nextPart(int $id,int $version): void
    {
        $transfer = $this->transfers[$id] ?? null;
        $send = $this->watchers[$id] ?? $this->members[$id]['send'] ?? null;
        if ($transfer === null || $transfer[0] !== $version || $send === null) {
            return;
        }
        $file = $transfer[1];
        $frames = [];
        $bytes = 0;
        while ($bytes < $transfer[2] && $bytes < 49152) {
            $line = $file->fgets();
            if ($line === '') {
                throw new \RuntimeException('Bildübertragung ist unvollständig.');
            }
            $frames[] = rtrim($line,"\n");
            $bytes += strlen($line);
        }
        $done = $bytes >= $transfer[2];
        if ($done) {
            unset($this->transfers[$id]);
        } else {
            $this->transfers[$id][2]=$transfer[2]-$bytes;
        }
        $send(self::message('paint/part',['version'=>$version,'frames'=>$frames,'done'=>$done]));
    }

    private function undo(int $account,string $gesture): void
    {
        $message = self::message('paint/undo',['account'=>$account,'gesture'=>$gesture]);
        $legacy = [];
        $recipients = $this->watchers;
        foreach ($this->members as $id=>$member) {
            $recipients[$id] = $member['send'];
        }
        foreach ($recipients as $id=>$send) {
            if ($this->deltaClients[$id] ?? false) {
                $send($message);
            } else {
                $legacy[] = $send;
                $send(self::message('paint/clear'));
            }
        }
        if ($legacy !== []) {
            foreach ($this->storage->picture($this->roomId) as $frame) {
                foreach ($legacy as $send) {
                    $send($frame);
                }
            }
        }
    }

    private function replay(): void
    {
        foreach ($this->watchers as $id=>$send) {
            $this->replacePicture($id,$send);
        }
        foreach ($this->members as $id=>$member) {
            $this->replacePicture($id,$member['send']);
        }
    }

    /** @param Closure(string):void $send */
    private function replacePicture(int $id,Closure $send): void
    {
        if (!($this->deltaClients[$id] ?? false)) {
            $send(self::message('paint/clear'));
        }
        $this->sendPicture($id,$send);
    }

    private function refreshAccess(): void
    {
        if ($this->rooms->liveTitle($this->roomId)===null) {
            foreach ($this->watchers as $id=>$send) {
                unset($this->transfers[$id]);
                $send(self::message('access/lost'));
            }
            $this->watchers=[];
        }
        foreach ($this->members as $id=>$member) {
            $actor=['id'=>$member['account'],'name'=>$member['name'],'superadmin'=>$member['superadmin']];
            if ($this->rooms->role($this->roomId,$actor)===null) {
                ($member['send'])(self::message('access/lost'));
                unset($this->members[$id],$this->lastCursor[$id],$this->transfers[$id]);
            }
        }
        $this->broadcast(null,self::message('room/refresh'));
    }

    /** @param Closure(string): void $send */
    private function login(int $id, int $account, string $name, bool $superadmin, Closure $send): void
    {
        if (isset($this->members[$id])) {
            $send(self::message('text', ['text' => 'Already joined.']));
            return;
        }

        $firstConnection = !in_array($account, array_column($this->members, 'account'), true);
        $this->members[$id] = ['account' => $account, 'name' => $name, 'superadmin'=>$superadmin, 'send' => $send];
        $this->storage->query('INSERT INTO visits(account,room,visited) VALUES(?,?,?) ON CONFLICT(account,room) DO UPDATE SET visited=excluded.visited',[$account,$this->roomId,time()]);
        $send(self::message('user/login', ['username' => $name]));
        $this->sendPicture($id,$send);
        if ($firstConnection) {
            $this->broadcast($id, self::message('user/add', ['username' => $name, 'account' => $account, 'isMe' => false]));
        }
        foreach (array_column($this->members, 'name', 'account') as $memberAccount => $memberName) {
            $send(self::message('user/add', ['username' => $memberName, 'account' => $memberAccount, 'isMe' => $account === $memberAccount]));
        }
    }

    public function leave(int $id): void
    {
        unset($this->deltaClients[$id],$this->transfers[$id]);
        if (isset($this->watchers[$id])) {
            unset($this->watchers[$id]);
            if ($this->watchers === []) {
                $this->broadcast(null,self::message('live/count',['watchers'=>0]));
            }
            $this->livePresence();
            return;
        }
        if (!isset($this->members[$id])) {
            return;
        }
        $name = $this->members[$id]['name'];
        $account = $this->members[$id]['account'];
        unset($this->members[$id],$this->lastCursor[$id],$this->transfers[$id]);
        if (!in_array($account, array_column($this->members, 'account'), true)) {
            $this->rooms->depart($this->roomId,$account);
            $this->broadcast($id, self::message('user/remove', ['username' => $name, 'account' => $account]));
        }
    }

    private function broadcast(?int $except, string $message): void
    {
        if (str_starts_with($message,'{"path":"user') || str_starts_with($message,'{"path":"room')) {
            $this->livePresence();
        }
        if ($this->watchers !== []) {
            if (str_starts_with($message,'{"path":"paint') || str_starts_with($message,'{"path":"cursor"')) {
                foreach ($this->watchers as $send) {
                    $send($message);
                }
            }
        }
        foreach ($this->members as $id => $member) {
            if ($id !== $except) {
                ($member['send'])($message);
            }
        }
    }

    /** @param array<string, mixed>|null $data */
    private static function message(string $path, ?array $data = null): string
    {
        return json_encode(['path' => $path, 'data' => $data], JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR);
    }
}
