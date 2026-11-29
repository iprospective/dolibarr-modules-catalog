<?php

namespace App\Tests\DataBatch;

use App\DataBatch\BatchApplier;
use App\DataBatch\BatchExporter;
use App\DataBatch\RowCodec;
use App\Docs\RawStore;
use App\Entity\Editor;
use App\Entity\Module;
use App\Entity\ModuleSource;
use App\Enum\SourceType;
use App\Tests\DatabaseTestCase;
use Doctrine\DBAL\Connection;

/** RM3968: batches of data, by natural key — the differences only, in order, idempotent. */
final class BatchTest extends DatabaseTestCase
{
    public function testABatchCarriesTheDifferencesAndRebuildsTheSameCatalogue(): void
    {
        $em = $this->resetSchema();
        /** @var Connection $db */
        $db = static::getContainer()->get(Connection::class);
        $root = sys_get_temp_dir().'/dmc-batch-test-'.bin2hex(random_bytes(4));
        $exporter = new BatchExporter($db, new RawStore($root, '/unused'));
        $applier = new BatchApplier($db);

        // state A
        $em->persist($acme = new Editor('acme', 'Acme'));
        $em->persist($stock = (new Module('acmestock', 'modAcmeStock', 'Acme Stock'))->setEditor($acme));
        $em->persist($old = new Module('oldmod', 'modOldMod', 'Old module'));
        $stock->addSource($s = new ModuleSource($stock, SourceType::Github, 'https://github.com/acme/stock#core/modules/modAcmeStock.class.php'));
        $s->record(['version' => '1.0']);
        $em->flush();
        $a = $this->snapshot($db);
        $full = $exporter->export('état A', true)['file'];
        self::assertNull($exporter->export('rien')['file'], 'nothing changed: no batch');

        // state B: a change, an addition, a removal
        $stock->setName('Acme Stock Pro');
        $em->persist((new Module('newmod', 'modNewMod', 'New module'))->setEditor($acme));
        $em->remove($old);
        $em->flush();
        $b = $this->snapshot($db);
        $diff = $exporter->export('A → B')['file'];
        self::assertNotNull($diff);
        [$manifest] = BatchApplier::open($diff);
        self::assertSame(['insert' => 1, 'update' => 1, 'delete' => 1], $manifest['counts']['module']);
        self::assertArrayNotHasKey('editor', $manifest['counts'], 'only what changed');

        // back to A with the snapshot, then the difference: B again, ids aside
        $this->expectOrderRefused($applier, $diff);
        $stats = $applier->apply($full);
        self::assertSame(1, $stats['module']['insert'], 'oldmod comes back');
        self::assertSame(1, $stats['module']['delete'], 'newmod goes');
        self::assertSame($a, $this->snapshot($db));
        $applier->apply($diff);
        self::assertSame($b, $this->snapshot($db));
        try {
            $applier->apply($diff);
            self::fail('a batch is applied once');
        } catch (\RuntimeException $e) {
            self::assertStringContainsString('déjà appliqué', $e->getMessage());
        }
        (new \Symfony\Component\Filesystem\Filesystem())->remove($root);
    }

    private function expectOrderRefused(BatchApplier $applier, string $diff): void
    {
        try {
            $applier->apply($diff);
            self::fail('batch 2 needs batch 1 first');
        } catch (\RuntimeException $e) {
            self::assertStringContainsString('hors d\'ordre', $e->getMessage());
        }
    }

    /** The catalogue in natural form: what must be equal whatever the ids. */
    private function snapshot(Connection $db): array
    {
        $codec = new RowCodec($db);
        $out = [];
        foreach ($codec->order() as $t) {
            $rows = array_map(static fn ($r) => $r['hash'], $codec->read($t));
            ksort($rows);
            $out[$t] = $rows;
        }

        return $out;
    }
}
