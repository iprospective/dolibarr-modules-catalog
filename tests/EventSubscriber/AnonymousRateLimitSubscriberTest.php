<?php

namespace App\Tests\EventSubscriber;

use App\EventSubscriber\AnonymousRateLimitSubscriber;
use PHPUnit\Framework\TestCase;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Component\RateLimiter\RateLimiterFactory;
use Symfony\Component\RateLimiter\Storage\InMemoryStorage;
use Symfony\Component\Security\Core\User\InMemoryUser;
use Twig\Environment;
use Twig\Loader\ArrayLoader;

/** RM3993: a visitor who is not signed in sees at most N pages of a kind per minute and per IP. */
final class AnonymousRateLimitSubscriberTest extends TestCase
{
    private function subscriber(?object $user): AnonymousRateLimitSubscriber
    {
        $factory = new RateLimiterFactory(['id' => 'anonymous_pages', 'policy' => 'sliding_window', 'limit' => 3, 'interval' => '1 minute'], new InMemoryStorage());
        $security = $this->createStub(Security::class);
        $security->method('getUser')->willReturn($user);

        return new AnonymousRateLimitSubscriber($factory, $security, new Environment(new ArrayLoader(['security/rate_limited.html.twig' => 'limite {{ limit }}, attendre {{ wait }}'])));
    }

    private function hit(AnonymousRateLimitSubscriber $s, string $route, string $ip = '203.0.113.7'): ?int
    {
        $request = Request::create('/x', 'GET', [], [], [], ['REMOTE_ADDR' => $ip]);
        $request->attributes->set('_route', $route);
        $event = new RequestEvent($this->createStub(HttpKernelInterface::class), $request, HttpKernelInterface::MAIN_REQUEST);
        $s->onRequest($event);

        return $event->getResponse()?->getStatusCode();
    }

    public function testAnonymousVisitorIsLimitedPerKindOfPage(): void
    {
        $s = $this->subscriber(null);
        for ($i = 0; $i < 3; ++$i) {
            self::assertNull($this->hit($s, 'module_show'));
        }
        self::assertSame(403, $this->hit($s, 'module_show'));
        self::assertNull($this->hit($s, 'editor_show'), 'another kind of page has its own count');
        self::assertNull($this->hit($s, 'module_show', '198.51.100.2'), 'another address has its own count');
        for ($i = 0; $i < 10; ++$i) {
            self::assertNull($this->hit($s, 'media'), 'images are not counted');
        }
    }

    public function testSignedInMemberIsNeverLimited(): void
    {
        $s = $this->subscriber(new InMemoryUser('membre@acme.example', null));
        for ($i = 0; $i < 10; ++$i) {
            self::assertNull($this->hit($s, 'module_show'));
        }
    }

    public function testWhitelist(): void
    {
        self::assertTrue(AnonymousRateLimitSubscriber::whitelisted('203.0.113.7', '198.51.100.1, 203.0.113.7'));
        self::assertTrue(AnonymousRateLimitSubscriber::whitelisted('198.51.100.42', "203.0.113.7\n198.51.100.0/24"));
        self::assertTrue(AnonymousRateLimitSubscriber::whitelisted('2001:db8::5', '2001:db8::/32'));
        self::assertFalse(AnonymousRateLimitSubscriber::whitelisted('203.0.113.8', '203.0.113.7'));
        self::assertFalse(AnonymousRateLimitSubscriber::whitelisted('203.0.113.8', ''));
    }
}
