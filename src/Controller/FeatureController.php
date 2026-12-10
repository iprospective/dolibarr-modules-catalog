<?php

namespace App\Controller;

use App\ListView\ArrayList;
use App\ListView\Column;
use App\Pagination\Pagination;
use App\Pagination\TableState;
use App\Repository\FeatureRepository;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

final class FeatureController extends AbstractController
{
    public function __construct(private readonly FeatureRepository $features, private readonly \App\Catalog\DomainTaxonomy $taxonomy)
    {
    }

    #[Route('/features', name: 'feature_index')]
    public function index(Request $request): Response
    {
        $state = TableState::fromRequest($request, [
            'label' => 'f.labelFr',
            'domain' => 'f.domain',
            'importance' => 'f.importance',
            'origin' => 'f.origin',
            'modules' => 'nmods',
            'core' => 'ncore',
        ], 'label');

        $columns = [
            new Column('label', 'Fonctionnalité', true, Column::text('label', 'libellé…')),
            new Column('domain', 'Domaine', true, Column::select('domain', $this->domainChoices())),
            new Column('importance', 'Importance', true, Column::select('importance', ['3' => '≥ 3', '4' => '≥ 4', '5' => '5'])),
            new Column('origin', 'Origine', true, Column::select('origin', ['referential' => 'référentiel', 'extracted' => 'extraite d\'un module', 'manifest' => 'déclarée (features.yml)', 'grouped' => 'classe regroupée', 'requested' => 'demandée au cœur'])),
            new Column('source', 'Module source', false, Column::text('module', 'module…')),
            new Column('class', 'Classe', false, Column::select('class', ['class' => 'représente une classe', 'member' => 'regroupée dans une classe', 'not_member' => 'pas regroupée', 'alone' => 'seule'])),
            new Column('modules', 'Implémentée par', true, Column::select('implemented', ['yes' => 'implémentée', 'no' => 'non implémentée']), 'num'),
            new Column('core', 'PR / tickets', true, Column::select('core', ['yes' => 'liée au cœur', 'no' => 'non liée']), 'num'),
            new Column('ref', 'Référence', false, null, '', true),
            new Column('description', 'Description', false, null, '', true),
        ];

        return $this->render('feature/index.html.twig', [
            'pager' => Pagination::fromRequest($request)->query($this->features->listQuery($state)),
            'state' => $state,
            'columns' => $columns,
        ]);
    }

    #[Route('/features/classes', name: 'feature_classes', priority: 10)]
    public function classes(Request $request): Response
    {
        $state = TableState::fromRequest($request, [
            'label' => 'f.labelFr',
            'origin' => 'f.origin',
            'domain' => 'f.domain',
            'members' => 'members',
            'modules' => 'modules',
        ], 'members', 'desc');
        $pager = Pagination::fromRequest($request)->callback(
            $this->features->countClasses($state),
            fn (int $offset, int $limit) => $this->features->classes($offset, $limit, $state),
        );

        $columns = [
            new Column('label', 'Classe', true, Column::text('label', 'libellé…')),
            new Column('origin', 'Origine', true, Column::select('origin', ['referential' => 'référentiel', 'grouped' => 'regroupée'])),
            new Column('domain', 'Domaine', true, Column::select('domain', $this->domainChoices())),
            new Column('members', 'Formulations', true, Column::select('min', ['3' => '3 ou plus', '5' => '5 ou plus', '10' => '10 ou plus', '20' => '20 ou plus']), 'num'),
            new Column('modules', 'Modules', true, Column::select('modules', ['yes' => 'avec module', 'no' => 'aucun module']), 'num'),
            new Column('links', 'Relations', false, Column::select('links', ['yes' => 'avec relations', 'no' => 'sans relation'])),
            new Column('ref', 'Référence', false, null, '', true),
            new Column('importance', 'Importance', false, null, '', true),
        ];

        return $this->render('feature/classes.html.twig', ['pager' => $pager, 'state' => $state, 'columns' => $columns]);
    }

    /** @return array<string, string> */
    private function domainChoices(): array
    {
        return $this->taxonomy->choices();
    }

    /** Classes of features matching what is typed, for the module search (RM3994). */
    #[Route('/features/suggest', name: 'feature_suggest', priority: 10)]
    public function suggest(Request $request): \Symfony\Component\HttpFoundation\JsonResponse
    {
        $q = mb_substr(trim($request->query->getString('q')), 0, 80);

        return $this->json(mb_strlen($q) < 2 ? [] : $this->features->suggestClasses($q));
    }

    #[Route('/features/domains', name: 'feature_domains', priority: 10)]
    public function domains(\App\Catalog\DomainTaxonomy $taxonomy): Response
    {
        $figures = $this->features->domainFigures();
        $tree = [];
        foreach ($taxonomy->roots() as $root) {
            $tree[] = ['path' => $root, 'figures' => $figures[$root] ?? null, 'children' => array_map(
                static fn (string $c) => ['path' => $c, 'figures' => $figures[$c] ?? null],
                $taxonomy->children($root),
            )];
        }
        $unclassified = (int) $this->features->createQueryBuilder('f')->select('COUNT(f.id)')->where('f.domain IS NULL')->getQuery()->getSingleScalarResult();

        return $this->render('feature/domains.html.twig', ['tree' => $tree, 'unclassified' => $unclassified]);
    }

    #[Route('/features/graph', name: 'feature_graph', priority: 10)]
    public function graph(Request $request): Response
    {
        $type = \App\Enum\FeatureLinkType::tryFrom($request->query->getString('type'));
        $domain = $request->query->getString('domain');

        $list = ArrayList::build($request, null, $this->features->linksQuery($type, $domain)->getQuery()->getResult(), [
            'source' => static fn ($l) => $l->getSource()->getLabelFr().' '.$l->getSource()->getRef(),
            'type' => static fn ($l) => [$l->getType()->value],
            'target' => static fn ($l) => $l->getTarget()->getLabelFr().' '.$l->getTarget()->getRef(),
            'origin' => static fn ($l) => [$l->getOrigin()],
            'confidence' => static fn ($l) => $l->getConfidence(),
        ], 'source', 'asc', 50) + ['columns' => [
            new Column('source', 'Fonctionnalité', true, Column::text('source', 'fonctionnalité…')),
            new Column('type', 'Relation', true, Column::select('type', array_combine(array_map(static fn ($t) => $t->value, \App\Enum\FeatureLinkType::cases()), array_map(static fn ($t) => $t->label(), \App\Enum\FeatureLinkType::cases())))),
            new Column('target', 'Fonctionnalité', true, Column::text('target', 'fonctionnalité…')),
            new Column('origin', 'Origine', false, Column::select('origin', ['llm' => 'établie par agent', 'human' => 'humaine', 'auto' => 'automatique']), '', true),
            new Column('confidence', 'Confiance', true, null, 'num', true),
        ]];

        return $this->render('feature/graph.html.twig', [
            'list' => $list,
            'types' => \App\Enum\FeatureLinkType::cases(),
            'type' => $type,
            'domains' => $this->features->domains(),
            'domain' => $domain,
        ]);
    }

    #[Route('/features/{ref}', name: 'feature_show', requirements: ['ref' => '[A-Za-z0-9_.\-]+'])]
    public function show(string $ref, Request $request, \App\Repository\CoreProposalRepository $proposals, \App\Catalog\TextSimilarity $text): Response
    {
        $feature = $this->features->findOneByRef($ref) ?? throw $this->createNotFoundException();
        $implemented = [\App\Enum\CoverageDegree::Complete, \App\Enum\CoverageDegree::Partial];

        // words of the English label (core PR titles are in English), French as a fallback
        $words = $text->tokenize((string) ($feature->getLabelEn() ?? $feature->getLabelFr()));

        $prLinks = $this->features->coreLinks($feature, \App\Entity\CoreProposal::KIND_PR);
        $issueLinks = $this->features->coreLinks($feature, \App\Entity\CoreProposal::KIND_ISSUE);
        // text matches not already linked: leads to check
        $leads = $feature->isLocal() ? [] : array_values(array_filter(
            $proposals->matchingTitle($words),
            static fn (array $r) => !in_array($r['proposal']->getNumber(), array_map(static fn ($l) => $l->getItem()->getNumber(), [...$prLinks, ...$issueLinks]), true),
        ));

        // the lists of the page (model templates/_list.html.twig), each with its own sort, filters and page
        $coverage = static fn (array $rows, string $ns) => ArrayList::build($request, $ns, $rows, [
            'module' => static fn ($c) => $c->getModule()->getName(),
            'editor' => static fn ($c) => $c->getModule()->getEditor()?->getName() ?? $c->getModule()->getEditorName(),
            'price' => static fn ($c) => $c->getModule()->getPriceEur(),
            'degree' => static fn ($c) => [$c->getDegree()->value],
            'by' => static fn ($c) => [$c->isValidated() ? 'validated' : $c->getOrigin()->value],
            'confidence' => static fn ($c) => $c->getConfidence(),
            'score' => static fn ($c) => $c->getModule()->getQualityScore(),
            'lifecycle' => static fn ($c) => [$c->getModule()->getLifecycle()],
        ], 'module') + ['columns' => [
            new Column('module', 'Module', true, Column::text('module', 'module…')),
            new Column('editor', 'Éditeur', true, Column::text('editor', 'éditeur…')),
            new Column('sources', 'Sources'),
            new Column('price', 'Prix HT', true, null, 'num'),
            new Column('degree', 'Degré', false, Column::select('degree', array_combine(array_map(static fn ($d) => $d->value, \App\Enum\CoverageDegree::cases()), array_map(static fn ($d) => $d->label(), \App\Enum\CoverageDegree::cases())))),
            new Column('by', 'Établi par', false, Column::select('by', ['validated' => 'validé', 'llm' => 'classement auto', 'auto' => 'déclaré par le module'])),
            new Column('score', 'Score', true, null, 'num', true),
            new Column('lifecycle', 'Cycle de vie', false, Column::select('lifecycle', array_map(static fn ($d) => $d[0], \App\Quality\Activity::MODULE)), '', true),
            new Column('confidence', 'Confiance', true, null, 'num', true),
        ]];
        $lists = [
            // one row per formulation: the modules that state it with the same words together (RM4005)
            'members' => ArrayList::build($request, 'members', self::byWording($this->features->members($feature)), [
                'label' => static fn ($r) => $r['first']->getLabelFr().' '.$r['first']->getLabelEn(),
                'module' => static fn ($r) => implode(' ', array_map(static fn ($m) => $m->getSourceModule()?->getName() ?? '', $r['features'])),
                'count' => static fn ($r) => \count($r['features']),
                'origin' => static fn ($r) => array_values(array_unique(array_map(static fn ($m) => $m->getOrigin(), $r['features']))),
            ], 'label') + ['columns' => [
                new Column('label', 'Formulation', true, Column::text('label', 'formulation…')),
                new Column('module', 'Modules', true, Column::text('module', 'module…')),
                new Column('count', 'Nb', true, null, 'num'),
                new Column('origin', 'Origine', false, Column::select('origin', ['extracted' => 'extraite', 'manifest' => 'déclarée', 'referential' => 'référentiel', 'requested' => 'demandée'])),
            ]],
            'similar' => ArrayList::build($request, 'similar', $this->features->similar($feature, 200), [
                'label' => static fn ($s) => $s->getSimilar()->getLabelFr(),
                'module' => static fn ($s) => $s->getSimilar()->getSourceModule()?->getName(),
                'class' => static fn ($s) => $s->getSimilar()->getCanonical()?->getLabelFr(),
                'score' => static fn ($s) => $s->getScore(),
            ], 'score', 'desc', 10) + ['columns' => [
                new Column('label', 'Fonctionnalité', true, Column::text('label', 'fonctionnalité…')),
                new Column('module', 'Module', true, Column::text('module', 'module…')),
                new Column('class', 'Classe', true, Column::text('class', 'classe…')),
                new Column('score', 'Similarité', true, null, 'num'),
            ]],
            'modules' => $coverage($this->features->coveragesQuery($feature, $implemented)->getQuery()->getResult(), 'modules'),
            'announced' => $coverage($this->features->coveragesQuery($feature, [\App\Enum\CoverageDegree::Announced, \App\Enum\CoverageDegree::Abandoned])->getQuery()->getResult(), 'announced'),
            'prs' => ArrayList::build($request, 'prs', $prLinks, [
                'number' => static fn ($l) => $l->getItem()->getNumber(),
                'title' => static fn ($l) => $l->getItem()->getTitle(),
                'state' => static fn ($l) => [$l->getItem()->getState()],
                'created' => static fn ($l) => $l->getItem()->getCreatedAt()->format('Y-m-d'),
                'by' => static fn ($l) => [$l->isValidated() ? 'validated' : 'auto'],
            ], 'created', 'desc') + ['columns' => [
                new Column('number', 'PR', true, Column::text('number', 'n°…')),
                new Column('title', 'Titre', true, Column::text('title', 'titre…')),
                new Column('refs', 'Tickets cités'),
                new Column('state', 'État', false, Column::select('state', ['open' => 'ouverte', 'closed_unmerged' => 'fermée sans merge'])),
                new Column('created', 'Créée', true, null, 'nowrap'),
                new Column('by', 'Établi par', false, Column::select('by', ['validated' => 'validé', 'auto' => 'auto'])),
            ]],
            'issues' => ArrayList::build($request, 'issues', $issueLinks, [
                'number' => static fn ($l) => $l->getItem()->getNumber(),
                'title' => static fn ($l) => $l->getItem()->getTitle(),
                'thumbs' => static fn ($l) => $l->getItem()->getThumbsUp(),
                'state' => static fn ($l) => [$l->getItem()->getState()],
                'created' => static fn ($l) => $l->getItem()->getCreatedAt()->format('Y-m-d'),
                'by' => static fn ($l) => [$l->isValidated() ? 'validated' : 'auto'],
            ], 'thumbs', 'desc') + ['columns' => [
                new Column('number', 'Ticket', true, Column::text('number', 'n°…')),
                new Column('title', 'Titre', true, Column::text('title', 'titre…')),
                new Column('thumbs', '👍', true, null, 'num'),
                new Column('state', 'État', false, Column::select('state', ['open' => 'ouvert', 'closed' => 'fermé'])),
                new Column('created', 'Créé', true, null, 'nowrap'),
                new Column('by', 'Établi par', false, Column::select('by', ['validated' => 'validé', 'auto' => 'auto'])),
            ]],
            'leads' => ArrayList::build($request, 'leads', $leads, [
                'number' => static fn ($r) => $r['proposal']->getNumber(),
                'title' => static fn ($r) => $r['proposal']->getTitle(),
                'state' => static fn ($r) => ['open' === $r['proposal']->getState() ? 'open' : 'closed'],
                'created' => static fn ($r) => $r['proposal']->getCreatedAt()->format('Y-m-d'),
                'score' => static fn ($r) => $r['score'],
            ], 'score', 'desc', 10) + ['columns' => [
                new Column('number', '#', true, Column::text('number', 'n°…')),
                new Column('title', 'Titre', true, Column::text('title', 'titre…')),
                new Column('state', 'État', false, Column::select('state', ['open' => 'ouvert', 'closed' => 'fermé'])),
                new Column('created', 'Créé', true, null, 'nowrap'),
                new Column('score', 'Mots communs', true, null, 'num', true),
            ]],
        ];

        // its context (RM4116): every relation with another class, one row each, filterable and paginated
        $relations = [];
        foreach ($feature->getLinks() as $l) {
            $relations[] = ['rel' => ['includes' => 'includes', 'depends_on' => 'depends_on', 'alternative_to' => 'alternative', 'overlaps' => 'overlaps'][$l->getType()->value], 'feature' => $l->getTarget()];
        }
        foreach ($this->features->incomingLinks($feature) as $l) {
            $relations[] = ['rel' => ['includes' => 'part_of', 'depends_on' => 'needed_by', 'alternative_to' => 'alternative', 'overlaps' => 'overlaps'][$l->getType()->value], 'feature' => $l->getSource()];
        }
        $moduleCounts = $this->features->moduleCounts(array_map(static fn ($r) => $r['feature']->getId(), $relations));
        $relations = array_map(static fn ($r) => $r + ['modules' => $moduleCounts[$r['feature']->getId()] ?? 0], $relations);
        $order = array_flip(self::RELATIONS_ORDER);
        $lists['context'] = ArrayList::build($request, 'ctx', $relations, [
            'rel' => static fn ($r) => [$r['rel']],
            'relation' => static fn ($r) => $order[$r['rel']],
            'label' => static fn ($r) => $r['feature']->getLabelFr(),
            'modules' => static fn ($r) => $r['modules'],
            'domain' => static fn ($r) => (string) $r['feature']->getDomain(),
        ], 'relation', 'asc', 15) + ['columns' => [
            new Column('relation', 'Relation', true, Column::select('rel', self::RELATIONS)),
            new Column('label', 'Fonctionnalité', true, Column::text('label', 'libellé…')),
            new Column('modules', 'Modules', true, null, 'num'),
            new Column('domain', 'Domaine', true, Column::text('domain', 'domaine…')),
        ]];

        // hooks and triggers of Dolibarr that go with its class (RM3985)
        $db = $this->features->getEntityManager()->getConnection();
        $rep = $feature->getRepresentative()->getId();
        // what the modules of the class use (a fact), and which of it stands out (feature_hook / feature_trigger)
        $used = static fn (string $sql) => $db->fetchAllAssociative($sql, [$rep, $rep]);
        $hooksTriggers = [
            'used_hooks' => $used("SELECT h.method AS name, h.label, COUNT(DISTINCT c.module_id) AS modules FROM coverage c JOIN feature f ON f.id = c.feature_id JOIN module_hook mh ON mh.module_id = c.module_id JOIN dolibarr_hook h ON h.id = mh.hook_id
                WHERE (f.id = ? OR f.canonical_id = ?) AND c.degree IN ('complete', 'partial') GROUP BY h.id ORDER BY 3 DESC, 1 LIMIT 30"),
            'used_triggers' => $used("SELECT t.code AS name, CONCAT(t.object, ' : ', t.action) AS label, COUNT(DISTINCT c.module_id) AS modules FROM coverage c JOIN feature f ON f.id = c.feature_id JOIN module_trigger mt ON mt.module_id = c.module_id JOIN dolibarr_trigger t ON t.id = mt.trigger_id
                WHERE (f.id = ? OR f.canonical_id = ?) AND c.degree IN ('complete', 'partial') GROUP BY t.id ORDER BY 3 DESC, 1 LIMIT 30"),
            'hooks' => $db->fetchAllAssociative('SELECT h.method AS name, h.label, x.note, x.origin FROM feature_hook x JOIN dolibarr_hook h ON h.id = x.hook_id WHERE x.feature_id = ? ORDER BY 1', [$rep]),
            'triggers' => $db->fetchAllAssociative("SELECT t.code AS name, CONCAT(t.object, ' : ', t.action) AS label, x.note, x.origin FROM feature_trigger x JOIN dolibarr_trigger t ON t.id = x.trigger_id WHERE x.feature_id = ? ORDER BY 1", [$rep]),
        ];

        return $this->render('feature/show.html.twig', [
            'hooks_triggers' => $hooksTriggers,
            'feature' => $feature,
            'incoming' => $this->features->incomingLinks($feature),
            'members' => $lists['members']['pager']->total > 0 || [] !== $lists['members']['state']->filters,
            'siblings' => $this->features->countSiblings($feature),
            'relations' => [] !== $relations,
            'stats' => $this->features->coverageStats($feature),
            'lists' => $lists,
            'cited' => $proposals->byNumbers(array_merge(...array_map(static fn ($l) => $l->getItem()->getRefs(), $prLinks), ...[[]])),
            'leads' => [] !== $leads,
        ]);
    }

    /** The relations of a class with another, as the list shows them (RM4116) */
    private const RELATIONS = ['part_of' => 'fait partie de', 'includes' => 'inclut', 'depends_on' => 'dépend de', 'needed_by' => 'nécessaire à', 'alternative' => 'alternative', 'overlaps' => 'recoupe'];
    private const RELATIONS_ORDER = ['part_of', 'includes', 'depends_on', 'needed_by', 'alternative', 'overlaps'];

    /**
     * Features grouped by their wording (same words, case and spaces aside).
     *
     * @param list<\App\Entity\Feature> $features
     *
     * @return list<array{first: \App\Entity\Feature, features: list<\App\Entity\Feature>}>
     */
    private static function byWording(array $features): array
    {
        $out = [];
        foreach ($features as $f) {
            $k = mb_strtolower(preg_replace('/\s+/', ' ', trim($f->getLabelFr())));
            $out[$k] ??= ['first' => $f, 'features' => []];
            $out[$k]['features'][] = $f;
        }

        return array_values($out);
    }
}
