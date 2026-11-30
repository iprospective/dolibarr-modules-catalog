<?php

namespace App\Tests\Catalog;

use App\Catalog\ModuleCatalogUpdater;
use App\Entity\Coverage;
use App\Entity\Feature;
use App\Entity\Module;
use App\Enum\CoverageDegree;
use App\Enum\CoverageOrigin;
use App\Tests\DatabaseTestCase;

/** RM4005: two listings of one module merged, each with the same feature read by the agent: one feature left. */
final class LocalFeatureMergerTest extends DatabaseTestCase
{
    public function testListingsMergedGiveOneFormulation(): void
    {
        static::bootKernel();
        $this->resetSchema();
        $em = static::getContainer()->get('doctrine')->getManager();
        $class = (new Feature('g.sign', 'Signature électronique'))->setOrigin(Feature::ORIGIN_GROUPED);
        $em->persist($class);
        $listings = [];
        foreach (['dolistore-1', 'dolistore-2'] as $i => $key) {
            $m = new Module($key, '', 'SignIt');
            $em->persist($m);
            $f = (new Feature('x.'.$key.'.sign', 'Signature électronique intégrée'))->setOrigin(Feature::ORIGIN_EXTRACTED)->setSourceModule($m);
            0 === $i ? $f->setCanonical($class)->setCanonicalConfirmed(true) : null;
            $em->persist($f);
            $em->persist(new Coverage($m, $f, CoverageDegree::Complete, CoverageOrigin::Llm));
            $listings[] = $m;
        }
        $other = (new Feature('x.dolistore-2.pdf', 'Export PDF'))->setOrigin(Feature::ORIGIN_EXTRACTED)->setSourceModule($listings[1]);
        $em->persist($other);
        $em->flush();

        $updater = static::getContainer()->get(ModuleCatalogUpdater::class);
        $updater->mergeInto($listings[1], $listings[0]);
        $updater->flush();

        $db = $em->getConnection();
        self::assertSame(['Export PDF', 'Signature électronique intégrée'], $db->fetchFirstColumn("SELECT label_fr FROM feature WHERE origin = 'extracted' ORDER BY 1"));
        // the one placed in the class by a human is kept; the module keeps one link to it
        self::assertSame('x.dolistore-1.sign', $db->fetchOne("SELECT f.ref FROM coverage c JOIN feature f ON f.id = c.feature_id JOIN module m ON m.id = c.module_id WHERE m.module_key = 'dolistore-1'"));
        self::assertSame(1, (int) $db->fetchOne('SELECT COUNT(*) FROM coverage'));
    }
}
