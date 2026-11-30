<?php

namespace App\EventSubscriber;

use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use App\Account\AppSettings;
use Symfony\Component\HttpFoundation\IpUtils;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;
use Twig\Environment;

/**
 * No brute-force crawl (RM3993): a visitor who is not signed in sees at most N pages of the same kind
 * (same route: N module pages, N editor pages…) per minute and per IP address (limiter
 * "anonymous_pages", config/packages/rate_limiter.yaml); beyond, a 403 that says when to come back.
 * Signed-in members are never limited, nor the addresses of the whitelist (Administration ›
 * Configuration › Comptes). Images, the words of the Dolibear and the sign-in pages are not counted.
 */
final class AnonymousRateLimitSubscriber implements EventSubscriberInterface
{
    private const FREE = ['media', 'home_bear_words', 'feature_suggest', 'app_login', 'app_logout', 'register', 'register_sent', 'register_confirm', 'password_forgotten', 'password_new'];

    public function __construct(
        #[Autowire(service: 'limiter.anonymous_pages')] private readonly RateLimiterFactoryInterface $limiter,
        private readonly Security $security,
        private readonly Environment $twig,
    ) {
    }

    public static function getSubscribedEvents(): array
    {
        // after the firewall (priority 8): the signed-in user is known
        return [KernelEvents::REQUEST => ['onRequest', 7]];
    }

    public function onRequest(RequestEvent $event): void
    {
        if (!$event->isMainRequest()) {
            return;
        }
        $request = $event->getRequest();
        $route = (string) $request->attributes->get('_route');
        if ('' === $route || str_starts_with($route, '_') || \in_array($route, self::FREE, true) || null !== $this->security->getUser()) {
            return;
        }
        $ip = $request->getClientIp() ?? 'unknown';
        if (!AppSettings::value('rate_limit') || self::whitelisted($ip, (string) AppSettings::value('rate_limit_whitelist'))) {
            return;
        }
        $limit = $this->limiter->create($ip.'|'.$route)->consume();
        if ($limit->isAccepted()) {
            return;
        }
        $wait = max(1, $limit->getRetryAfter()->getTimestamp() - time());
        $response = new Response($this->twig->render('security/rate_limited.html.twig', ['wait' => $wait, 'limit' => $limit->getLimit()]), Response::HTTP_FORBIDDEN);
        $response->headers->set('Retry-After', (string) $wait);
        $response->setPrivate();
        $event->setResponse($response);
    }

    /** Is $ip in the list (addresses or CIDR ranges, separated by commas, spaces or new lines)? */
    public static function whitelisted(string $ip, string $list): bool
    {
        $entries = preg_split('/[\s,;]+/', trim($list), -1, PREG_SPLIT_NO_EMPTY);

        return $entries && IpUtils::checkIp($ip, $entries);
    }
}
