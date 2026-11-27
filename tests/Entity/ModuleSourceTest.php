<?php

namespace App\Tests\Entity;

use App\Entity\Module;
use App\Entity\ModuleSource;
use App\Enum\SourceType;
use PHPUnit\Framework\TestCase;

final class ModuleSourceTest extends TestCase
{
    public function testLabelsAndPublicLinks(): void
    {
        $m = new Module('x', 'modX', 'X');

        $store = new ModuleSource($m, SourceType::Dolistore, 'https://www.dolistore.com/product.php?id=12');
        self::assertSame(['Dolistore', 'https://www.dolistore.com/product.php?id=12'], [$store->getLabel(), $store->getPublicUrl()]);

        $gh = new ModuleSource($m, SourceType::Github, 'https://github.example/acme/x#core/modules/modX.class.php');
        $gh->record(['repository' => 'acme/x', 'html_url' => 'https://github.example/acme/x']);
        self::assertSame(['GitHub · acme/x', 'https://github.example/acme/x'], [$gh->getLabel(), $gh->getPublicUrl()]);

        $ghNoPayload = new ModuleSource($m, SourceType::Github, 'https://github.example/acme/y#core/modules/modY.class.php');
        self::assertSame(['GitHub · acme/y', 'https://github.example/acme/y'], [$ghNoPayload->getLabel(), $ghNoPayload->getPublicUrl()]);

        $shop = new ModuleSource($m, SourceType::Marketplace, 'https://shop.example/modules/x/');
        $shop->record(['site' => 'dolibiz']);
        self::assertSame(['Dolibiz', 'https://shop.example/modules/x/'], [$shop->getLabel(), $shop->getPublicUrl()]);

        $local = new ModuleSource($m, SourceType::Local, '/srv/private/path/modX.class.php');
        self::assertSame('Dépôt local', $local->getLabel());
        self::assertNull($local->getPublicUrl(), 'a local path is never a public link');
    }
}
