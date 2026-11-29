<?php

namespace App\Tests\Cache;

use App\Cache\WriteTracker;
use App\Tests\DatabaseTestCase;
use App\Entity\Editor;
use Doctrine\DBAL\Connection;

/** RM3968: only the tables really written mark the cached pages as stale. */
final class WriteTrackerTest extends DatabaseTestCase
{
    public function testTheTablesWrittenAreNotedNotTheOthers(): void
    {
        $t = new WriteTracker();
        $t->record('SELECT * FROM module', 10);
        $t->record("UPDATE editor SET name = 'x' WHERE id = 1", 0);
        self::assertSame([], $t->take(), 'a read, or a write that changed nothing');
        $t->record('UPDATE "public"."editor" SET name = ? WHERE id = ?', 1);
        $t->record('INSERT INTO cache_stamp (name) VALUES (?) ON CONFLICT (name) DO UPDATE SET version = 1', 1);
        $t->record('TRUNCATE partner', 0);
        $t->record('WITH x AS (SELECT 1) DELETE FROM module_source WHERE id IN (SELECT 1)', 3);
        self::assertSame(['editor', 'partner', 'module_source'], $t->take());
        self::assertSame([], $t->take(), 'forgotten once taken');
    }

    public function testAWriteThroughTheDatabaseBumpsItsStampAndOnlyIt(): void
    {
        $em = $this->resetSchema();
        $em->persist(new Editor('acme', 'Acme'));
        $em->flush();
        /** @var Connection $db */
        $db = static::getContainer()->get(Connection::class);
        $stamp = static fn (string $t) => $db->fetchOne('SELECT version FROM cache_stamp WHERE name = ?', [$t]);
        self::assertSame(1, (int) $stamp('editor'), 'the ORM insert');
        self::assertFalse($stamp('module'));
        $db->executeStatement("UPDATE editor SET name = 'Acme' WHERE slug = 'acme'"); // same value: still a row written
        $db->executeStatement("UPDATE editor SET name = 'Other' WHERE slug = 'nobody'"); // no row
        static::getContainer()->get(\App\Cache\StampListener::class)->flush();
        self::assertSame(2, (int) $stamp('editor'));
    }
}
