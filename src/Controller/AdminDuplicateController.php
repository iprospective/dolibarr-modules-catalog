<?php

namespace App\Controller;

use App\Catalog\DuplicateFinder;
use App\Catalog\ModuleCatalogUpdater;
use App\Entity\DuplicateDecision;
use App\Entity\Module;
use App\Pagination\Pagination;
use App\Repository\ModuleRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * Admin: decide whether two catalogue entries are the same module. "Same" merges at once (the
 * store listing into the module known by its code, else the newer listing into the older one);
 * "distinct" is remembered and never proposed again. Every verdict is kept (who, when).
 */
#[IsGranted('ROLE_ADMIN')]
final class AdminDuplicateController extends AbstractController
{
    public function __construct(
        private readonly DuplicateFinder $finder,
        private readonly ModuleCatalogUpdater $updater,
        private readonly ModuleRepository $modules,
        private readonly EntityManagerInterface $em,
    ) {
    }

    #[Route('/admin/doublons', name: 'admin_duplicates', methods: ['GET'])]
    public function index(Request $request): Response
    {
        ['merges' => $merges, 'candidates' => $candidates] = $this->finder->find();
        $reasons = array_count_values(array_map(static fn ($c) => preg_replace('/^(même éditeur), .*/', '$1, noms ou descriptions proches', $c['reason']), $candidates));
        arsort($reasons);
        if ('' !== $reason = $request->query->getString('reason')) {
            $candidates = array_values(array_filter($candidates, static fn ($c) => str_starts_with($c['reason'], explode(', noms', $reason)[0])));
        }

        return $this->render('admin/duplicates.html.twig', [
            'pager' => Pagination::fromRequest($request, 25)->array($candidates),
            'sure' => $merges,
            'reasons' => $reasons,
            'reason' => $reason,
            'decisions' => \App\ListView\ArrayList::build($request, 'decisions', $this->em->getRepository(DuplicateDecision::class)->findBy([], ['decidedAt' => 'DESC']), [
                'pair' => static fn (DuplicateDecision $d) => $d->getLabel().' '.$d->getKeyA().' '.$d->getKeyB(),
                'verdict' => static fn (DuplicateDecision $d) => [$d->getVerdict()],
                'by' => static fn (DuplicateDecision $d) => $d->getDecidedBy(),
                'at' => static fn (DuplicateDecision $d) => $d->getDecidedAt()->format('Y-m-d H:i'),
            ], 'at', 'desc') + ['columns' => [
                new \App\ListView\Column('pair', 'Paire', true, \App\ListView\Column::text('pair', 'module ou clé…')),
                new \App\ListView\Column('verdict', 'Verdict', true, \App\ListView\Column::select('verdict', ['same' => 'même module (fusionné)', 'distinct' => 'modules distincts'])),
                new \App\ListView\Column('by', 'Par', true, \App\ListView\Column::text('by', 'admin…')),
                new \App\ListView\Column('at', 'Le', true, null, 'nowrap'),
            ]],
        ]);
    }

    #[Route('/admin/doublons/decision', name: 'admin_duplicates_decide', methods: ['POST'])]
    public function decide(Request $request): RedirectResponse
    {
        $back = $this->redirectToRoute('admin_duplicates', array_filter(['page' => $request->request->getInt('page') ?: null, 'reason' => $request->request->getString('reason') ?: null]));
        if (!$this->isCsrfTokenValid('submit', $request->request->getString('_token'))) {
            $this->addFlash('warning', 'Formulaire expiré : recommencez.');

            return $back;
        }
        $a = $this->modules->findOneByKey($request->request->getString('a'));
        $b = $this->modules->findOneByKey($request->request->getString('b'));
        $verdict = $request->request->getString('verdict');
        if (null === $a || null === $b || $a === $b || !in_array($verdict, [DuplicateDecision::SAME, DuplicateDecision::DISTINCT], true)) {
            $this->addFlash('warning', 'Cette paire n\'existe plus (déjà fusionnée ?).');

            return $back;
        }
        $label = $a->getName().' ⇄ '.$b->getName();
        $user = $this->getUser()?->getUserIdentifier() ?? '?';
        $existing = $this->em->getRepository(DuplicateDecision::class)->findOneBy(array_combine(['keyA', 'keyB'], DuplicateDecision::pair($a->getModuleKey(), $b->getModuleKey())));
        if (null !== $existing) {
            $this->em->remove($existing);
            $this->em->flush();
        }
        $this->em->persist(new DuplicateDecision($a->getModuleKey(), $b->getModuleKey(), $verdict, $label, $user));

        if (DuplicateDecision::SAME === $verdict) {
            [$from, $into] = self::direction($a, $b);
            $this->updater->mergeInto($from, $into);
            $this->updater->flush();
            $this->addFlash('success', sprintf('« %s » fusionné dans « %s ».', $from->getName(), $into->getName()));
        } else {
            $this->em->flush();
            $this->addFlash('success', sprintf('« %s » et « %s » : modules distincts, la paire ne sera plus proposée.', $a->getName(), $b->getName()));
        }

        return $back;
    }

    #[Route('/admin/doublons/surs', name: 'admin_duplicates_sure', methods: ['POST'])]
    public function applySure(Request $request): RedirectResponse
    {
        if ($this->isCsrfTokenValid('submit', $request->request->getString('_token'))) {
            $gone = [];
            $n = 0;
            foreach ($this->finder->find()['merges'] as $m) {
                $into = $m['into'];
                while (isset($gone[spl_object_id($into)])) {
                    $into = $gone[spl_object_id($into)];
                }
                $this->updater->mergeInto($m['from'], $into);
                $gone[spl_object_id($m['from'])] = $into;
                ++$n;
            }
            $this->updater->flush();
            $this->addFlash('success', sprintf('%d fusion(s) sûre(s) appliquée(s).', $n));
        }

        return $this->redirectToRoute('admin_duplicates');
    }

    /** @return array{Module, Module} [absorbed, kept]: the module known by its code is kept, else the oldest listing */
    public static function direction(Module $a, Module $b): array
    {
        if ($a->isStoreOnly() !== $b->isStoreOnly()) {
            return $a->isStoreOnly() ? [$a, $b] : [$b, $a];
        }

        return DuplicateFinder::listingId($a) <= DuplicateFinder::listingId($b) ? [$b, $a] : [$a, $b];
    }
}
