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
}
