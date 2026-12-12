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

    public const int MAX_COUNT = 32;
    public const int MAX_BYTES = 16 * 1024 * 1024;

    public function save(string $room,string $author): int
    {
        $revision = $this->db->usage($room)['revision'];
        $existing = $this->db->query("SELECT id FROM snapshots WHERE room=? AND revision=? AND kind='manual' ORDER BY id DESC LIMIT 1",
            [$room,$revision])->fetchColumn();
        return is_int($existing) ? $existing : $this->capture($room,'manual',$author);
    }

    private function checkCapacity(string $room,int $bytes): void
    {
        if ($this->db->query('SELECT count(*)>=CAST(? AS INTEGER) OR coalesce(sum(bytes),0)+?>CAST(? AS INTEGER) FROM snapshots WHERE room=?',
            [self::MAX_COUNT,$bytes,self::MAX_BYTES,$room])->fetchColumn() === 1) {
            throw new DomainException('Der Speicherplatz für Zwischenstände dieses Raums ist ausgeschöpft.');
        }
    }

    /** The optional change and its backup commit together. Rendering holds no write lock.
     * @param (\Closure():void)|null $change
     */
    private function capture(string $room,string $kind,?string $author=null,?\Closure $change=null): int
    {
        $this->db->charge($room,'snapshot',1,6,60);
        $usage = $this->db->usage($room);
        $this->checkCapacity($room,0);
        $frames = iterator_to_array($this->db->picture($room),false);
        $bytes = 0;
        foreach ($frames as $frame) {
            $bytes += strlen($frame);
        }
        $this->checkCapacity($room,$bytes);
        $image = base64_encode(Preview::render($frames));
        $bytes += strlen($image);
        $date = new \DateTimeImmutable('now',new \DateTimeZone('Europe/Berlin'));
        $name = match ($kind) {
            'manual'=>'Zwischenstand '.$date->format('H:i'),
            'restore'=>'Automatisch vor dem Wiederherstellen',
            default=>'Automatisch vor dem Leeren',
        };
        return $this->db->write(function () use ($room,$usage,$name,$date,$author,$kind,$image,$bytes,$frames,$change): int {
            if ($this->db->usage($room)['revision'] !== $usage['revision']) {
                throw new DomainException('Die Leinwand wurde inzwischen geändert. Bitte erneut versuchen.');
            }
            $this->checkCapacity($room,$bytes);
            $id = $this->db->query('INSERT INTO snapshots(room,name,created,author,kind,image,bytes,frames,revision)
                VALUES(?,?,?,?,?,?,?,?,?) RETURNING id',[$room,$name,$date->getTimestamp(),$author,$kind,$image,$bytes,count($frames),$usage['revision']])->fetchColumn();
            if (!is_int($id)) {
                throw new \RuntimeException('Zwischenstand konnte nicht gespeichert werden.');
            }
            foreach (array_chunk($frames,128,true) as $chunk) {
                $values = implode(',',array_fill(0,count($chunk),'(?,?,?)'));
                $params = [];
                foreach ($chunk as $seq=>$frame) {
                    array_push($params,$id,$seq,$frame);
                }
                $this->db->query('INSERT INTO snapshot_frames VALUES '.$values,$params);
            }
            if ($change !== null) {
                $change();
            }
            return $id;
        });
    }

    public function clear(string $room,bool $backup): void
    {
        if ($backup) {
            $this->capture($room,'clear',change: fn() => $this->db->clearPicture($room));
        } else {
            $this->db->clear($room);
        }
    }

    public function frameCount(string $room,int $id): int
    {
        $frames = $this->db->query('SELECT frames FROM snapshots WHERE room=? AND id=? AND frames<=CAST(? AS INTEGER) AND bytes-length(image)<=CAST(? AS INTEGER)',[$room,$id,Storage::MAX_FRAMES,Storage::MAX_BYTES])->fetchColumn();
        if (!is_int($frames)) {
            throw new DomainException('Zwischenstand fehlt oder überschreitet das Leinwandlimit.');
        }
        return $frames;
    }

    private function copy(int $id,string $target): void
    {
        $this->db->query('INSERT INTO strokes(room,frame) SELECT ?,frame FROM snapshot_frames WHERE snapshot=? ORDER BY seq',[$target,$id]);
    }

    public function restore(string $room,int $id): void
    {
        $this->frameCount($room,$id);
        $this->capture($room,'restore',change: function () use ($room,$id): void {
            $this->db->clearPicture($room);
            $this->copy($id,$room);
        });
    }

    /** @param array{id:int,name:string,superadmin:bool} $actor
     */
    public function fork(string $room,int $id,array $actor,string $name,int $visibility): string
    {
        $this->db->charge($room,'fork',1,6,60);
        return $this->db->write(function () use ($room,$id,$actor,$name,$visibility): string {
            $this->frameCount($room,$id);
            $rooms=new Rooms($this->db);
            $target=$rooms->create($actor,$name,false);
            $rooms->visibility($target,$actor,$visibility);
            $this->copy($id,$target);
            return $target;
        });
    }
}
