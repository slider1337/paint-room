<?php

declare(strict_types=1);

use PaintRoom\Server\Storage;
use PHPUnit\Framework\TestCase;

final class StorageTest extends TestCase
{
    public function testRestartReplayAndRoomScopedClear(): void
    {
        $file = tempnam(sys_get_temp_dir(), 'paint-');
        self::assertIsString($file);
        try {
            $first = new Storage($file);
            $first->append('main', 'one');
            $first->append('other', 'separate');
            $first->append('main', 'two');
            unset($first);
            $afterRestart = new Storage($file);
            self::assertSame(['one', 'two'], iterator_to_array($afterRestart->picture('main')));
            $afterRestart->clear('main');
            self::assertSame([], iterator_to_array((new Storage($file))->picture('main')));
            self::assertSame(['separate'], iterator_to_array($afterRestart->picture('other')));
        } finally {
            unlink($file);
        }
    }

    public function testCanvasBytesAndWorkWindowsAreIsolated(): void
    {
        $db=new Storage(':memory:');
        $db->append('main',str_repeat('a',Storage::MAX_BYTES));
        try {
            $db->record('main',1,'full','x');
            self::fail('Canvas limit expected');
        } catch (DomainException) {
            self::assertSame(0,$db->query('SELECT count(*) FROM actions')->fetchColumn());
        }
        $db->append('other','x');
        $db->clear('main');
        $db->append('main','y');
        self::assertSame(1,$db->usage('main')['bytes']);
        $db->charge('main','replay',2,2,PHP_INT_MAX);
        $db->charge('other','replay',1,2,PHP_INT_MAX);
        $this->expectException(DomainException::class);
        $db->charge('main','replay',1,2,PHP_INT_MAX);
    }

    public function testStableIdentityAndIndependentSessions(): void
    {
        $storage = new Storage(':memory:');
        $first = $storage->signIn(42, 'old');
        $before = $storage->account($first, '42');
        self::assertNotNull($before);
        $second = $storage->signIn(42, 'new');
        $other = $storage->signIn(7, 'old');
        self::assertSame(['id' => $before['id'], 'name' => 'new', 'superadmin' => true], $storage->account($second, '42'));
        self::assertNotSame($first, $second);
        $otherAccount = $storage->account($other, '42');
        self::assertNotNull($otherAccount);
        self::assertFalse($otherAccount['superadmin']);
        self::assertNotSame($before['id'], $otherAccount['id']);
        $storage->logout($first);
        self::assertNull($storage->account($first, '42'));
        self::assertNotNull($storage->account($second, '42'));
    }

    public function testUpgradePreservesExistingSessionAndAccountId(): void
    {
        $file = tempnam(sys_get_temp_dir(), 'paint-auth-upgrade');
        self::assertIsString($file);
        try {
            $legacy = new PDO('sqlite:' . $file);
            $legacy->exec("CREATE TABLE accounts (id INTEGER PRIMARY KEY, github_id INTEGER NOT NULL UNIQUE, name TEXT NOT NULL);
                CREATE TABLE sessions (digest TEXT PRIMARY KEY, account INTEGER NOT NULL, expires INTEGER NOT NULL);
                INSERT INTO accounts VALUES (17, 42, 'Alex')");
            $legacy->prepare('INSERT INTO sessions VALUES (?,17,?)')->execute([hash('sha256','old-session'), time()+600]);
            $storage = new Storage($file);
            $expected = ['id'=>17,'name'=>'Alex','superadmin'=>true];
            self::assertSame($expected, $storage->account('old-session','42'));
            $storage->signInWithProvider('google','42','Alex');
            $again = new Storage($file);
            self::assertSame($expected, $again->account($again->signIn(42,'Alex'),'42'));
        } finally {
            unlink($file);
        }
    }
}
