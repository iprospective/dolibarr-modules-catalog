<?php

namespace App\EventSubscriber;

use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * What the search engines may index: only the general pages and the home page (INDEXABLE, without
 * query string), the rest of the catalogue stays "noindex" while it is refined; no link is followed
 * anywhere ("nofollow"). Said by the X-Robots-Tag header and by the meta tag of the pages (request
 * attribute _robots, read by base.html.twig); /robots.txt and /sitemap.xml list the same pages.
 */
final class NoIndexSubscriber implements EventSubscriberInterface
{
    /** route => parameters (null: any) of the pages that may be indexed */
    public const INDEXABLE = [
        'home' => null,
        'info_purpose' => null,
        'info_about' => null,
        'info_dolimods' => null,
        'info_legal' => null,
        'info_privacy' => null,
        'info_contact' => null,
        'help_index' => null,
        'help_doc' => ['readme', 'changelog', 'roadmap'],
    ];

    public static function getSubscribedEvents(): array
    {
        return [KernelEvents::REQUEST => ['onRequest', 30], KernelEvents::RESPONSE => 'onResponse'];
    }

    public static function indexable(?string $route, array $params = [], string $query = ''): bool
    {
        if (null === $route || !\array_key_exists($route, self::INDEXABLE) || '' !== $query) {
            return false;
        }
        $only = self::INDEXABLE[$route];

        return null === $only || \in_array($params['doc'] ?? null, $only, true);
    }

    public function onRequest(RequestEvent $event): void
    {
        $r = $event->getRequest();
        if ($event->isMainRequest()) {
            $r->attributes->set('_robots', self::indexable($r->attributes->get('_route'), $r->attributes->get('_route_params', []), (string) $r->getQueryString()) ? 'index, nofollow' : 'noindex, nofollow');
        }
    }

    public function onResponse(ResponseEvent $event): void
    {
        $robots = $event->getRequest()->attributes->get('_robots', 'noindex, nofollow');
        $ok = $event->getResponse()->isSuccessful();
        $event->getResponse()->headers->set('X-Robots-Tag', $ok ? $robots : 'noindex, nofollow');
    }
}
