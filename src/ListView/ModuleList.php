<?php

namespace App\ListView;

use App\Pagination\TableState;
use App\Repository\ModuleRepository;
use Doctrine\ORM\QueryBuilder;
use Doctrine\DBAL\ArrayParameterType;
use App\Pagination\Pagination;
use App\Entity\Module;
use Symfony\Component\HttpFoundation\Request;

/**
 * The list of modules (model templates/_list.html.twig, cells templates/module/_cells.html.twig):
 * its columns, sorts and filters, shared by the modules page and the page of an editor.
 */
final class ModuleList
{
    public const SORTS = [
        'name' => 'm.name',
        'numero' => 'm.numero',
        'editor' => 'm.editorName',
        'category' => 'm.category',
        'price' => 'm.priceEur',
        'deps' => 'SIZE(m.dependencies)',
        'features' => 'SIZE(m.coverages)',
        'repos' => 'repoCount',
        'contributors' => 'contributorCount',
        'quality' => 'qualitySort',
        'dolibarr' => 'dolibarrSort',
        'rating' => 'ratingSort',
        'editor_score' => 'editorScoreSort',
        'seen' => 'm.lastSeenAt',
        'last_activity' => 'activitySort',
        'license' => 'm.license',
    ];

    public function __construct(private readonly ModuleRepository $modules)
    {
    }

    public function state(Request $request, ?string $ns = null): TableState
    {
        return TableState::fromRequest($request, self::SORTS, 'name', 'asc', $ns);
    }

    /** @return list<Column> */
    public function columns(): array
    {
        $categories = [];
        foreach ($this->modules->categories() as $c => $n) {
            $categories[$c] = $c.' ('.$n.')';
        }
        $lifecycles = array_map(static fn ($d) => $d[0], \App\Quality\Activity::MODULE);
        $activities = array_map(static fn ($d) => $d[0], \App\Quality\Activity::ACTOR);

        return [
            new Column('name', 'Module', true, Column::text('name', 'nom…')),
            new Column('numero', 'N°', true, Column::text('numero', 'n° ou a-b'), 'num'),
            new Column('sources', 'Sources', false, Column::select('source', ['dolistore' => 'Dolistore', 'github' => 'GitHub', 'forge' => 'Autres forges (GitLab, Codeberg…)', 'marketplace' => 'Autres places', 'local' => 'Dépôts locaux', 'fork' => 'avec des forks', 'fork_only' => 'connus par un fork seulement'])),
            new Column('repos', 'Dépôts', true, null, 'num'),
            new Column('editor', 'Éditeur', true, Column::text('editor', 'éditeur…')),
            new Column('editor_logo', 'Logo éd.', false, null, 'logo-cell'),
            new Column('editor_score', 'Note éd.', true, null, 'num', title: 'Note de l\'éditeur sur 100'),
            new Column('category', 'Catégorie', true, Column::select('category', $categories)),
            new Column('price', 'Prix HT', true, Column::select('price', ['free' => 'gratuit', 'paid' => 'payant', 'unknown' => 'inconnu']), 'num'),
            new Column('version', 'Version', false, Column::text('version', 'version…')),
            new Column('dolibarr', 'Dolibarr', true, Column::text('dolibarr', 'ex. 20'), 'nowrap', title: 'Versions de Dolibarr prises en charge : minimum déclaré → plus récente (déclarée ou déduite, source au survol)'),
            new Column('deps', 'Dépend.', true, null, 'num'),
            new Column('contributors', 'Contrib.', true, null, 'num', true, title: 'Personnes qui ont commité dans le module, forks compris'),
            new Column('features', 'Fonct.', true, Column::select('features', ['yes' => 'avec', 'no' => 'sans']), 'num'),
            new Column('quality', 'Qualité', true, Column::select('quality', ['75' => '≥ 75', '50' => '≥ 50', '25' => '≥ 25']), 'num'),
            new Column('rating', 'Avis', true, Column::select('rating', ['yes' => 'avec avis', '4' => '≥ 4/5']), 'num nowrap'),
            new Column('lifecycle', 'Cycle de vie', false, Column::select('lifecycle', $lifecycles)),
            // optional columns, added with the "Colonnes" menu
            new Column('last_activity', 'Dernière activité', true, null, 'nowrap', true),
            new Column('license', 'Licence', true, Column::text('license', 'licence…'), '', true),
            new Column('stars', 'Étoiles', false, null, 'num', true),
            new Column('editor_activity', 'Activité éd.', false, Column::select('editor_activity', $activities), '', true),
            new Column('partner', 'Partenaire', false, Column::select('partner', ['yes' => 'partenaire privilégié', 'no' => 'non']), '', true),
            new Column('class', 'Classe', false, null, '', true),
            new Column('seen', 'Vu le', true, null, 'nowrap', true),
        ];
    }

    /**
     * Paginates the list, and counts the dependencies and features of the modules of the page in two
     * queries (instead of two per row).
     */
    public function paginate(Pagination $pager, QueryBuilder $qb): Pagination
    {
        $pager->query($qb, true);
        $ids = array_map(static fn (Module $m) => $m->getId(), $pager->items);
        if ($ids) {
            $db = $this->modules->getEntityManager()->getConnection();
            $count = static fn (string $table) => $db->fetchAllKeyValue("SELECT module_id, COUNT(*) FROM $table WHERE module_id IN (?) GROUP BY module_id", [$ids], [ArrayParameterType::INTEGER]);
            $deps = $count('module_dependency');
            $cov = $count('coverage');
            foreach ($pager->items as $m) {
                $m->setListCounts((int) ($deps[$m->getId()] ?? 0), (int) ($cov[$m->getId()] ?? 0));
            }
        }

        return $pager;
    }

    /**
     * The query of the list.
     *
     * @param string  $scope  external | core | tests | all
     * @param ?string                    $editor  editor slug (or raw name)
     * @param list<\App\Entity\Feature> $classes representatives of classes of features (RM3994): the
     *                                             module implements each one (or one at least, $any),
     *                                             itself or by one of its equivalent formulations
     */
    public function query(TableState $state, string $scope = 'external', ?string $search = null, ?string $editor = null, array $classes = [], bool $any = false, ?string $hook = null, ?string $trigger = null): QueryBuilder
    {
        $core = match ($scope) {
            'core' => true,
            'all' => null,
            default => false,
        };
        $qb = $this->modules->searchQuery($search, null, $core, $state->filter('category'), $editor, $state->filter('source'))
            ->leftJoin('m.releases', 'r')->addSelect('r')
            ->leftJoin('m.sources', 's')->addSelect('s')
            // repositories publishing the module (GitHub copies and forks): the most forked first
            ->addSelect("(SELECT COUNT(rc.id) FROM App\\Entity\\ModuleSource rc WHERE rc.module = m AND rc.type = 'github') AS HIDDEN repoCount")
            // the people who committed in it, forks included (RM4009)
            ->addSelect('(SELECT COUNT(DISTINCT COALESCE(IDENTITY(pc.owner), pc.id)) FROM App\\Entity\\ModuleContribution mcc JOIN mcc.person pc WHERE mcc.module = m) AS HIDDEN contributorCount')
            ->addSelect('COALESCE(m.qualityScore, -1) AS HIDDEN qualitySort', 'COALESCE(m.ratingAvg, 0) AS HIDDEN ratingSort')
            ->addSelect("COALESCE(m.lastActivityAt, '1970-01-01') AS HIDDEN activitySort")
            ->addSelect('COALESCE(m.dolibarrMax, -1) AS HIDDEN dolibarrSort') // RM3982: the most recent version supported
            // the editor and its score (RM3941), shown and sortable in the list
            ->leftJoin('m.editor', 'me')->addSelect('me')
            ->addSelect('COALESCE(me.qualityScore, -1) AS HIDDEN editorScoreSort');
        // test and template modules (myModule, Test…) are listed apart
        match ($scope) {
            'tests' => $qb->andWhere("m.testFlag IS NOT NULL AND m.testFlag <> 'admin:real'"),
            'external' => $qb->andWhere("m.testFlag IS NULL OR m.testFlag = 'admin:real'"),
            default => null,
        };
        if (null !== ($v = $state->filter('quality')) && ctype_digit($v)) {
            $qb->andWhere('m.qualityScore >= :fquality')->setParameter('fquality', (int) $v); // "75" = at least 75
        }
        if (null !== $v = $state->filter('lifecycle')) {
            $qb->andWhere('m.lifecycle = :flifecycle')->setParameter('flifecycle', $v);
        }
        if (null !== $v = $state->filter('editor_activity')) {
            $qb->andWhere('me.activity = :feditoractivity')->setParameter('feditoractivity', $v);
        }
        match ($state->filter('partner')) {
            'yes' => $qb->andWhere('me.preferredPartner = true'),
            'no' => $qb->andWhere('me.id IS NULL OR me.preferredPartner = false'),
            default => null,
        };
        if (null !== $v = $state->like('license')) {
            $qb->andWhere('LOWER(m.license) LIKE :flicense')->setParameter('flicense', $v);
        }
        match ($state->filter('rating')) {
            'yes' => $qb->andWhere('m.ratingCount > 0'),
            '4' => $qb->andWhere('m.ratingAvg >= 4'),
            default => null,
        };
        if (null !== $v = $state->like('name')) {
            $qb->andWhere('LOWER(m.name) LIKE :fname OR LOWER(m.moduleKey) LIKE :fname')->setParameter('fname', $v);
        }
        if (null !== $v = $state->filter('numero')) {
            // "none" = no number; "500000-599999" = a range; "104000" = exactly
            if ('none' === $v) {
                $qb->andWhere('m.numero IS NULL');
            } elseif (preg_match('/^(\d+)\s*-\s*(\d+)$/', $v, $nm)) {
                $qb->andWhere('m.numero BETWEEN :fnum1 AND :fnum2')->setParameter('fnum1', (int) $nm[1])->setParameter('fnum2', (int) $nm[2]);
            } elseif (ctype_digit($v)) {
                $qb->andWhere('m.numero = :fnum')->setParameter('fnum', (int) $v);
            }
        }
        if (null !== $v = $state->like('editor')) {
            $qb->andWhere('LOWER(m.editorName) LIKE :feditor')->setParameter('feditor', $v);
        }
        match ($state->filter('price')) {
            'free' => $qb->andWhere('m.priceEur = 0'),
            'paid' => $qb->andWhere('m.priceEur > 0'),
            'unknown' => $qb->andWhere('m.priceEur IS NULL'),
            default => null,
        };
        if (null !== $v = $state->like('version')) {
            $qb->andWhere('EXISTS (SELECT 1 FROM App\\Entity\\ModuleRelease rv WHERE rv.module = m AND LOWER(rv.version) LIKE :fversion)')->setParameter('fversion', $v);
        }
        if (null !== $v = $state->filter('dolibarr')) {
            // modules supporting this major version (RM3982): from the declared minimum to the most recent one
            $qb->andWhere('m.dolibarrMax >= :fmajor AND (m.dolibarrMin IS NULL OR m.dolibarrMin <= :fmajor)')->setParameter('fmajor', (int) $v);
        }
        // implemented (complete or partial) by the feature itself or a formulation grouped under it
        $implements = static fn (string $s, string $param) => "EXISTS (SELECT 1 FROM App\\Entity\\Coverage c$s JOIN c$s.feature f$s WHERE c$s.module = m AND c$s.degree IN ('complete', 'partial') AND (f$s IN ($param) OR f$s.canonical IN ($param)))";
        if ($classes && $any) {
            $qb->andWhere($implements('any', ':fclasses'))->setParameter('fclasses', $classes);
        } else {
            foreach (array_values($classes) as $i => $class) {
                $qb->andWhere($implements((string) $i, ":fclass$i"))->setParameter("fclass$i", $class);
            }
        }
        // modules implementing a hook / reacting to a trigger of Dolibarr (RM3985)
        if (null !== $hook) {
            $qb->andWhere('EXISTS (SELECT 1 FROM App\\Entity\\ModuleHook qmh JOIN qmh.hook qh WHERE qmh.module = m AND qh.method = :fhook)')->setParameter('fhook', $hook);
        }
        if (null !== $trigger) {
            $qb->andWhere('EXISTS (SELECT 1 FROM App\\Entity\\ModuleTrigger qmt JOIN qmt.trigger qt WHERE qmt.module = m AND qt.code = :ftrigger)')->setParameter('ftrigger', $trigger);
        }
        match ($state->filter('features')) {
            'yes' => $qb->andWhere('SIZE(m.coverages) > 0'),
            'no' => $qb->andWhere('SIZE(m.coverages) = 0'),
            default => null,
        };

        return $state->applySort($qb, 'm.id');
    }
}
