<?php

namespace App\Controller;

use App\Enum\DependencyType;
use App\ListView\ArrayList;
use App\ListView\Column;
use App\Pagination\Pagination;
use App\Repository\ModuleRepository;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

final class ModuleController extends AbstractController
{
    public function __construct(
        private readonly ModuleRepository $modules,
        private readonly \App\Repository\ReviewRepository $reviews,
        private readonly \App\Quality\QualityScorer $scorer,
        private readonly \Doctrine\DBAL\Connection $db,
    ) {
    }

    #[Route('/modules', name: 'module_index')]
    public function index(Request $request, \App\ListView\ModuleList $list, \App\Repository\FeatureRepository $features): Response
    {
        // a feature typed without picking a suggestion (no JavaScript, or Enter): the class that matches best
        if ('' !== $typed = trim($request->query->getString('feat_q'))) {
            $params = $request->query->all();
            unset($params['feat_q'], $params['page']);
            if (null !== $best = $features->suggestClasses($typed, 1)[0] ?? null) {
                $params['feat'] = [...array_values((array) ($params['feat'] ?? [])), $best['ref']];
            } else {
                $this->addFlash('warning', sprintf('Aucune fonctionnalité ne correspond à « %s ».', mb_substr($typed, 0, 80)));
            }

            return $this->redirectToRoute('module_index', $params);
        }
        $query = $request->query->getString('q');
        $editor = $request->query->getString('editor'); // editor slug (links from the editor pages)
        $scope = $request->query->getString('scope', 'external');
        $state = $list->state($request);
        // features searched (RM3994): each one stands for its class of equivalent formulations
        $classes = $features->classesOf(array_slice(array_values(array_filter((array) ($request->query->all()['feat'] ?? []), 'is_string')), 0, 10));
        $any = 'any' === $request->query->getString('match');
        $hook = $request->query->getString('hook') ?: null;
        $trigger = $request->query->getString('trigger') ?: null;
        $pager = $list->paginate(Pagination::fromRequest($request), $list->query($state, $scope, $query, '' !== $editor ? $editor : null, array_column($classes, 'feature'), $any, $hook, $trigger));

        return $this->render('module/index.html.twig', [
            'pager' => $pager,
            'state' => $state,
            'columns' => $list->columns(),
            'editor' => $editor,
            'q' => $query,
            'scope' => $scope,
            'classes' => $classes,
            'any' => $any,
            'hook' => $hook,
            'trigger' => $trigger,
        ]);
    }

    #[Route('/modules/graph', name: 'module_graph')]
    public function graph(Request $request): Response
    {
        $includeCore = $request->query->getBoolean('core');
        $edges = $this->modules->allDependsEdges();
        $targets = $this->modules->indexByKeys(array_map(static fn ($d) => $d->getTargetKey(), $edges));

        $lines = [];
        foreach ($edges as $edge) {
            $target = $targets[$edge->getTargetKey()] ?? null;
            if (!$includeCore && null !== $target && $target->isCore()) {
                continue;
            }
            $lines[] = [
                'from' => $edge->getModule(),
                'toKey' => $edge->getTargetKey(),
                'to' => $target,
            ];
        }

        $list = ArrayList::build($request, null, $lines, [
            'from' => static fn ($e) => $e['from']->getName(),
            'from_editor' => static fn ($e) => $e['from']->getEditor()?->getName() ?? $e['from']->getEditorName(),
            'to' => static fn ($e) => ($e['to']?->getName() ?? '').' '.$e['toKey'],
            'target' => static fn ($e) => [null === $e['to'] ? 'missing' : ($e['to']->isCore() ? 'core' : 'external')],
        ], 'from', 'asc', 50) + ['columns' => [
            new Column('from', 'Module', true, Column::text('from', 'module…')),
            new Column('arrow', ''),
            new Column('to', 'Dépend de', true, Column::text('to', 'module…')),
            new Column('target', 'Nature', false, Column::select('target', ['external' => 'module externe', 'core' => 'module du cœur', 'missing' => 'non catalogué'])),
            new Column('from_editor', 'Éditeur', true, Column::text('from_editor', 'éditeur…'), '', true),
        ]];

        return $this->render('module/graph.html.twig', ['list' => $list, 'includeCore' => $includeCore]);
    }

    #[Route('/modules/{key}', name: 'module_show', requirements: ['key' => '[a-z0-9_-]+'])]
    public function show(string $key, \App\Quality\LifecycleResolver $lifecycle, \App\Community\ModuleNumbering $numbering, Request $request, \App\Analysis\ModuleImpacts $impacts, \App\Graph\CoreGraph $coreGraph, \App\Repo\ForkFamily $forkFamily): Response
    {
        $module = $this->modules->findOneByKey($key) ?? throw $this->createNotFoundException();
        $known = $this->modules->indexByKeys(array_map(static fn ($d) => $d->getTargetKey(), $module->getDependencies()->toArray()));

        // declared relations, both ways: one row per related module
        $relations = [];
        foreach ($module->getDependencies() as $d) {
            $relations[] = ['relation' => $d->getType()->label(), 'type' => $d->getType()->value, 'key' => $d->getTargetKey(), 'module' => $known[$d->getTargetKey()] ?? null];
        }
        foreach ([[DependencyType::Depends, 'en dépend', 'dependent'], [DependencyType::ConflictWith, 'le déclare en conflit', 'conflicting']] as [$type, $label, $code]) {
            foreach ($this->modules->findIncoming($key, $type) as $d) {
                $relations[] = ['relation' => $label, 'type' => $code, 'key' => $d->getModule()->getModuleKey(), 'module' => $d->getModule()];
            }
        }
        $relationTypes = [];
        foreach (DependencyType::cases() as $t) {
            $relationTypes[$t->value] = $t->label();
        }
        $relationTypes += ['dependent' => 'en dépend', 'conflicting' => 'le déclare en conflit'];
        $sources = array_values(array_filter($module->getSources()->toArray(), fn ($s) => 'local' !== $s->getType()->value || $this->isGranted('ROLE_ADMIN')));
        $lifecycles = array_map(static fn ($d) => $d[0], \App\Quality\Activity::MODULE);

        // forks (RM4121): how far each one is ahead of or behind the repository it comes from
        $divergence = [];
        foreach ($this->db->fetchAllAssociative('SELECT c.source_id, c.ahead, c.behind FROM source_code c JOIN module_source s ON s.id = c.source_id WHERE s.module_id = ? AND c.ahead IS NOT NULL', [$module->getId()]) as $r) {
            $divergence[(int) $r['source_id']] = ['ahead' => (int) $r['ahead'], 'behind' => (int) $r['behind']];
        }
        $lists = [
            'versions' => ArrayList::build($request, 'versions', $module->getReleases()->toArray(), [
                'version' => static fn ($r) => $r->getVersion(),
                'dolibarr' => static fn ($r) => $r->getDolibarrMin(),
                'php' => static fn ($r) => $r->getPhpMin(),
                'released' => static fn ($r) => $r->getReleasedAt()?->format('Y-m-d'),
                'seen' => static fn ($r) => $r->getSeenAt()->format('Y-m-d'),
            ], 'released', 'desc', 10) + ['columns' => [
                new Column('version', 'Version', true, Column::text('version', 'version…')),
                new Column('dolibarr', 'Dolibarr déclaré', true, Column::text('dolibarr', 'ex. 20')),
                new Column('php', 'PHP min.', true),
                new Column('released', 'Sortie', true, null, 'nowrap'),
                new Column('seen', 'Vue le', true, null, 'nowrap'),
            ]],
            'relations' => ArrayList::build($request, 'relations', $relations, [
                'relation' => static fn ($r) => [$r['type']],
                'module' => static fn ($r) => ($r['module']?->getName() ?? '').' '.$r['key'],
                'editor' => static fn ($r) => $r['module']?->getEditor()?->getName() ?? $r['module']?->getEditorName(),
                'catalogued' => static fn ($r) => [null !== $r['module'] ? 'yes' : 'no'],
                'score' => static fn ($r) => $r['module']?->getQualityScore(),
                'lifecycle' => static fn ($r) => [$r['module']?->getLifecycle()],
            ], 'relation') + ['columns' => [
                new Column('relation', 'Relation', true, Column::select('relation', $relationTypes)),
                new Column('module', 'Module', true, Column::text('module', 'module…')),
                new Column('editor', 'Éditeur', true, Column::text('editor', 'éditeur…')),
                new Column('catalogued', 'Catalogué', false, Column::select('catalogued', ['yes' => 'oui', 'no' => 'non catalogué'])),
                new Column('score', 'Score', true, null, 'num', true),
                new Column('lifecycle', 'Cycle de vie', false, Column::select('lifecycle', $lifecycles), '', true),
            ]],
            'similar' => ArrayList::build($request, 'similar', $this->modules->similarTo($module), [
                'module' => static fn ($s) => $s->getSimilar()->getName(),
                'editor' => static fn ($s) => $s->getSimilar()->getEditor()?->getName() ?? $s->getSimilar()->getEditorName(),
                'category' => static fn ($s) => $s->getSimilar()->getCategory(),
                'score' => static fn ($s) => $s->getScore(),
                'terms' => static fn ($s) => $s->getSharedTerms(),
                'quality' => static fn ($s) => $s->getSimilar()->getQualityScore(),
                'lifecycle' => static fn ($s) => [$s->getSimilar()->getLifecycle()],
            ], 'score', 'desc', 10) + ['columns' => [
                new Column('module', 'Module', true, Column::text('module', 'module…')),
                new Column('editor', 'Éditeur', true, Column::text('editor', 'éditeur…')),
                new Column('category', 'Catégorie', true, Column::text('category', 'catégorie…')),
                new Column('score', 'Similarité', true, null, 'num'),
                new Column('terms', 'Points communs (fonctionnalités, sinon mots)'),
                new Column('quality', 'Qualité', true, null, 'num', true),
                new Column('lifecycle', 'Cycle de vie', false, Column::select('lifecycle', $lifecycles), '', true),
            ]],
            'features' => ArrayList::build($request, 'features', $module->getCoverages()->toArray(), [
                'feature' => static fn ($c) => $c->getFeature()->getLabelFr().' '.$c->getFeature()->getRef(),
                'degree' => static fn ($c) => [$c->getDegree()->value],
                'origin' => static fn ($c) => [$c->getOrigin()->value],
                'since' => static fn ($c) => $c->getSince(),
                'domain' => static fn ($c) => $c->getFeature()->getDomain(),
                'confidence' => static fn ($c) => $c->getConfidence(),
            ], 'feature') + ['columns' => [
                new Column('feature', 'Fonctionnalité', true, Column::text('feature', 'fonctionnalité…')),
                new Column('degree', 'Degré', false, Column::select('degree', array_combine(array_map(static fn ($d) => $d->value, \App\Enum\CoverageDegree::cases()), array_map(static fn ($d) => $d->label(), \App\Enum\CoverageDegree::cases())))),
                new Column('origin', 'Source', false, Column::select('origin', ['auto' => 'déclarée', 'llm' => 'documentation', 'human' => 'humain'])),
                new Column('since', 'Depuis', true),
                new Column('domain', 'Domaine', true, Column::text('domain', 'domaine…'), '', true),
                new Column('confidence', 'Confiance', true, null, 'num', true),
            ]],
            'sources' => ArrayList::build($request, 'sources', $sources, [
                'source' => static fn ($s) => $s->getLabel(),
                'type' => static fn ($s) => [$s->getType()->value],
                'version' => static fn ($s) => $s->getPayload()['version'] ?? null,
                'dolibarr' => static fn ($s) => \App\Quality\Compatibility::ofSource($s->getPayload())['major'] ?? null,
                'editor' => static fn ($s) => isset($s->getPayload()['editorName']) ? strip_tags((string) $s->getPayload()['editorName']) : null,
                'stars' => static fn ($s) => (int) ($s->getPayload()['stars'] ?? 0),
                'activity' => static fn ($s) => \App\Quality\Compatibility::sourceUpdatedAt($s->getPayload())?->format('Y-m-d'),
                'fetched' => static fn ($s) => $s->getFetchedAt()->format('Y-m-d'),
                'fork' => static fn ($s) => [$s->isFork() ? 'yes' : 'no'],
                'divergence' => static fn ($s) => $divergence[$s->getId()]['ahead'] ?? null,
            ], 'source') + ['columns' => [
                new Column('source', 'Source', true, Column::select('type', ['dolistore' => 'Dolistore', 'github' => 'GitHub', 'forge' => 'Autres forges', 'marketplace' => 'Autres places', 'local' => 'Dépôts locaux'])),
                new Column('version', 'Version', true, Column::text('version', 'version…')),
                new Column('dolibarr', 'Dolibarr', true),
                new Column('editor', 'Éditeur déclaré', true, Column::text('editor', 'éditeur…')),
                new Column('stars', '★', true, null, 'num'),
                new Column('activity', 'Dernière mise à jour', true, Column::select('fork', ['no' => 'dépôts propres', 'yes' => 'forks']), 'nowrap'),
                new Column('divergence', 'Fork : avance / retard', true, null, 'nowrap'),
                new Column('link', 'Lien'),
                new Column('fetched', 'Collecté le', true, null, 'nowrap'),
            ]],
        ];

        // what its code implements (RM3985) and the good practices checked in it (RM3986)
        $hooks = array_map(static fn (array $r) => ['contexts' => json_decode((string) $r['contexts'], true) ?: []] + $r, $this->db->fetchAllAssociative(
            "SELECT h.method, h.label, (SELECT json_agg(json_build_object('name', hc.name, 'label', hc.label, 'origin', x.origin) ORDER BY hc.name) FROM module_hook_context x JOIN dolibarr_hook_context hc ON hc.id = x.context_id WHERE x.module_hook_id = mh.id) AS contexts, mh.evidence FROM module_hook mh JOIN dolibarr_hook h ON h.id = mh.hook_id WHERE mh.module_id = ? ORDER BY h.method", [$module->getId()]));
        $triggers = $this->db->fetchAllAssociative('SELECT t.code, t.object, t.action, mt.evidence FROM module_trigger mt JOIN dolibarr_trigger t ON t.id = mt.trigger_id WHERE mt.module_id = ? ORDER BY t.code', [$module->getId()]);

        return $this->render('module/show.html.twig', [
            'module' => $module,
            'hooks' => $hooks,
            'triggers' => $triggers,
            'impact' => $impacts->of($module, $hooks, $triggers),
            'impact_kinds' => \App\Entity\ModuleImpact::KINDS,
            'code_rules' => \App\Analysis\CodeRules::RULES,
            'divergence' => $divergence,
            // its family of repositories (D092): original, active ones, the reference followed
            'family' => $module->isCore() ? null : $forkFamily->of($module),
            'core_around' => $module->isCore() ? $coreGraph->around($module->getModuleKey()) : null,
            'core_compat' => $this->modules->getEntityManager()->getRepository(\App\Entity\ModuleCoreCompat::class)->findOneBy(['module' => $module]),
            'code_audit' => $audit = $this->modules->getEntityManager()->getRepository(\App\Entity\ModuleCodeAudit::class)->findOneBy(['module' => $module]),
            'audit_rules' => \App\Quality\Audit\CodeAudit::RULES,
            // the code read, for links to its lines (RM4123)
            'audit_code_id' => null === $audit ? null : ($this->db->fetchOne('SELECT c.id FROM source_code c JOIN module_source s ON s.id = c.source_id WHERE s.module_id = ? AND c.repository = ? AND c.path = ? LIMIT 1', [$module->getId(), $audit->getSource(), $audit->getPath()]) ?: null),
            'lists' => $lists,
            'quality' => $this->scorer->score($module),
            'numbering' => $numbering->describe($module),
            'replaces' => $this->modules->findBy(['replacedBy' => $module], ['name' => 'ASC']),
            'lifecycle_hints' => $this->isGranted('ROLE_ADMIN') ? $lifecycle->hints($module) : [],
            'usage_range' => $this->publicUsageRange($module),
            'reviews' => $this->reviews->forTarget($module),
            'review_summary' => $this->reviews->summary($module),
            'my_review' => $this->getUser() instanceof \App\Entity\User ? $this->reviews->findOneFor($this->getUser(), $module) : null,
            'can_review' => ReviewController::canReview($this->getUser() instanceof \App\Entity\User ? $this->getUser() : null),
        ]);
    }

    /** The usage figures of the editor are shown only as a range, and only when he chose it. */
    private function publicUsageRange(\App\Entity\Module $module): ?string
    {
        $public = $this->db->fetchOne("SELECT 1 FROM module_stat WHERE module_id = ? AND visibility = 'range' LIMIT 1", [$module->getId()]);

        return $public ? \App\Quality\QualityScorer::range($this->scorer->usage12($module)) : null;
    }
}
