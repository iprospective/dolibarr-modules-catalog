<?php

namespace App\Cache;

use Psr\Cache\CacheItemPoolInterface;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\DependencyInjection\Attribute\Target;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * Cache of the pages of the main menu (RM3950): the HTML of a page is kept under a key made of the
 * route, the query, the visitor (anonymous, or the account: its name is in the header) and the stamps
 * of the tables the page shows (cache_stamp). A write in one of them changes the key: the page is
 * computed again. The controller does not even run on a hit. Never with a flash message to show.
 */
final class PageCacheSubscriber implements EventSubscriberInterface
{
    /** route => tables shown by the page */
    public const ROUTES = [
        'home' => ['module', 'editor', 'person', 'feature', 'core_proposal', 'coverage', 'module_source', 'module_release', 'module_contribution', 'feature_core_link', 'review', 'user'],
        'module_index' => ['module', 'editor', 'module_source', 'coverage', 'module_dependency', 'module_release', 'review'],
        'module_graph' => ['module', 'module_dependency'],
        'editor_index' => ['editor', 'module', 'review', 'partner'],
        'person_index' => ['person', 'module_contribution', 'core_proposal', 'module'],
        'feature_index' => ['feature', 'coverage', 'feature_core_link', 'feature_link', 'module', 'core_proposal'],
        'feature_classes' => ['feature', 'coverage', 'feature_link', 'module'],
        'feature_domains' => ['feature', 'coverage', 'module'],
        'feature_graph' => ['feature', 'feature_link'],
        'core_proposal_index' => ['core_proposal', 'feature_core_link', 'feature'],
        'community_partners' => ['partner', 'editor', 'module'],
        'community_numbers' => ['module_id_range', 'module', 'editor'],
        'community_forges' => ['module_source', 'module', 'editor'],
        'community_sources' => ['module', 'module_source', 'partner', 'module_id_range', 'core_proposal', 'feature', 'coverage', 'person'],
        'quality_help' => [],
    ];
    private const ATTRIBUTE = '_page_cache_key';

    public function __construct(
        #[Target('cache.pages')] private readonly CacheItemPoolInterface $cache,
        private readonly Stamps $stamps,
        private readonly Security $security,
        #[\Symfony\Component\DependencyInjection\Attribute\Autowire('%kernel.debug%')] private readonly bool $debug = false,
        #[\Symfony\Component\DependencyInjection\Attribute\Autowire('%kernel.project_dir%')] private readonly string $projectDir = '',
    ) {
    }

    /**
     * In development, the templates change under the same cache (in production each release has its own):
     * the date of the one changed last is part of the key (RM4138).
     */
    private function templatesStamp(): string
    {
        if (!$this->debug || !is_dir($this->projectDir.'/templates')) {
            return '';
        }
        $last = 0;
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->projectDir.'/templates', \FilesystemIterator::SKIP_DOTS)) as $f) {
            $last = max($last, $f->getMTime());
        }

        return (string) $last;
    }

    public static function getSubscribedEvents(): array
    {
        // after the router (32) and the firewall (8)
        return [KernelEvents::REQUEST => ['onRequest', 4], KernelEvents::RESPONSE => ['onResponse', -10]];
    }

    public function onRequest(RequestEvent $event): void
    {
        $request = $event->getRequest();
        $tables = self::ROUTES[(string) $request->attributes->get('_route')] ?? null;
        if (!$event->isMainRequest() || null === $tables || !\App\Account\AppSettings::value('page_cache') || !$request->isMethod('GET') || $this->hasFlashes($request)) {
            return;
        }
        $key = $this->key($request, $tables);
        $item = $this->cache->getItem($key);
        if ($item->isHit()) {
            $response = new Response($item->get(), 200, ['Content-Type' => 'text/html; charset=UTF-8', 'X-Page-Cache' => 'hit']);
            $event->setResponse($response);

            return;
        }
        $request->attributes->set(self::ATTRIBUTE, $key);
    }

    public function onResponse(ResponseEvent $event): void
    {
        $key = $event->getRequest()->attributes->get(self::ATTRIBUTE);
        $response = $event->getResponse();
        if (null === $key || 200 !== $response->getStatusCode() || !str_starts_with((string) $response->headers->get('Content-Type', 'text/html'), 'text/html')) {
            return;
        }
        $item = $this->cache->getItem($key);
        $this->cache->save($item->set($response->getContent()));
        $response->headers->set('X-Page-Cache', 'miss');
    }

    private function key(Request $request, array $tables): string
    {
        $query = $request->query->all();
        ksort($query);
        $user = $this->security->getUser();
        $who = null === $user ? 'anon' : hash('xxh128', $user->getUserIdentifier().'|'.implode(',', $user->getRoles()));

        return 'page.'.hash('xxh128', implode("\n", [$request->attributes->get('_route'), http_build_query($query), $request->isXmlHttpRequest() ? 'xhr' : 'full', $who, $this->stamps->key([...$tables, 'setting']), $this->templatesStamp()])); // the settings change what pages show
    }

    private function hasFlashes(Request $request): bool
    {
        if (!$request->hasPreviousSession()) {
            return false;
        }
        $session = $request->getSession();

        return method_exists($session, 'getFlashBag') && [] !== $session->getFlashBag()->peekAll();
    }
}
