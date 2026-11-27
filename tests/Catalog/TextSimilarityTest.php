<?php

namespace App\Tests\Catalog;

use App\Catalog\TextSimilarity;
use PHPUnit\Framework\TestCase;

final class TextSimilarityTest extends TestCase
{
    public function testFindsCloseDocumentsAndExplainsWhy(): void
    {
        $docs = [
            'lots' => 'Lot tracking: manage batches, serial numbers and expiry dates in stock',
            'dluo' => 'Expiry dates (DLUO) of batches in stock, alerts before expiry',
            'kanban' => 'Kanban board for projects and tasks',
            'tasks' => 'Project tasks kanban view with drag and drop',
            'alone' => 'Signature électronique des devis',
        ];
        $result = (new TextSimilarity())->topSimilar($docs, 3, 0.1);

        self::assertSame('dluo', $result['lots'][0]['id']);
        self::assertSame('tasks', $result['kanban'][0]['id']);
        self::assertContains('expiry', $result['lots'][0]['terms']);
        self::assertArrayNotHasKey('alone', $result, 'no shared term, no similarity');
        foreach ($result as $list) {
            foreach ($list as $item) {
                self::assertGreaterThan(0, $item['score']);
                self::assertLessThanOrEqual(1.0001, $item['score']);
            }
        }
    }

    public function testTokenizeDropsStopwordsAndFoldsPlurals(): void
    {
        self::assertSame(['invoice', 'facture', 'stock'], (new TextSimilarity())->tokenize('The invoices, les factures du module Dolibarr : stock 2024'));
    }
}
