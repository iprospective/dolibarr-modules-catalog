<?php

namespace App\Tests\Security;

use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\HttpFoundation\Request;

/**
 * Behind the reverse proxy (RM4095), the address of the visitor is the one the proxy gives — the rate
 * limit of the anonymous visitors counts per visitor, not for all of them at once — and only from a
 * proxy declared in SYMFONY_TRUSTED_PROXIES: anyone else cannot choose his address with a header.
 */
final class TrustedProxyTest extends KernelTestCase
{
    public function testTheAddressGivenByTheDeclaredProxyOnly(): void
    {
        $_SERVER['SYMFONY_TRUSTED_PROXIES'] = $_ENV['SYMFONY_TRUSTED_PROXIES'] = '192.168.0.17,10.0.3.17';
        try {
            self::bootKernel();
            $fromProxy = Request::create('/', server: ['REMOTE_ADDR' => '10.0.3.17', 'HTTP_X_FORWARDED_FOR' => '203.0.113.5', 'HTTP_X_FORWARDED_PROTO' => 'https']);
            self::assertSame('203.0.113.5', $fromProxy->getClientIp());
            self::assertTrue($fromProxy->isSecure());
            $forged = Request::create('/', server: ['REMOTE_ADDR' => '198.51.100.9', 'HTTP_X_FORWARDED_FOR' => '203.0.113.5']);
            self::assertSame('198.51.100.9', $forged->getClientIp());
        } finally {
            unset($_SERVER['SYMFONY_TRUSTED_PROXIES'], $_ENV['SYMFONY_TRUSTED_PROXIES']);
            Request::setTrustedProxies([], -1);
            self::ensureKernelShutdown();
        }
    }
}
