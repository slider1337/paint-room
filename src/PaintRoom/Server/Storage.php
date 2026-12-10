<?php

declare(strict_types=1);

namespace PaintRoom\Server;

use PDO;

final readonly class Storage
{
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
    }

    /** @param list<int|string> $params */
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
        $this->db->prepare('INSERT INTO strokes(room,frame) VALUES (?,?)')->execute([$room, $frame]);
    }

    public function clear(string $room): void
    {
        $this->db->prepare('DELETE FROM strokes WHERE room=?')->execute([$room]);
    }

    /** @return iterable<string> */
    public function picture(string $room): iterable
    {
        $query = $this->db->prepare('SELECT frame FROM strokes WHERE room=? ORDER BY seq');
        $query->execute([$room]);
        while (is_string($frame = $query->fetchColumn())) {
            yield $frame;
        }
    }

    public function signIn(int $githubId, string $name): string
    {
        $this->db->prepare('INSERT INTO accounts(github_id,name) VALUES (?,?)
            ON CONFLICT(github_id) DO UPDATE SET name=excluded.name')->execute([$githubId, $name]);
        $token = bin2hex(random_bytes(32));
        $this->db->prepare('DELETE FROM sessions WHERE expires<=?')->execute([time()]);
        $this->db->prepare('INSERT INTO sessions SELECT ?, id, ? FROM accounts WHERE github_id=?')
            ->execute([hash('sha256', $token), time() + 86400, $githubId]);
        return $token;
    }

    /** @return array{id: int, name: string, superadmin: bool}|null */
    public function account(string $token, string $adminId): ?array
    {
        $query = $this->db->prepare('SELECT a.id,a.name,a.github_id FROM sessions s
            JOIN accounts a ON a.id=s.account WHERE s.digest=? AND s.expires>?');
        $query->execute([hash('sha256', $token), time()]);
        $row = $query->fetch(PDO::FETCH_ASSOC);
        if (!is_array($row) || !is_int($row['id']) || !is_string($row['name']) || !is_int($row['github_id'])) {
            return null;
        }
        return ['id' => $row['id'], 'name' => $row['name'], 'superadmin' => (string) $row['github_id'] === $adminId];
    }

    public function logout(string $token): void
    {
        $this->db->prepare('DELETE FROM sessions WHERE digest=?')->execute([hash('sha256', $token)]);
    }
}
