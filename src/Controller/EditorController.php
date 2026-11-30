<?php

namespace App\Controller;

use App\ListView\ArrayList;
use App\ListView\Column;
use App\Quality\Activity;
use App\Pagination\Pagination;
use App\Pagination\TableState;
use App\Repository\EditorRepository;
use App\Repository\ModuleRepository;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

final class EditorController extends AbstractController
{
    public function __construct(
        private readonly EditorRepository $editors,
        private readonly ModuleRepository $modules,
        private readonly \App\Repository\PersonRepository $people,
        private readonly \App\Repository\ReviewRepository $reviews,
        private readonly \Doctrine\ORM\EntityManagerInterface $em,
    ) {
    }

    #[Route('/editors', name: 'editor_index')]
    public function index(Request $request): Response
    {
        $state = TableState::fromRequest($request, [
            'name' => 'e.name',
            'country' => 'e.country',
            'modules' => 'n',
            'categories' => 'categories',
            'score' => 'e.qualityScore',
            'last_activity' => 'e.lastActivityAt',
            'website' => 'e.website',
        ], 'modules', 'desc');
        $pager = Pagination::fromRequest($request)->callback(
            $this->editors->countRanked($state),
            fn (int $offset, int $limit) => $this->editors->ranked($offset, $limit, $state),
        );

        $countries = $this->editors->countries();
        $columns = [
            new Column('name', 'Éditeur', true, Column::text('name', 'nom ou site…')),
            new Column('logo', 'Logo', false, null, 'logo-cell'),
            new Column('partner', 'Partenaire', false, Column::select('partner', ['yes' => 'partenaires privilégiés', 'no' => 'non partenaires'])),
            new Column('website', 'Site', true, Column::select('website', ['yes' => 'connu', 'no' => 'inconnu'])),
            new Column('country', 'Pays', true, Column::select('country', array_combine($countries, $countries))),
            new Column('modules', 'Modules', true, Column::select('min', ['2' => '2 ou plus', '5' => '5 ou plus', '10' => '10 ou plus', '20' => '20 ou plus']), 'num'),
            new Column('categories', 'Catégories', true, null, 'num'),
            new Column('score', 'Note', true, null, 'num'),
            new Column('activity', 'Activité', false, Column::select('activity', array_map(static fn ($d) => $d[0], Activity::ACTOR))),
            // optional columns
            new Column('last_activity', 'Dernière activité', true, null, 'nowrap', true),
            new Column('github', 'Comptes GitHub', false, null, '', true),
            new Column('specialties', 'Spécialités', false, null, '', true),
            new Column('team', 'Équipe', false, null, 'nowrap', true, title: 'Membres de l\'éditeur / personnes qui ont commité dans ses modules'),
        ];

        return $this->render('editor/index.html.twig', ['pager' => $pager, 'state' => $state, 'columns' => $columns]);
    }

    #[Route('/editors/{slug}', name: 'editor_show', requirements: ['slug' => '[a-z0-9-]+'])]
    public function show(string $slug, Request $request, \App\Forge\ForgeConfig $forges, \App\ListView\ModuleList $moduleList, \App\Editor\EditorMembers $editorMembers, \App\Quality\EditorCriteria $criteria): Response
    {
        $editor = $this->editors->findOneBySlug($slug) ?? throw $this->createNotFoundException();
        $stats = $this->editors->stats($editor);
        // its members (RM3995): contributors tied to the editor, by login
        $members = $editorMembers->shown($editor);
        $memberOf = [];
        foreach ($members as $m) {
            $memberOf[$m['login']] = $m;
        }

        // the lists of the page, each with its own sort, filters and page
        $moduleState = $moduleList->state($request, 'modules');
        $lists = [
            'modules' => [
                'state' => $moduleState,
                'pager' => $moduleList->paginate(Pagination::fromRequest($request, 25, 'modules'), $moduleList->query($moduleState, 'external', null, $editor->getSlug())),
                'columns' => $moduleList->columns(),
            ],
            'contributors' => ArrayList::build($request, 'contributors', array_map(static fn (array $c) => $c + ['member' => $memberOf[(string) $c['person']->getLogin()] ?? null], $this->people->forEditor($editor)), [
                'name' => static fn ($c) => $c['person']->getName(),
                'member' => static fn ($c) => [null !== $c['member'] && $c['member']['member'] ? 'yes' : 'no'],
                'login' => static fn ($c) => $c['person']->getLogin(),
                'commits' => static fn ($c) => $c['commits'],
                'modules' => static fn ($c) => $c['modules'],
                'last' => static fn ($c) => $c['lastAt'],
                'activity' => static fn ($c) => $c['person']->getActivity(),
                'score' => static fn ($c) => $c['person']->getQualityScore(),
            ], 'commits', 'desc') + ['columns' => [
                new Column('name', 'Personne', true, Column::text('name', 'nom…')),
                new Column('avatar', 'Avatar', false, null, 'logo-cell'),
                new Column('login', 'Compte GitHub du contributeur', true, Column::text('login', 'pseudo…')),
                new Column('member', 'Membre de l\'éditeur', false, Column::select('member', ['yes' => 'membre', 'no' => 'contributeur seulement'])),
                new Column('commits', 'Commits', true, null, 'num'),
                new Column('modules', 'Modules', true, null, 'num'),
                new Column('last', 'Dernier commit', true, null, 'nowrap'),
                new Column('score', 'Note', true, null, 'num', true),
                new Column('activity', 'Activité', true, Column::select('activity', array_map(static fn ($d) => $d[0], Activity::ACTOR)), '', true),
            ]],
            'forks' => ArrayList::build($request, 'forks', $this->editors->forks($editor), [
                'name' => static fn ($f) => $f['name'],
                'repository' => static fn ($f) => $f['repository'],
                'parent' => static fn ($f) => $f['parent'],
                'pushed' => static fn ($f) => $f['pushed_at'],
            ], 'pushed', 'desc') + ['columns' => [
                new Column('name', 'Module', true, Column::text('name', 'module…')),
                new Column('repository', 'Fork', true, Column::text('repository', 'dépôt…')),
                new Column('parent', 'Dépôt d\'origine', true, Column::text('parent', 'origine…')),
                new Column('pushed', 'Dernier push', true, null, 'nowrap'),
            ]],
            'features' => ArrayList::build($request, 'features', $stats['features'], [
                'label' => static fn ($f) => $f['label'].' '.$f['ref'],
                'n' => static fn ($f) => $f['n'],
                'modules' => static fn ($f) => implode(' ', array_column($f['modules'], 'name')),
            ], 'n', 'desc') + ['columns' => [
                new Column('label', 'Fonctionnalité', true, Column::text('label', 'fonctionnalité…')),
                new Column('n', 'Modules', true, null, 'num'),
                new Column('modules', 'Modules concernés', false, Column::text('modules', 'module…')),
            ]],
        ];

        return $this->render('editor/show.html.twig', [
            'editor' => $editor,
            'stats' => $stats,
            'criteria' => $criteria->of($editor),
            'members' => $members,
            'lists' => $lists,
            'forges' => $forges->ofEditor($editor->getSlug()),
            'partner' => $this->em->getRepository(\App\Entity\Partner::class)->findOneBy(['editor' => $editor]),
            'id_ranges' => $this->em->getRepository(\App\Entity\ModuleIdRange::class)->findBy(['editor' => $editor], ['start' => 'ASC']),
            'reviews' => $this->reviews->forTarget($editor),
            'review_summary' => $this->reviews->summary($editor),
            'my_review' => $this->getUser() instanceof \App\Entity\User ? $this->reviews->findOneFor($this->getUser(), $editor) : null,
            'can_review' => ReviewController::canReview($this->getUser() instanceof \App\Entity\User ? $this->getUser() : null),
            'tokens' => $this->isGranted('ROLE_ADMIN') ? $this->em->getRepository(\App\Entity\EditorApiToken::class)->findBy(['editor' => $editor], ['createdAt' => 'DESC']) : [],
            'new_token' => $request->getSession()->getFlashBag()->get('api_token')[0] ?? null,
        ]);
    }
}
