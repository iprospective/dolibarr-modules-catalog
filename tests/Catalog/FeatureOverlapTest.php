<?php

namespace App\Tests\Catalog;

use App\Catalog\FeatureOverlap;
use PHPUnit\Framework\TestCase;

final class FeatureOverlapTest extends TestCase
{
    public function testModulesDoingTheSameThingsAreClose(): void
    {
        $modules = [
            'bank-a' => ['sync' => 1.0, 'import' => 1.0],
            'bank-b' => ['sync' => 1.0, 'reconcile' => 1.0],
            'shipping' => ['labels' => 1.0, 'carrier' => 1.0],
            'other' => ['labels' => 1.0],
        ];
        $scores = (new FeatureOverlap())->scores($modules, [], ['sync' => 'Synchronisation bancaire']);

        self::assertArrayHasKey('bank-b', $scores['bank-a']);
        self::assertArrayNotHasKey('shipping', $scores['bank-a']);
        self::assertSame(['Synchronisation bancaire'], $scores['bank-a']['bank-b']['shared']);
        self::assertEqualsWithDelta($scores['bank-a']['bank-b']['score'], $scores['bank-b']['bank-a']['score'], 0.001);
    }

    public function testCloseFeaturesCountForTheirCloseness(): void
    {
        $modules = ['a' => ['f1' => 1.0], 'b' => ['f2' => 1.0], 'c' => ['f3' => 1.0], 'd' => ['f4' => 1.0]];
        $neighbours = ['f1' => ['f2' => 0.6], 'f2' => ['f1' => 0.6]];
        $scores = (new FeatureOverlap())->scores($modules, $neighbours, ['f1' => 'Frais de port', 'f2' => 'Calcul des frais de port']);

        self::assertEqualsWithDelta(0.6, $scores['a']['b']['score'], 0.001);
        self::assertSame(['Frais de port ≈ Calcul des frais de port'], $scores['a']['b']['shared']);
        self::assertArrayNotHasKey('c', $scores['a']);
    }

    public function testAFeatureEveryModuleCoversSaysNothing(): void
    {
        $modules = ['a' => ['pdf' => 1.0, 'x' => 1.0], 'b' => ['pdf' => 1.0, 'y' => 1.0]];
        // with two modules sharing everything common, the weight of "pdf" stays small but not null
        $scores = (new FeatureOverlap())->scores($modules + ['c' => ['pdf' => 1.0]]);
        self::assertLessThan(0.3, $scores['a']['b']['score'] ?? 0);
    }
}
