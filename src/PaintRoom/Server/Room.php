<?php

declare(strict_types=1);

namespace PaintRoom\Server;

use Closure;
use JsonException;

/** @phpstan-import-type Actor from Rooms */
final class Room
{
    /** @var array<int, array{account: int, name: string, send: Closure(string): void}> */
    private array $members = [];

    /** @var array<int,float> */
    private array $lastCursor = [];

    /** @var array<int,Closure(string):void> */
    private array $watchers = [];

    private readonly Rooms $rooms;

    /** @param Closure(string):void $send */
    public function watch(int $id, Closure $send): bool
    {
        $title = $this->rooms->liveTitle($this->roomId);
        if ($title === null || isset($this->watchers[$id])) {
            return false;
        }
        $this->watchers[$id] = $send;
        $send(self::message('live/title',['title'=>$title]));
        foreach ($this->storage->picture($this->roomId) as $frame) {
            $send($frame);
        }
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
            [$this->roomId,count($artists),$viewers,json_encode($avatars,JSON_THROW_ON_ERROR)]);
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
                $this->rooms->join($this->roomId,$actor,array_column($this->members,'account'));
                $this->login($id, $actor['id'], $actor['name'], $send);
                return;
            }
            if (!isset($this->members[$id])) {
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
                            'watchers' => count($this->watchers),'palettes' => $this->rooms->palettes($this->roomId)]));
                        break;
                }
                return;
            }
        } catch (\DomainException $error) {
            $send(self::message('text',['text' => $error->getMessage()]));
            return;
        }
        if ($path === 'cursor' && $role !== 'viewer' && ($point = Stroke::point($data)) !== null) {
            $now = microtime(true);
            if ($now - ($this->lastCursor[$id] ?? 0) >= 1 / 30) {
                $this->lastCursor[$id] = $now;
                $this->broadcast($id,self::message('cursor',$point + ['account'=>$actor['id']]));
            }
            return;
        }
        if (($path === 'paint/undo' || $path === 'paint/redo') && $role !== 'viewer') {
            if ($this->storage->history($this->roomId,$actor['id'],$path === 'paint/redo')) {
                $this->broadcast(null,self::message('paint/clear'));
                foreach ($this->storage->picture($this->roomId) as $frame) {
                    $this->broadcast(null,$frame);
                }
            }
            return;
        }
        if ($path === 'paint/clear' && $role === 'admin') {
            $this->storage->clear($this->roomId);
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
                    || !in_array($width,[2,4,8,14,24],true)) {
                    return;
                }
                $extra = ['account'=>$actor['id'],'gesture'=>$gesture,'width'=>$width];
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

    /** @param Closure(string): void $send */
    private function login(int $id, int $account, string $name, Closure $send): void
    {
        if (isset($this->members[$id])) {
            $send(self::message('text', ['text' => 'Already joined.']));
            return;
        }

        $firstConnection = !in_array($account, array_column($this->members, 'account'), true);
        $this->members[$id] = ['account' => $account, 'name' => $name, 'send' => $send];
        $this->storage->query('INSERT INTO visits(account,room,visited) VALUES(?,?,?) ON CONFLICT(account,room) DO UPDATE SET visited=excluded.visited',[$account,$this->roomId,time()]);
        $send(self::message('user/login', ['username' => $name]));
        foreach ($this->storage->picture($this->roomId) as $paint) {
            $send($paint);
        }
        if ($firstConnection) {
            $this->broadcast($id, self::message('user/add', ['username' => $name, 'account' => $account, 'isMe' => false]));
        }
        foreach (array_column($this->members, 'name', 'account') as $memberAccount => $memberName) {
            $send(self::message('user/add', ['username' => $memberName, 'account' => $memberAccount, 'isMe' => $account === $memberAccount]));
        }
    }

    public function leave(int $id): void
    {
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
        unset($this->members[$id],$this->lastCursor[$id]);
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
        return json_encode(['path' => $path, 'data' => $data], JSON_THROW_ON_ERROR);
    }
}
