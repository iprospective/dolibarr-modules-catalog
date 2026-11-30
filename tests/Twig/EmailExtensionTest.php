<?php

namespace App\Tests\Twig;

use App\Github\GitHistoryReader;
use App\Twig\EmailExtension;
use PHPUnit\Framework\TestCase;

final class EmailExtensionTest extends TestCase
{
    public function testMask(): void
    {
        self::assertSame('jd*****@ex*****.org', EmailExtension::mask('jdupont@example.org'));
        self::assertSame('a***@x***.io', EmailExtension::mask('ab@x.io'));
        self::assertStringNotContainsString('dupont', EmailExtension::mask('jean.dupont@example.org'));
    }

    public function testAuthorNameThatIsAnAddress(): void
    {
        self::assertSame('jdupont', GitHistoryReader::cleanName('jdupont@example.org'));
        self::assertSame('Jean Dupont', GitHistoryReader::cleanName('Jean Dupont <jdupont@example.org>'));
        self::assertSame('Jean Dupont', GitHistoryReader::cleanName('Jean Dupont'));
    }
}
