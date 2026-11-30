<?php

namespace App\Tests\Quality;

use App\Entity\Module;
use App\Entity\ModuleRelease;
use App\Quality\Activity;
use App\Quality\LifecycleResolver;
use App\Tests\DatabaseTestCase;

/** RM4006: a module without activity for years is abandoned only when its compatibility is far behind too. */
final class LifecycleAbandonTest extends DatabaseTestCase
{
    public function testAbandonNeedsAnOldCompatibility(): void
    {
        static::bootKernel();
        $this->resetSchema();
        $em = static::getContainer()->get('doctrine')->getManager();
        $core = (new Module('facture', 'modFacture', 'Factures'))->setCore(true);
        $core->addRelease(new ModuleRelease($core, '24.0.0'));
        $em->persist($core);
        $em->flush();
        $resolver = static::getContainer()->get(LifecycleResolver::class);
        $now = new \DateTimeImmutable('2026-11-30');
        $life = ['last' => new \DateTimeImmutable('2023-09-20'), 'archived' => false, 'repos' => 0];
        $cur = static::getContainer()->get(\App\Quality\QualityScorer::class)->currentMajor();
        // within the last 3 versions: stable; past them: asleep; past the last 6: abandoned; unknown: by the time
        foreach ([(string) ($cur - 2) => Activity::STABLE, (string) ($cur - 3) => Activity::DORMANT, (string) ($cur - 5) => Activity::DORMANT, (string) ($cur - 6) => Activity::ABANDONED, '' => Activity::ABANDONED] as $max => $expected) {
            $m = new Module('m'.$max, 'modM', 'M');
            if ('' !== (string) $max) {
                $m->addRelease((new ModuleRelease($m, '1.0'))->setDolibarrMin('14')->setDolibarrMax((string) $max));
            }
            [$status, $reason] = $resolver->compute($m, $life, $now);
            self::assertSame($expected, $status, "declared up to $max: $reason");
        }
    }
}
