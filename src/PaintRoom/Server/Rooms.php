<?php

declare(strict_types=1);

namespace PaintRoom\Server;

use DomainException;

/**
 * @phpstan-type Actor array{id:int,name:string,superadmin:bool}
 * @phpstan-type Rules array{pencil:bool,brush:bool,change:bool,exclusive:bool,size:int}
 */
final readonly class Rooms
{
    private const DEFAULTS = ['pencil' => true, 'brush' => true, 'change' => true, 'exclusive' => false, 'size' => 0];

    public function __construct(private Storage $db)
    {
    }

    /** @param Actor $actor
     * @return list<array<string,mixed>>
     */
    public function visible(array $actor): array
    {
        /** @var list<array<string,mixed>> $rows */
        $rows = $this->db->query('SELECT r.id,r.title,r.public FROM rooms r WHERE r.public=1 OR r.owner=?
            OR CAST(? AS INTEGER)=1 OR EXISTS(SELECT 1 FROM artists a WHERE a.room=r.id AND a.account=? AND a.role<>\'observer\') ORDER BY r.title,r.id',
            [$actor['id'], (int)$actor['superadmin'], $actor['id']])->fetchAll(\PDO::FETCH_ASSOC);
        return $rows;
    }

    /** @param Actor $actor */
    public function create(array $actor, string $title, bool $public): string
    {
        $title = trim($title);
        if ($title === '' || strlen($title) > 160) {
            throw new DomainException('Enter a room name of up to 160 bytes.');
        }
        $id = bin2hex(random_bytes(12));
        $this->db->query('INSERT INTO rooms(id,title,owner,public) VALUES(?,?,?,?)', [$id,$title,$actor['id'],(int)$public]);
        return $id;
    }

    /** @param Actor $actor */
    public function role(string $room, array $actor): ?string
    {
        $row = $this->db->query('SELECT owner,public,role FROM rooms LEFT JOIN artists ON room=id AND account=? WHERE id=?',
            [$actor['id'],$room])->fetch(\PDO::FETCH_ASSOC);
        if (!is_array($row)) {
            return null;
        }
        if ($actor['superadmin'] || $row['owner'] === $actor['id']) {
            return 'admin';
        }
        if (in_array($row['role'],['viewer','artist'],true)) {
            return $row['role'];
        }
        return $room === 'main' ? 'artist' : ($row['public'] === 1 ? 'viewer' : null);
    }

    /** @param Actor $actor */
    public function invite(string $room, array $actor, string $role): string
    {
        if ($this->role($room,$actor) !== 'admin' || !in_array($role,['artist','viewer'],true)) {
            throw new DomainException('Only a room admin can invite artists or viewers.');
        }
        $token = bin2hex(random_bytes(24));
        $this->db->query('INSERT INTO invitations VALUES(?,?,?)',[hash('sha256',$token),$room,$role]);
        return $token;
    }

    /** @param Actor $actor */
    public function redeem(array $actor, string $token): string
    {
        return $this->db->write(function () use ($actor,$token): string {
            $hash = hash('sha256',$token);
            $row = $this->db->query('SELECT room,role FROM invitations WHERE digest=?',[$hash])->fetch(\PDO::FETCH_ASSOC);
            if (!is_array($row) || !is_string($row['room']) || !is_string($row['role'])) {
                throw new DomainException('Invitation is invalid or already used.');
            }
            $this->assign($row['room'],$actor['id'],$row['role']);
            $this->db->query("UPDATE artists SET role=? WHERE room=? AND account=? AND role<>'artist'",[$row['role'],$row['room'],$actor['id']]);
            $this->db->query('DELETE FROM invitations WHERE digest=?',[$hash]);
            return $row['room'];
        });
    }

    /** @return Rules */
    public function rules(string $room): array
    {
        $json = $this->db->query('SELECT settings FROM rooms WHERE id=?',[$room])->fetchColumn();
        /** @var Rules $rules */
        $rules = is_string($json) ? json_decode($json,true,flags: JSON_THROW_ON_ERROR) : [];
        return array_replace(self::DEFAULTS,$rules);
    }

    /** @param Actor $actor */
    public function configure(string $room, array $actor, mixed $rules): void
    {
        if ($this->role($room,$actor) !== 'admin' || !is_array($rules)) {
            throw new DomainException('Room admin required.');
        }
        foreach (['pencil','brush','change','exclusive'] as $key) {
            if (!is_bool($rules[$key] ?? null)) {
                throw new DomainException('Invalid room settings.');
            }
        }
        $size = $rules['size'] ?? null;
        if (!is_int($size) || $size < 0 || $size > 16) {
            throw new DomainException('Choose a palette size between 0 and 16.');
        }
        $this->db->write(function () use ($room,$rules,$size): void {
            $this->db->query('UPDATE rooms SET settings=? WHERE id=?',[json_encode(array_intersect_key($rules,self::DEFAULTS),JSON_THROW_ON_ERROR),$room]);
            $used = [];
            foreach ($this->db->query('SELECT account,color,palette FROM artists WHERE room=? ORDER BY account',[$room])->fetchAll(\PDO::FETCH_ASSOC) as $row) {
                /** @var array{account:int,color:string,palette:string} $row */
                /** @var list<string> $old */
                $old = json_decode($row['palette'],true,flags: JSON_THROW_ON_ERROR);
                $palette = [];
                foreach (array_unique([$row['color'], ...$old]) as $color) {
                    if ((!$rules['exclusive'] || !isset($used[$color])) && count($palette) < max(1,$size)) {
                        $palette[] = $color;
                        $used[$color] = true;
                    }
                }
                $this->fill($palette,$used,$size);
                $this->db->query('UPDATE artists SET color=?,palette=? WHERE room=? AND account=?',
                    [$palette[0],json_encode($palette,JSON_THROW_ON_ERROR),$room,$row['account']]);
            }
        });
    }

    /** @param list<string> $palette
     * @param array<string,bool> $used
     */
    private function fill(array &$palette, array &$used, int $size): void
    {
        while (count($palette) < max(1,$size)) {
            $color = sprintf('#%06x',random_int(0,0xdddddd));
            if (!isset($used[$color])) {
                $palette[] = $color;
                $used[$color] = true;
            }
        }
    }

    /** @return list<string> */
    private function colors(string $room, int $except): array
    {
        $colors = [];
        foreach ($this->db->query('SELECT palette FROM artists WHERE room=? AND account<>?',[$room,$except])->fetchAll(\PDO::FETCH_COLUMN) as $json) {
            /** @var list<string> $palette */
            $palette = json_decode(is_string($json) ? $json : '[]',true,flags: JSON_THROW_ON_ERROR);
            array_push($colors,...$palette);
        }
        return $colors;
    }

    private function assign(string $room, int $id, string $role): void
    {
        if ($this->color($room,$id) !== null) {
            return;
        }
        $used = array_fill_keys($this->colors($room,$id),true);
        $palette = [];
        $this->fill($palette,$used,$this->rules($room)['size']);
        $this->db->query('INSERT INTO artists VALUES(?,?,?,?,?)',[$room,$id,$role,$palette[0],json_encode($palette,JSON_THROW_ON_ERROR)]);
    }

    /** @param Actor $actor */
    public function join(string $room, array $actor): void
    {
        $role = $this->role($room,$actor) ?? throw new DomainException('Room access denied.');
        // Elevated access is evaluated each time, never persisted as a membership grant.
        if ($this->color($room,$actor['id']) === null) {
            $this->db->write(fn () => $this->assign($room,$actor['id'],$role === 'admin' ? 'observer' : $role));
        }
    }

    public function color(string $room, int $id): ?string
    {
        $color = $this->db->query('SELECT color FROM artists WHERE room=? AND account=?',[$room,$id])->fetchColumn();
        return is_string($color) ? $color : null;
    }

    /** @param Actor $actor */
    public function change(string $room, array $actor, string $color): void
    {
        $rules = $this->rules($room);
        $id = $actor['id'];
        $json = $this->db->query('SELECT palette FROM artists WHERE room=? AND account=?',[$room,$id])->fetchColumn();
        if (!is_string($json) || !$rules['change'] || !in_array($this->role($room,$actor),['artist','admin'],true)
            || !preg_match('/^#[a-f0-9]{6}$/D',$color)
            || ($rules['size'] > 0 && !in_array($color,(array)json_decode($json,true),true))
            || ($rules['exclusive'] && in_array($color,$this->colors($room,$id),true))) {
            throw new DomainException('This color is unavailable.');
        }
        $this->db->query('UPDATE artists SET color=?,palette=? WHERE room=? AND account=?',
            [$color,$rules['size'] > 0 ? $json : json_encode([$color],JSON_THROW_ON_ERROR),$room,$id]);
    }

    /** @return list<array<string,mixed>> */
    public function palettes(string $room): array
    {
        /** @var list<array<string,mixed>> $rows */
        $rows = $this->db->query('SELECT account,name,color,palette FROM artists JOIN accounts ON accounts.id=account WHERE room=? ORDER BY name',[$room])->fetchAll(\PDO::FETCH_ASSOC);
        return $rows;
    }
}
