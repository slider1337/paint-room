<?php

declare(strict_types=1);

namespace PaintRoom\Server;

use PDO;

final readonly class Storage
{
    public const int MAX_FRAMES = 8192;
    public const int MAX_BYTES = 2 * 1024 * 1024;
    private PDO $db;

    public function __construct(string $file)
    {
        $this->db = new PDO('sqlite:' . $file, options: [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $this->db->exec('PRAGMA busy_timeout=5000');
        $this->db->exec('CREATE TABLE IF NOT EXISTS strokes (
            seq INTEGER PRIMARY KEY, room TEXT NOT NULL, frame TEXT NOT NULL
        );
        CREATE INDEX IF NOT EXISTS room_order ON strokes(room, seq);
        CREATE TABLE IF NOT EXISTS accounts (
            id INTEGER PRIMARY KEY, github_id INTEGER NOT NULL UNIQUE, name TEXT NOT NULL
        );
        CREATE TABLE IF NOT EXISTS rooms (id TEXT PRIMARY KEY, title TEXT NOT NULL, owner INTEGER NOT NULL, public INTEGER NOT NULL, settings TEXT NOT NULL DEFAULT \'{}\');
        INSERT OR IGNORE INTO rooms(id,title,owner,public) VALUES (\'main\',\'Main\',0,1);
        CREATE TABLE IF NOT EXISTS artists (room TEXT NOT NULL, account INTEGER NOT NULL, role TEXT NOT NULL, color TEXT NOT NULL, palette TEXT NOT NULL, PRIMARY KEY(room,account));
        CREATE TABLE IF NOT EXISTS invitations (digest TEXT PRIMARY KEY, room TEXT NOT NULL, role TEXT NOT NULL);
        CREATE TABLE IF NOT EXISTS sessions (
            digest TEXT PRIMARY KEY, account INTEGER NOT NULL, expires INTEGER NOT NULL
        )');
        $this->write(function (): void {
            if (!$this->query("SELECT 1 FROM pragma_table_info('invitations') WHERE name='expires'")->fetchColumn()) {
                $this->query('ALTER TABLE invitations ADD COLUMN expires INTEGER');
                $this->query('UPDATE invitations SET expires=?',[time()+604800]);
            }
            if (!$this->query("SELECT 1 FROM pragma_table_info('artists') WHERE name='granted'")->fetchColumn()) {
                // Before visibility changes existed, a viewer in a private room required an invitation.
                $legacy = !$this->query("SELECT 1 FROM sqlite_master WHERE name='snapshots'")->fetchColumn();
                $this->query('ALTER TABLE artists ADD COLUMN granted INTEGER NOT NULL DEFAULT 0');
                $this->query("UPDATE artists SET granted=1 WHERE role='admin' OR (role='artist' AND room<>'main') OR (role='viewer' AND room='main')
                    OR (CAST(? AS INTEGER)=1 AND role='viewer' AND room IN (SELECT id FROM rooms WHERE public<>1))",[(int)$legacy]);
            }
            $this->query('CREATE TABLE IF NOT EXISTS snapshots(id INTEGER PRIMARY KEY,room TEXT NOT NULL,name TEXT NOT NULL,created INTEGER NOT NULL,author TEXT,kind TEXT NOT NULL,image TEXT NOT NULL)');
            $this->query('CREATE INDEX IF NOT EXISTS room_snapshots ON snapshots(room,id)');
            $this->query('CREATE TABLE IF NOT EXISTS snapshot_frames(snapshot INTEGER NOT NULL,seq INTEGER NOT NULL,frame TEXT NOT NULL,PRIMARY KEY(snapshot,seq))');
            $this->query('CREATE TABLE IF NOT EXISTS visits(account INTEGER NOT NULL,room TEXT NOT NULL,visited INTEGER NOT NULL,edited INTEGER,PRIMARY KEY(account,room))');
            $this->query('CREATE TABLE IF NOT EXISTS presence(room TEXT PRIMARY KEY,artists INTEGER NOT NULL,viewers INTEGER NOT NULL,avatars TEXT NOT NULL)');
            $this->query('CREATE TABLE IF NOT EXISTS previews(room TEXT PRIMARY KEY,created INTEGER NOT NULL,image TEXT NOT NULL,dirty INTEGER NOT NULL DEFAULT 0)');
            $this->query('CREATE TRIGGER IF NOT EXISTS preview_append AFTER INSERT ON strokes BEGIN UPDATE previews SET dirty=1 WHERE room=NEW.room AND dirty=0; END');
            $this->query('CREATE TRIGGER IF NOT EXISTS preview_clear AFTER DELETE ON strokes BEGIN UPDATE previews SET dirty=1 WHERE room=OLD.room AND dirty=0; END');
            $this->query('CREATE TABLE IF NOT EXISTS email_accounts(email TEXT PRIMARY KEY,account INTEGER NOT NULL UNIQUE,password TEXT)');
            $this->query('CREATE TABLE IF NOT EXISTS email_tokens(email TEXT NOT NULL,kind TEXT NOT NULL,digest TEXT NOT NULL UNIQUE,
                expires INTEGER NOT NULL,issued INTEGER NOT NULL,name TEXT NOT NULL,password TEXT,PRIMARY KEY(email,kind))');
            $this->query('CREATE TABLE IF NOT EXISTS login_attempts(email TEXT PRIMARY KEY, started INTEGER NOT NULL, attempts INTEGER NOT NULL)');
            $this->query('CREATE TABLE IF NOT EXISTS linked_providers(provider TEXT NOT NULL,subject TEXT NOT NULL,account INTEGER NOT NULL,PRIMARY KEY(provider,subject))');
        });
        $this->write(function (): void {
            if ($this->query("SELECT 1 FROM pragma_table_info('artists') WHERE name='last_active'")->fetchColumn() === false) {
                $this->db->exec("ALTER TABLE artists ADD COLUMN last_active INTEGER NOT NULL DEFAULT 0;
                    UPDATE artists SET palette='[]',color='' WHERE role='viewer'");
                $rooms = new Rooms($this);
                foreach ($this->query('SELECT id FROM rooms')->fetchAll(PDO::FETCH_COLUMN) as $room) {
                    if (is_string($room)) {
                        $rooms->migratePalette($room);
                    }
                }
            }
            $this->db->exec('CREATE TABLE IF NOT EXISTS actions (
                seq INTEGER PRIMARY KEY, room TEXT NOT NULL, account INTEGER NOT NULL, gesture TEXT NOT NULL,
                undone INTEGER NOT NULL DEFAULT 0, UNIQUE(room,account,gesture))');
            $this->query('CREATE TRIGGER IF NOT EXISTS preview_history AFTER UPDATE OF undone ON actions BEGIN UPDATE previews SET dirty=1 WHERE room=NEW.room AND dirty=0; END');
        });
        $this->write(function (): void {
            if (!$this->query("SELECT 1 FROM sqlite_master WHERE name='canvas_usage'")->fetchColumn()) {
                $this->db->exec("CREATE TABLE canvas_usage(room TEXT PRIMARY KEY, frames INTEGER NOT NULL, bytes INTEGER NOT NULL, revision INTEGER NOT NULL);
                    INSERT INTO canvas_usage SELECT room,count(*),sum(length(CAST(frame AS BLOB))),1 FROM strokes GROUP BY room;
                    CREATE TRIGGER count_stroke AFTER INSERT ON strokes BEGIN
                        INSERT INTO canvas_usage VALUES(NEW.room,1,length(CAST(NEW.frame AS BLOB)),1)
                        ON CONFLICT(room) DO UPDATE SET frames=frames+1,bytes=bytes+excluded.bytes,revision=revision+1;
                    END;
                    CREATE TRIGGER discount_stroke AFTER DELETE ON strokes BEGIN
                        UPDATE canvas_usage SET frames=frames-1,bytes=bytes-length(CAST(OLD.frame AS BLOB)),revision=revision+1 WHERE room=OLD.room;
                    END;
                    CREATE TRIGGER revise_history AFTER UPDATE OF undone ON actions BEGIN
                        UPDATE canvas_usage SET revision=revision+1 WHERE room=NEW.room;
                    END;
                    ALTER TABLE snapshots ADD COLUMN revision INTEGER;
                    ALTER TABLE snapshots ADD COLUMN bytes INTEGER NOT NULL DEFAULT 0;
                    ALTER TABLE snapshots ADD COLUMN frames INTEGER NOT NULL DEFAULT 0;
                    UPDATE snapshots SET bytes=length(image)+coalesce((SELECT sum(length(CAST(frame AS BLOB))) FROM snapshot_frames WHERE snapshot=snapshots.id),0),
                        frames=(SELECT count(*) FROM snapshot_frames WHERE snapshot=snapshots.id);
                    CREATE TABLE work_windows(scope TEXT NOT NULL,kind TEXT NOT NULL,window INTEGER NOT NULL,used INTEGER NOT NULL,PRIMARY KEY(scope,kind))");
            }
            if ($this->query("SELECT 1 FROM pragma_table_info('accounts') WHERE name='social_provider'")->fetchColumn() !== false) {
                return;
            }
            $this->db->exec("CREATE TABLE provider_accounts (
                id INTEGER PRIMARY KEY, github_id INTEGER UNIQUE, name TEXT NOT NULL,
                social_provider TEXT, social_subject TEXT, UNIQUE(social_provider, social_subject),
                CHECK ((github_id IS NOT NULL AND social_provider IS NULL AND social_subject IS NULL) OR
                       (github_id IS NULL AND social_provider IS NOT NULL AND social_subject IS NOT NULL))
            );
            INSERT INTO provider_accounts(id, github_id, name) SELECT id, github_id, name FROM accounts;
            DROP TABLE accounts;
            ALTER TABLE provider_accounts RENAME TO accounts");
        });
    }

    /** @param list<int|string|null> $params */
    public function query(string $sql, array $params = []): \PDOStatement
    {
        $statement = $this->db->prepare($sql);
        $statement->execute($params);
        return $statement;
    }

    /** @template T
     * @param \Closure(): T $action
     * @return T
     */
    public function write(\Closure $action): mixed
    {
        $this->db->exec('BEGIN IMMEDIATE');
        try {
            $result = $action();
            $this->db->exec('COMMIT');
            return $result;
        } catch (\Throwable $error) {
            $this->db->exec('ROLLBACK');
            throw $error;
        }
    }

    public function append(string $room, string $frame): void
    {
        $added = $this->query('INSERT INTO strokes(room,frame) SELECT ?,?
            WHERE NOT EXISTS (SELECT 1 FROM canvas_usage WHERE room=? AND (frames>=CAST(? AS INTEGER) OR bytes+?>CAST(? AS INTEGER))) AND CAST(? AS INTEGER)<=CAST(? AS INTEGER)',
            [$room,$frame,$room,self::MAX_FRAMES,strlen($frame),self::MAX_BYTES,strlen($frame),self::MAX_BYTES])->rowCount();
        if ($added === 0) {
            throw new \DomainException('Die Leinwand hat ihr Speicherlimit erreicht.');
        }
    }

    public function record(string $room, int $account, string $gesture, string $frame): void
    {
        $this->write(function () use ($room,$account,$gesture,$frame): void {
            $new = $this->query('INSERT OR IGNORE INTO actions(room,account,gesture) VALUES(?,?,?)',[$room,$account,$gesture])->rowCount();
            if ($new > 0) {
                // Invalidate this artist's redo branch when starting a different action.
                $this->query('UPDATE actions SET undone=2 WHERE room=? AND account=? AND undone=1',[$room,$account]);
            }
            $this->append($room,$frame);
        });
    }

    public function history(string $room, int $account, bool $redo): bool
    {
        $order = $redo ? 'ASC' : 'DESC';
        return $this->query("UPDATE actions SET undone=? WHERE seq=(SELECT seq FROM actions
            WHERE room=? AND account=? AND undone=? ORDER BY seq $order LIMIT 1)",
            [(int)!$redo,$room,$account,(int)$redo])->rowCount() > 0;
    }

    public function clear(string $room): void
    {
        $this->write(fn() => $this->clearPicture($room));
    }

    /** Caller owns the transaction. */
    public function clearPicture(string $room): void
    {
        $this->query('DELETE FROM strokes WHERE room=?',[$room]);
        $this->query('DELETE FROM actions WHERE room=?',[$room]);
        $this->query('DELETE FROM previews WHERE room=?',[$room]);
    }

    /** @return array{frames:int,bytes:int,revision:int} */
    public function usage(string $room): array
    {
        /** @var array{frames:int,bytes:int,revision:int}|false $row */
        $row = $this->query('SELECT frames,bytes,revision FROM canvas_usage WHERE room=?',[$room])->fetch(PDO::FETCH_ASSOC);
        return $row === false ? ['frames'=>0,'bytes'=>0,'revision'=>0] : $row;
    }

    /** Fixed windows shared by all connections, including after reconnects. */
    public function charge(string $scope,string $kind,int $cost,int $limit,int $seconds): void
    {
        $window = intdiv(time(),$seconds);
        $used = $this->query('INSERT INTO work_windows SELECT ?,?,?,CAST(? AS INTEGER) WHERE CAST(? AS INTEGER)<=CAST(? AS INTEGER)
            ON CONFLICT(scope,kind) DO UPDATE SET window=excluded.window,
                used=CASE WHEN window=excluded.window THEN used+excluded.used ELSE excluded.used END
            WHERE window<>excluded.window OR used+excluded.used<=CAST(? AS INTEGER)',
            [$scope,$kind,$window,$cost,$cost,$limit,$limit])->rowCount();
        if ($used === 0) {
            throw new \DomainException('Arbeitslimit erreicht. Bitte kurz warten.');
        }
    }

    /** @return iterable<string> */
    public function picture(string $room): iterable
    {
        $usage = $this->usage($room);
        if ($usage['frames'] > self::MAX_FRAMES || $usage['bytes'] > self::MAX_BYTES) {
            throw new \DomainException('Dieser Altbestand überschreitet das Wiedergabelimit.');
        }
        $query = $this->db->prepare("SELECT frame FROM strokes s WHERE room=? AND NOT EXISTS (SELECT 1 FROM actions a WHERE a.room=s.room AND a.account=json_extract(CASE WHEN json_valid(s.frame) THEN s.frame END, '$.data.account') AND a.gesture=json_extract(CASE WHEN json_valid(s.frame) THEN s.frame END, '$.data.gesture') AND a.undone<>0) ORDER BY seq");
        $query->execute([$room]);
        while (is_string($frame = $query->fetchColumn())) {
            yield $frame;
        }
    }

    public function signIn(int $githubId, string $name): string
    {
        return $this->signInWithProvider('github', (string) $githubId, $name);
    }

    public function signInWithProvider(string $provider, string $subject, string $name, ?string $verifiedEmail = null): string
    {
        return $this->write(fn(): string => $this->providerSession($provider,$subject,$name,$verifiedEmail));
    }

    /** Called inside the identity transaction, including after an email challenge. */
    public function providerSession(string $provider,string $subject,string $name,?string $verifiedEmail): string
    {
        $linked = $this->query('SELECT account FROM linked_providers WHERE provider=? AND subject=?',[$provider,$subject])->fetchColumn();
        if (is_int($linked)) {
            return $this->session($linked);
        }
        if ($verifiedEmail !== null) {
            $email = strtolower($verifiedEmail);
            $owner = $this->query('SELECT account FROM email_accounts WHERE email=?',[$email])->fetchColumn();
            $existing = $this->query('SELECT id FROM accounts WHERE social_provider=? AND social_subject=?',[$provider,$subject])->fetchColumn();
            if (is_int($owner) && ($existing === false || $owner === $existing)) {
                $this->query('INSERT INTO linked_providers VALUES(?,?,?)',[$provider,$subject,$owner]);
                return $this->session($owner);
            }
        }
        if ($provider === 'github') {
            $account = $this->query('INSERT INTO accounts(github_id, name) VALUES (?, ?)
                ON CONFLICT(github_id) DO UPDATE SET name=excluded.name RETURNING id', [$subject, $name]);
        } else {
            $account = $this->query('INSERT INTO accounts(social_provider, social_subject, name) VALUES (?, ?, ?)
                ON CONFLICT(social_provider, social_subject) DO UPDATE SET name=excluded.name RETURNING id',
                [$provider, $subject, $name]);
        }
        $id = $account->fetchColumn();
        $account->closeCursor();
        if (!is_int($id)) {
            throw new \RuntimeException('Unable to resolve local account.');
        }
        if ($verifiedEmail !== null) {
            $this->query('INSERT OR IGNORE INTO linked_providers VALUES(?,?,?)',[$provider,$subject,$id]);
            $this->query('INSERT OR IGNORE INTO email_accounts(email,account) VALUES(?,?)',[strtolower($verifiedEmail),$id]);
        }
        return $this->session($id);
    }

    public function session(int $id): string
    {
        $token = bin2hex(random_bytes(32));
        $this->query('DELETE FROM sessions WHERE expires<=?', [time()]);
        $this->query('INSERT INTO sessions(digest, expires, account) VALUES (?, ?, ?)',
            [hash('sha256', $token), time() + 86400, $id]);
        return $token;
    }

    /** @return array{id: int, name: string, superadmin: bool}|null */
    public function account(string $token, string $adminId): ?array
    {
        $query = $this->db->prepare('SELECT a.id,a.name,a.github_id FROM sessions s
            JOIN accounts a ON a.id=s.account WHERE s.digest=? AND s.expires>?');
        $query->execute([hash('sha256', $token), time()]);
        $row = $query->fetch(PDO::FETCH_ASSOC);
        if (!is_array($row) || !is_int($row['id']) || !is_string($row['name'])) {
            return null;
        }
        return ['id' => $row['id'], 'name' => $row['name'], 'superadmin' => is_int($row['github_id']) && (string) $row['github_id'] === $adminId];
    }

    public function logout(string $token): void
    {
        $this->db->prepare('DELETE FROM sessions WHERE digest=?')->execute([hash('sha256', $token)]);
    }
}
