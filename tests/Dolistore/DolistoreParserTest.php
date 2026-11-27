<?php

namespace App\Tests\Dolistore;

use App\Dolistore\DolistoreParser;
use PHPUnit\Framework\TestCase;

final class DolistoreParserTest extends TestCase
{
    private const DIR = __DIR__.'/../fixtures/dolistore';

    private function html(string $name): string
    {
        return (string) file_get_contents(self::DIR.'/'.$name);
    }

    public function testCategoriesSkipTheNewProductsLink(): void
    {
        self::assertSame(
            [67 => 'Modules/Plugins', 75 => 'Products, Services or Stock', 68 => 'CRM'],
            (new DolistoreParser())->parseCategories($this->html('home.html')),
        );
    }

    public function testListingIgnoresSideBlocksAndSurvivesMalformedHtml(): void
    {
        $listing = (new DolistoreParser())->parseListing($this->html('listing-75-p1.html'));

        self::assertSame([101, 102, 103], $listing['ids'], 'promoted product 999 of the side block is ignored');
        self::assertSame(3, $listing['total']);
    }

    public function testProductPage(): void
    {
        $product = (new DolistoreParser())->parseProduct($this->html('product-101.html'), 101);

        self::assertSame(101, $product['id']);
        self::assertSame('Acme Lots', $product['name']);
        self::assertSame('acme-lots-001', $product['sku']);
        self::assertSame('Track lots & expiry dates.', $product['summary']);
        self::assertSame(1250.0, $product['priceEur']);
        self::assertSame('Acme Example', $product['author']);
        self::assertSame('2.1.0', $product['version']);
        self::assertSame('2025-06-24', $product['releasedAt'], 'English page: mm/dd/yyyy');
        self::assertSame(['18.0', '22.0'], [$product['dolibarrMin'], $product['dolibarrMax']]);
        self::assertSame(['7.4', '8.4'], [$product['phpMin'], $product['phpMax']]);
        self::assertSame('1 year', $product['updatesAccess']);
        self::assertSame('Full description of Acme Lots.', $product['description']);
        self::assertStringNotContainsString('support@', json_encode($product), 'support contact is personal data: never extracted');
    }

    public function testFreeProductPage(): void
    {
        // free products carry the price in a span with the CLASS our_price_display (no id)
        $product = (new DolistoreParser())->parseProduct($this->html('product-105.html'), 105);

        self::assertSame('Acme Free Tool', $product['name']);
        self::assertSame(0.0, $product['priceEur']);
    }

    public function testNotAProductPage(): void
    {
        self::assertNull((new DolistoreParser())->parseProduct($this->html('home.html'), 1));
    }

    public function testPriceAndRangeFormats(): void
    {
        $p = new DolistoreParser();
        self::assertSame(0.0, $p->price('Free'));
        self::assertSame(20.0, $p->price('20,00 €'));
        self::assertSame(1250.0, $p->price('1 250,00 €'));
        self::assertSame(49.9, $p->price('49.90 €'));
        self::assertNull($p->price('—'));
        self::assertSame(['20.0', '20.0'], $p->range('V20'));
        self::assertSame([null, null], $p->range(''));
    }
}
