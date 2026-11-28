<?php

namespace App\Controller;

use App\Entity\EditorApiToken;
use App\Entity\Module;
use App\Entity\ModuleStat;
use App\Quality\QualityScorer;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Private figures of an editor's modules (downloads, installs, sales per month), sent with the API
 * token an administrator gave him:
 *
 *   POST /api/v1/statistiques   Authorization: Bearer dmc_…
 *   {"visibility": "private"|"range", "stats": [{"module": "<clé, classe modXxx ou n° Dolistore>", "period": "2026-10",
 *     "downloads": 120, "installs": 80, "sales": 12}]}
 *
 * A token only reaches the modules of ITS editor. GET returns what was sent (the last 24 months).
 */
final class StatsApiController extends AbstractController
{
    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly QualityScorer $scorer,
        #[Autowire(service: 'limiter.api_stats')] private readonly RateLimiterFactoryInterface $limiter,
    ) {
    }

    #[Route('/api/v1/statistiques', name: 'api_stats', methods: ['GET', 'POST'])]
    public function stats(Request $request): JsonResponse
    {
        $token = $this->token($request);
        if (null === $token) {
            return new JsonResponse(['error' => 'jeton absent, invalide ou révoqué'], 401, ['WWW-Authenticate' => 'Bearer']);
        }
        if (!$this->limiter->create('t'.$token->getId())->consume()->isAccepted()) {
            return new JsonResponse(['error' => 'trop de requêtes, réessayer plus tard'], 429);
        }
        $token->used();
        $editor = $token->getEditor();
        if ($request->isMethod('GET')) {
            $rows = $this->em->createQuery('SELECT s, m FROM '.ModuleStat::class.' s JOIN s.module m WHERE m.editor = :e AND s.period >= :since ORDER BY m.moduleKey, s.period')
                ->setParameter('e', $editor)->setParameter('since', new \DateTimeImmutable('first day of this month -24 months'))->getResult();
            $this->em->flush();

            return new JsonResponse(['editor' => $editor->getSlug(), 'stats' => array_map(static fn (ModuleStat $s) => [
                'module' => $s->getModule()->getModuleKey(), 'period' => $s->getPeriod()->format('Y-m'),
                'downloads' => $s->getDownloads(), 'installs' => $s->getInstalls(), 'sales' => $s->getSales(), 'visibility' => $s->getVisibility(),
            ], $rows)]);
        }

        $body = json_decode($request->getContent(), true);
        if (!\is_array($body) || !\is_array($body['stats'] ?? null) || \count($body['stats']) > 1000) {
            return new JsonResponse(['error' => 'corps JSON attendu : {"stats": [{"module": …, "period": "AAAA-MM", "downloads": …}]} (1000 lignes au plus)'], 400);
        }
        $visibility = \is_string($body['visibility'] ?? null) ? $body['visibility'] : $token->getVisibility();
        $results = [];
        $touched = [];
        foreach ($body['stats'] as $i => $row) {
            $module = \is_array($row) ? $this->module((string) ($row['module'] ?? '')) : null;
            $period = \is_array($row) && \is_string($row['period'] ?? null) && preg_match('/^(\d{4})-(0[1-9]|1[0-2])$/', $row['period']) ? new \DateTimeImmutable($row['period'].'-01') : null;
            $error = match (true) {
                null === $module => 'module inconnu',
                $module->getEditor() !== $editor => 'ce module n\'est pas un module de '.$editor->getName(),
                null === $period || $period > new \DateTimeImmutable('first day of this month') => 'période AAAA-MM attendue, pas dans le futur',
                default => null,
            };
            $numbers = [];
            foreach (['downloads', 'installs', 'sales'] as $k) {
                $v = $row[$k] ?? null;
                if (null !== $v && (!\is_int($v) || $v < 0)) {
                    $error ??= "$k : entier positif attendu";
                }
                $numbers[$k] = \is_int($v) ? $v : null;
            }
            if (null !== $error) {
                $results[] = ['index' => $i, 'ok' => false, 'error' => $error];
                continue;
            }
            $stat = $this->em->getRepository(ModuleStat::class)->findOneBy(['module' => $module, 'period' => $period]);
            if (null === $stat) {
                $this->em->persist($stat = new ModuleStat($module, $period));
            }
            $stat->record($numbers['downloads'], $numbers['installs'], $numbers['sales'], $visibility);
            $touched[$module->getId()] = $module;
            $results[] = ['index' => $i, 'ok' => true, 'module' => $module->getModuleKey(), 'period' => $period->format('Y-m')];
        }
        $this->em->flush();
        foreach ($touched as $module) {
            $this->scorer->refresh($module);
        }
        $this->em->flush();
        $ok = \count(array_filter($results, static fn ($r) => $r['ok']));

        return new JsonResponse(['accepted' => $ok, 'rejected' => \count($results) - $ok, 'results' => $results], $ok > 0 || [] === $results ? 200 : 422);
    }

    private function token(Request $request): ?EditorApiToken
    {
        if (!preg_match('/^Bearer\s+(dmc_[0-9a-f]{48})$/', (string) $request->headers->get('Authorization'), $m)) {
            return null;
        }
        $token = $this->em->getRepository(EditorApiToken::class)->findOneBy(['tokenHash' => hash('sha256', $m[1])]);

        return null !== $token && $token->isActive() ? $token : null;
    }

    /** A module by its key, its descriptor class (modXxx) or its Dolistore product number. */
    private function module(string $ref): ?Module
    {
        $ref = trim($ref);
        if ('' === $ref) {
            return null;
        }
        $repo = $this->em->getRepository(Module::class);
        if (ctype_digit($ref)) {
            $id = $this->em->getConnection()->fetchOne("SELECT module_id FROM module_source WHERE type = 'dolistore' AND payload->>'id' = ? LIMIT 1", [$ref]);

            return false === $id ? null : $repo->find($id);
        }

        return $repo->findOneBy(['moduleKey' => mb_strtolower($ref)]) ?? $repo->findOneBy(['className' => $ref]) ?? $repo->findOneBy(['moduleKey' => Module::keyFromClassName($ref)]);
    }
}
