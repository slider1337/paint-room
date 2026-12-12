<?php

declare(strict_types=1);

namespace PaintRoom\Server;

use DomainException;

/**
 * @phpstan-type Actor array{id:int,name:string,superadmin:bool}
 * @phpstan-type Rules array{pencil:bool,brush:bool,change:bool,exclusive:bool,size:int,line:bool,shape:bool,eraser:bool,fill:bool,text:bool}
 */
final readonly class Rooms
{
    private const DEFAULTS = ['pencil' => true, 'brush' => true, 'change' => true, 'exclusive' => true, 'size' => 3, 'line' => true, 'shape' => true, 'eraser' => true, 'fill' => true, 'text' => true];

    public const COLORS = ['#2e9e4f','#3c8dde','#f2c230','#d7362b','#f06a3b','#e25c9a',
        '#c98a1b','#7a4e2d','#2a2622','#7a3fb8','#138a7e','#5b6b7a'];

    public function __construct(private Storage $db)
    {
    }

    /** @param Actor $actor
     * @return list<array<string,mixed>>
     */
    public function visible(array $actor): array
    {
        /** @var list<array<string,mixed>> $rows */
        $rows = $this->db->query('SELECT r.id,r.title,r.public,r.owner, (SELECT name FROM accounts WHERE id=r.owner) AS creator,
            (SELECT COUNT(*) FROM artists WHERE room=r.id) AS members,
            (SELECT role FROM artists WHERE room=r.id AND account=?) AS membership FROM rooms r WHERE r.public=1 OR r.owner=?
            OR CAST(? AS INTEGER)=1 OR EXISTS(SELECT 1 FROM artists a WHERE a.room=r.id AND a.account=? AND a.granted=1 AND a.role IN (\'viewer\',\'artist\',\'admin\')) ORDER BY r.title,r.id',
            [$actor['id'],$actor['id'], (int)$actor['superadmin'], $actor['id']])->fetchAll(\PDO::FETCH_ASSOC);
        return $rows;
    }

    /** @param Actor|null $actor
     * @return list<array<string,mixed>>
     */
    public function directory(?array $actor): array
    {
        $id = $actor['id'] ?? -1;
        /** @var list<array<string,mixed>> $rows */
        $rows = $this->db->query("SELECT r.id,r.title,r.public,owner.name AS creator,
            CASE WHEN r.owner=? OR CAST(? AS INTEGER)=1 THEN 'admin' WHEN a.role IN ('observer','removed') THEN NULL
                 WHEN a.granted=1 THEN a.role WHEN r.id='main' AND r.public=1 AND CAST(? AS INTEGER)>0 THEN 'artist' WHEN r.public=1 THEN a.role ELSE NULL END AS role,
            (SELECT COUNT(*) FROM artists WHERE room=r.id) AS members,v.visited,v.edited,p.avatars,
            COALESCE(p.artists,0) AS artists,COALESCE(p.viewers,0) AS viewers
            FROM rooms r LEFT JOIN accounts owner ON r.owner=owner.id LEFT JOIN artists a ON a.room=r.id AND a.account=?
            LEFT JOIN visits v ON v.room=r.id AND v.account=? LEFT JOIN presence p ON p.room=r.id
            WHERE r.public=1 OR r.owner=? OR CAST(? AS INTEGER)=1 OR (a.granted=1 AND a.role IN ('admin','artist','viewer'))
            ORDER BY v.visited DESC,r.title,r.id",[$id,(int)($actor['superadmin'] ?? false),$id,$id,$id,$id,(int)($actor['superadmin'] ?? false)])->fetchAll(\PDO::FETCH_ASSOC);
        return $rows;
    }

    /** @param Actor $actor */
    public function create(array $actor, string $title, bool $public): string
    {
        $title = trim($title);
        if ($title === '' || strlen($title) > 160 || preg_match('//u',$title) !== 1) {
            throw new DomainException('Bitte einen gültigen UTF-8-Raumnamen mit höchstens 160 Bytes eingeben.');
        }
        $id = bin2hex(random_bytes(12));
        $created = $this->db->query('INSERT INTO rooms(id,title,owner,public) SELECT ?,?,?,?
            WHERE (SELECT COUNT(*) FROM rooms WHERE owner=?)<32 AND (SELECT COUNT(*) FROM rooms)<512',
            [$id,$title,$actor['id'],(int)$public,$actor['id']])->rowCount();
        if ($created === 0) {
            throw new DomainException('Die maximale Raumanzahl ist erreicht.');
        }
        return $id;
    }

    /** @param Actor $actor */
    public function role(string $room, array $actor): ?string
    {
        $row = $this->db->query('SELECT owner,public,role,granted FROM rooms LEFT JOIN artists ON room=id AND account=? WHERE id=?',
            [$actor['id'],$room])->fetch(\PDO::FETCH_ASSOC);
        if (!is_array($row)) {
            return null;
        }
        if ($actor['superadmin'] || $row['owner'] === $actor['id']) {
            return 'admin';
        }
        if ($row['granted'] === 1 && in_array($row['role'],['admin','viewer','artist'],true)) {
            return $row['role'];
        }
        return $room === 'main' && $row['public'] === 1 && $row['role'] !== 'removed' ? 'artist' : ($row['public'] === 1 ? 'viewer' : null);
    }

    /** @param Actor $actor */
    public function invite(string $room, array $actor, string $role): string
    {
        if ($this->role($room,$actor) !== 'admin' || !in_array($role,['artist','viewer'],true)) {
            throw new DomainException('Only a room admin can invite artists or viewers.');
        }
        $token = bin2hex(random_bytes(24));
        $this->db->query('INSERT INTO invitations(digest,room,role,expires) VALUES(?,?,?,?)',[hash('sha256',$token),$room,$role,time()+604800]);
        return $token;
    }

    /** @param Actor $actor */
    public function redeem(array $actor, string $token): string
    {
        return $this->db->write(function () use ($actor,$token): string {
            $hash = hash('sha256',$token);
            $row = $this->db->query('SELECT room,role FROM invitations WHERE digest=? AND expires>?',[$hash,time()])->fetch(\PDO::FETCH_ASSOC);
            if (!is_array($row) || !is_string($row['room']) || !is_string($row['role'])) {
                throw new DomainException('Invitation is invalid or already used.');
            }
            $this->db->query("INSERT OR IGNORE INTO artists(room,account,role,color,palette) VALUES(?,?,?,'','[]')",
                [$row['room'],$actor['id'],$row['role']]);
            $this->db->query("UPDATE artists SET role=CASE WHEN granted=1 AND role IN ('artist','admin') THEN role ELSE ? END,granted=1 WHERE room=? AND account=?",[$row['role'],$row['room'],$actor['id']]);
            if ($row['role'] === 'viewer') {
                $this->db->query('DELETE FROM invitations WHERE digest=?',[$hash]);
            }
            return $row['room'];
        });
    }

    public function liveTitle(string $room): ?string
    {
        $title = $this->db->query('SELECT title FROM rooms WHERE id=? AND public IN (1,2)',[$room])->fetchColumn();
        return is_string($title) ? $title : null;
    }

    /** @param Actor $actor */
    public function visibility(string $room,array $actor,int $visibility): void
    {
        if ($this->role($room,$actor) !== 'admin' || !in_array($visibility,[0,1,2],true)) {
            throw new DomainException('Sichtbarkeit kann nicht geändert werden.');
        }
        $this->db->query('UPDATE rooms SET public=? WHERE id=?',[$visibility,$room]);
    }

    /** @param Actor $actor
     * @return list<array<string,mixed>>
     */
    public function members(string $room,array $actor): array
    {
        if ($this->role($room,$actor) !== 'admin') {
            throw new DomainException('Raumverwaltung ist Raumadmins vorbehalten.');
        }
        /** @var list<array<string,mixed>> $rows */
        $rows = $this->db->query("SELECT a.account,u.name,e.email,a.color,a.palette,
            CASE WHEN r.owner=a.account THEN 'admin' ELSE a.role END AS role
            FROM artists a JOIN rooms r ON r.id=a.room JOIN accounts u ON u.id=a.account LEFT JOIN email_accounts e ON e.account=u.id
            WHERE a.room=? AND a.role<>'removed' AND (a.role<>'observer' OR r.owner=a.account)
            AND (u.github_id IS NULL OR CAST(u.github_id AS TEXT)<>?) ORDER BY u.name",[$room,getenv('PAINT_ADMIN_GITHUB_ID') ?: ''])->fetchAll(\PDO::FETCH_ASSOC);
        return $rows;
    }

    /** @param Actor $actor
     * @param list<int> $online
     */
    public function memberRole(string $room,array $actor,int $account,string $role,array $online): void
    {
        $this->db->write(function () use ($room,$actor,$account,$role,$online): void {
            $members = $this->members($room,$actor);
            if (!in_array($role,['admin','artist','viewer','removed'],true) || !in_array($account,array_column($members,'account'),true)) {
                throw new DomainException('Mitglied oder Rolle ungültig.');
            }
            $owner = $this->db->query('SELECT owner FROM rooms WHERE id=?',[$room])->fetchColumn();
            if ($owner === 0 && $role === 'admin') {
                $this->db->query('UPDATE rooms SET owner=? WHERE id=?',[$account,$room]);
            }
            if ($owner === $account && $role !== 'admin') {
                $next = $this->db->query("SELECT account FROM artists WHERE room=? AND role='admin' AND account<>? ORDER BY account LIMIT 1",[$room,$account])->fetchColumn();
                if (!is_int($next)) {
                    throw new DomainException('Mindestens ein Raumadmin muss bleiben.');
                }
                $this->db->query('UPDATE rooms SET owner=? WHERE id=?',[$next,$room]);
            }
            $this->db->query('UPDATE artists SET role=?,granted=1 WHERE room=? AND account=?',[$role,$room,$account]);
            if (in_array($role,['viewer','removed'],true)) {
                $this->db->query("UPDATE artists SET color='',palette='[]' WHERE room=? AND account=?",[$room,$account]);
            } else {
                $this->assign($room,$account,$role,$online);
            }
        });
    }

    /** @param Actor $actor */
    public function reassign(string $room,array $actor): void
    {
        if ($this->role($room,$actor) !== 'admin') {
            throw new DomainException('Nur Raumadmins können Farben verteilen.');
        }
        $rules = $this->rules($room);
        $this->db->write(function () use ($room,$rules): void {
            $this->db->query("UPDATE artists SET palette='[]',color='' WHERE room=? AND role NOT IN ('viewer','removed')",[$room]);
            $this->redistribute($room,$rules['size'],$rules['exclusive'],true);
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
        foreach (['line','shape','eraser','fill','text'] as $key) {
            $rules[$key] ??= true;
            if (!is_bool($rules[$key])) {
                throw new DomainException('Ungültige Werkzeugfreigabe.');
            }
        }
        $rules['pencil'] = true;
        if (!is_int($size) || $size < 0 || $size > ($rules['exclusive'] ? 3 : 6)) {
            throw new DomainException('Höchstens sechs Farben pro Person, bei eindeutigen Farben höchstens drei.');
        }
        $this->db->write(function () use ($room,$rules,$size): void {
            $this->db->query('UPDATE rooms SET settings=? WHERE id=?',[json_encode(array_intersect_key($rules,self::DEFAULTS),JSON_THROW_ON_ERROR),$room]);
            $this->redistribute($room, $size, $rules['exclusive'] === true);
        });
    }

    public function migratePalette(string $room): void
    {
        $rules = $this->rules($room);
        $rules['pencil'] = true;
        $rules['size'] = min($rules['size'], $rules['exclusive'] ? 3 : 6);
        $this->db->query('UPDATE rooms SET settings=? WHERE id=?',[json_encode($rules,JSON_THROW_ON_ERROR),$room]);
        $this->redistribute($room, $rules['size'], $rules['exclusive'], true);
    }

    private function redistribute(string $room, int $size, bool $exclusive, bool $migration = false): void
    {
        /** @var list<array{account:int,color:string,palette:string}> $rows */
        $rows = $this->db->query("SELECT account,color,palette FROM artists WHERE room=? AND role NOT IN ('viewer','removed') ORDER BY account",[$room])->fetchAll(\PDO::FETCH_ASSOC);
        $taken = [];
        $reserved = [];
        // Reserve existing colors for their owners before filling any gaps.
        foreach ($rows as $row) {
            /** @var list<string> $old */
            $old = json_decode($row['palette'],true,flags: JSON_THROW_ON_ERROR);
            $keep = [];
            foreach (array_unique(array_map('strtolower',[$row['color'], ...$old])) as $color) {
                if (in_array($color,self::COLORS,true) && (!$exclusive || !isset($taken[$color])) && count($keep) < max(1,$size)) {
                    $keep[] = $color;
                    $taken[$color] = true;
                }
            }
            $reserved[$row['account']] = $keep;
        }
        foreach ($rows as $row) {
            $palette = $reserved[$row['account']];
            $palette = $this->fill($palette,$taken,$size,$migration);
            $this->db->query('UPDATE artists SET color=?,palette=? WHERE room=? AND account=?',
                [$palette[0],json_encode($palette,JSON_THROW_ON_ERROR),$room,$row['account']]);
        }
    }

    /** @param list<string> $palette
     * @param array<string,bool> $used
     * @param list<string> $inactive
     * @return non-empty-list<string>
     */
    private function fill(array $palette, array &$used, int $size, bool $random = false, array $inactive = []): array
    {
        do {
            if ($palette !== [] && count($palette) >= $size) {
                break;
            }
            $available = array_values(array_diff(self::COLORS, array_keys($used), $palette));
            if ($available === []) {
                $available = array_values(array_diff($inactive,$palette));
            }
            if ($available === []) {
                $available = array_values(array_diff(self::COLORS,$palette));
            }
            $color = $available[$random ? array_rand($available) : 0];
            $palette[] = $color;
            $used[$color] = true;
        } while (count($palette) < $size);
        return $palette;
    }

    /** @return list<string> */
    private function colors(string $room, int $except): array
    {
        $colors = [];
        foreach ($this->db->query("SELECT palette FROM artists WHERE room=? AND role NOT IN ('viewer','removed') AND account<>?",[$room,$except])->fetchAll(\PDO::FETCH_COLUMN) as $json) {
            /** @var list<string> $palette */
            $palette = json_decode(is_string($json) ? $json : '[]',true,flags: JSON_THROW_ON_ERROR);
            array_push($colors,...$palette);
        }
        return $colors;
    }

    /** @param list<int> $online */
    private function assign(string $room, int $id, string $role, array $online = []): void
    {
        $rules = $this->rules($room);
        $size = max(1,$rules['size']);
        $json = $this->db->query('SELECT palette FROM artists WHERE room=? AND account=?',[$room,$id])->fetchColumn();
        /** @var list<string> $palette */
        $palette = is_string($json) ? json_decode($json,true,flags: JSON_THROW_ON_ERROR) : [];
        if (is_string($json) && ($role === 'viewer' || count($palette) >= $size)) {
            return;
        }
        $used = array_fill_keys($this->colors($room,$id),true);
        $inactive = [];
        $donors = [];
        if ($role !== 'viewer' && $rules['exclusive'] && count($used) + $size > count(self::COLORS)) {
            /** @var list<array{account:int,color:string,palette:string}> $rows */
            $rows = $this->db->query("SELECT account,color,palette FROM artists WHERE room=? AND account<>? AND role NOT IN ('viewer','removed') ORDER BY last_active,account",[$room,$id])->fetchAll(\PDO::FETCH_ASSOC);
            $occupied = [];
            foreach ($rows as $row) {
                /** @var list<string> $old */
                $old = json_decode($row['palette'],true,flags: JSON_THROW_ON_ERROR);
                if (in_array($row['account'],$online,true)) {
                    array_push($occupied,...$old);
                } else {
                    $donors[$row['account']] = [$old,$row['color']];
                    array_push($inactive,...$old);
                }
            }
            $inactive = array_values(array_diff($inactive,$occupied));
        }
        $palette = $role === 'viewer' ? [] : $this->fill($palette,$used,$size,false,$inactive);
        foreach ($donors as $account => [$old,$current]) {
            $remaining = array_values(array_diff($old,array_intersect($palette,$inactive)));
            if ($remaining !== $old) {
                $color = in_array($current,$remaining,true) ? $current : ($remaining[0] ?? '');
                $this->db->query('UPDATE artists SET palette=?,color=? WHERE room=? AND account=?',
                    [json_encode($remaining,JSON_THROW_ON_ERROR),$color,$room,$account]);
            }
        }
        $this->db->query('INSERT INTO artists(room,account,role,color,palette) VALUES(?,?,?,?,?) ON CONFLICT(room,account) DO UPDATE SET color=excluded.color,palette=excluded.palette',[$room,$id,$role,$palette[0] ?? '',json_encode($palette,JSON_THROW_ON_ERROR)]);
    }

    /** @param Actor $actor
     * @param list<int> $online
     */
    public function join(string $room, array $actor, array $online = []): void
    {
        $role = $this->role($room,$actor) ?? throw new DomainException('Room access denied.');
        // Elevated access is evaluated each time, never persisted as a membership grant.
        $this->db->write(fn () => $this->assign($room,$actor['id'],$role === 'admin' ? 'observer' : $role,$online));
    }

    public function depart(string $room, int $account): void
    {
        $this->db->query('UPDATE artists SET last_active=? WHERE room=? AND account=?',[time(),$room,$account]);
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
            || !in_array($color,self::COLORS,true)
            || ($rules['size'] > 0 && !in_array($color,(array)json_decode($json,true),true))
            || ($rules['exclusive'] && $rules['size'] === 0 && $this->color($room,$id) !== $color && in_array($color,$this->colors($room,$id),true))) {
            throw new DomainException('This color is unavailable.');
        }
        $this->db->query('UPDATE artists SET color=?,palette=? WHERE room=? AND account=?',
            [$color,$rules['size'] > 0 ? $json : json_encode([$color],JSON_THROW_ON_ERROR),$room,$id]);
    }

    /** @return list<array<string,mixed>> */
    public function palettes(string $room): array
    {
        /** @var list<array<string,mixed>> $rows */
        $rows = $this->db->query("SELECT account,name,color,palette,CASE WHEN rooms.owner=account OR role='observer' THEN 'admin' ELSE role END AS role FROM artists JOIN accounts ON accounts.id=account JOIN rooms ON rooms.id=room WHERE room=? AND role<>'removed' ORDER BY name",[$room])->fetchAll(\PDO::FETCH_ASSOC);
        return $rows;
    }
}
