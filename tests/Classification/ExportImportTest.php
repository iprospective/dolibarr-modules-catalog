<?php

namespace App\Tests\Classification;

use App\Enum\CoverageOrigin;
use App\Repository\ModuleRepository;
use App\Tests\DatabaseTestCase;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Filesystem\Filesystem;

final class ExportImportTest extends DatabaseTestCase
{
    public function testExportThenImportExternalResults(): void
    {
        self::bootKernel();
        $this->resetSchema();
        $app = new Application(self::$kernel);
        (new CommandTester($app->find('app:features:import')))->execute([]);
        (new CommandTester($app->find('app:collect:descriptors')))->execute(['paths' => [__DIR__.'/../fixtures/workspace/custom']]);
        $modules = static::getContainer()->get(ModuleRepository::class);
        $modules->findOneByKey('acmestock')->setDescription('Lot tracking with expiry dates, alerts before expiry and FEFO picking.');
        static::getContainer()->get('doctrine')->getManager()->flush();

        $dir = sys_get_temp_dir().'/classify-'.bin2hex(random_bytes(4));
        try {
            $export = new CommandTester($app->find('app:classify:export'));
            $export->execute(['dir' => $dir, '--batch-size' => 1]);
            $export->assertCommandIsSuccessful();
            $referential = json_decode((string) file_get_contents($dir.'/referential.json'), true);
            self::assertArrayHasKey('stock.expiry_dates', $referential);
            $batch = json_decode((string) file_get_contents($dir.'/batch-001.json'), true);
            self::assertSame('acmestock', $batch[0]['key'], 'acmebase (translation key only) is not exported');
            self::assertFileDoesNotExist($dir.'/batch-002.json');

            file_put_contents($dir.'/result-001.json', json_encode([
                ['key' => 'acmestock', 'features' => [
                    ['ref' => 'stock.expiry_dates', 'degree' => 'complete', 'confidence' => 0.9],
                    ['ref' => 'stock.invented', 'degree' => 'complete', 'confidence' => 0.9],
                    ['ref' => 'stock.picking', 'degree' => 'maybe', 'confidence' => 0.9],
                    ['ref' => 'stock.lot_serial', 'degree' => 'partial', 'confidence' => 0.2],
                ]],
                ['key' => 'unknown-module', 'features' => []],
            ]));
            file_put_contents($dir.'/broken.json', '{not json');

            $import = new CommandTester($app->find('app:classify:import'));
            $import->execute(['files' => [$dir.'/result-001.json', $dir.'/broken.json'], '--source' => 'subagent test']);
            $import->assertCommandIsSuccessful();
            $display = $import->getDisplay();
            self::assertMatchesRegularExpression('/Couvertures \(llm\) posées\s+1/', $display);
            self::assertMatchesRegularExpression('/Modules inconnus\s+1/', $display);
            self::assertMatchesRegularExpression('/Entrées rejetées.*\s+2/', $display);
            self::assertMatchesRegularExpression('/Fichiers rejetés\s+1/', $display);

            static::getContainer()->get('doctrine')->getManager()->clear();
            $coverage = $modules->findOneByKey('acmestock')->getCoverages()->filter(fn ($c) => 'stock.expiry_dates' === $c->getFeature()->getRef())->first();
            self::assertSame(CoverageOrigin::Llm, $coverage->getOrigin());
            self::assertSame('llm:subagent-test', $coverage->getEvidence());

            // exported again: already classified, so skipped unless --reclassify
            $export->execute(['dir' => $dir.'/2']);
            self::assertStringContainsString('0 module(s)', $export->getDisplay());
        } finally {
            (new Filesystem())->remove($dir);
        }
    }
}
