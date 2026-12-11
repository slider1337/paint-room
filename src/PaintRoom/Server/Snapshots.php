<?php

declare(strict_types=1);

namespace PaintRoom\Server;

use DomainException;

final readonly class Snapshots
{
    public function __construct(private Storage $db) {}

    /** @return list<array<string,mixed>> */
    public function entries(string $room): array
    {
        /** @var list<array<string,mixed>> $rows */
        $rows=$this->db->query('SELECT id,name,created,author,kind FROM snapshots WHERE room=? ORDER BY id DESC',[$room])->fetchAll(\PDO::FETCH_ASSOC);
        return $rows;
    }

    public function thumbnail(string $room,int $id): ?string
    {
        $image=$this->db->query('SELECT image FROM snapshots WHERE room=? AND id=?',[$room,$id])->fetchColumn();
        return is_string($image) ? base64_decode($image) : null;
    }

    public function save(string $room,string $author): int
    {
        return $this->db->write(fn(): int => $this->capture($room,'manual',$author));
    }

    private function capture(string $room,string $kind,?string $author=null): int
    {
        $date = new \DateTimeImmutable('now',new \DateTimeZone('Europe/Berlin'));
        $name=match ($kind) {
            'manual'=>'Zwischenstand '.$date->format('H:i'),
            'restore'=>'Automatisch vor dem Wiederherstellen',
            default=>'Automatisch vor dem Leeren',
        };
        $image=Preview::render($this->db->picture($room));
        $id=$this->db->query('INSERT INTO snapshots(room,name,created,author,kind,image) VALUES(?,?,?,?,?,?) RETURNING id',
            [$room,$name,$date->getTimestamp(),$author,$kind,base64_encode($image)])->fetchColumn();
        if (!is_int($id)) {
            throw new \RuntimeException('Zwischenstand konnte nicht gespeichert werden.');
        }
        $seq=0;
        foreach ($this->db->picture($room) as $frame) {
            $this->db->query('INSERT INTO snapshot_frames VALUES(?,?,?)',[$id,$seq++,$frame]);
        }
        return $id;
    }

    public function clear(string $room,bool $backup): void
    {
        $this->db->write(function () use ($room,$backup): void {
            if ($backup) {
                $this->capture($room,'clear');
            }
            $this->db->clearPicture($room);
        });
    }

    private function requireEntry(string $room,int $id): void
    {
        if (!$this->db->query('SELECT 1 FROM snapshots WHERE room=? AND id=?',[$room,$id])->fetchColumn()) {
            throw new DomainException('Zwischenstand nicht gefunden.');
        }
    }

    private function copy(int $id,string $target): void
    {
        $this->db->query('INSERT INTO strokes(room,frame) SELECT ?,frame FROM snapshot_frames WHERE snapshot=? ORDER BY seq',[$target,$id]);
    }

    public function restore(string $room,int $id): void
    {
        $this->db->write(function () use ($room,$id): void {
            $this->requireEntry($room,$id);
            $this->capture($room,'restore');
            $this->db->clearPicture($room);
            $this->copy($id,$room);
        });
    }

    /** @param array{id:int,name:string,superadmin:bool} $actor
     */
    public function fork(string $room,int $id,array $actor,string $name,int $visibility): string
    {
        return $this->db->write(function () use ($room,$id,$actor,$name,$visibility): string {
            $this->requireEntry($room,$id);
            $rooms=new Rooms($this->db);
            $target=$rooms->create($actor,$name,false);
            $rooms->visibility($target,$actor,$visibility);
            $this->copy($id,$target);
            return $target;
        });
    }
}
