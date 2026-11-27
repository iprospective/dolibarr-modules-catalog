<?php

namespace App\Controller;

use App\Entity\CoreProposal;
use App\Entity\Coverage;
use App\Entity\Feature;
use App\Entity\FeatureCoreLink;
use App\Entity\ModuleContribution;
use App\Entity\Person;
use App\Repository\FeatureRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * « Qui a travaillé sur… ? » — pick several features; lists the modules, core
 * PRs (merged or not) and issues that cover them (all of them, or at least
 * one), and the editors and people behind them, to get in touch.
 * A picked feature stands for its whole equivalence class.
 */
final class WhoController extends AbstractController
{
    private const MAX_FEATURES = 12;
    private const MAX_SUGGESTIONS = 100;

    public function __construct(
        private readonly FeatureRepository $features,
        private readonly EntityManagerInterface $em,
        private readonly \App\Catalog\DomainTaxonomy $taxonomy,
    ) {
    }

    #[Route('/who', name: 'who_worked_on')]
    public function index(Request $request): Response
    {
        $refs = array_slice(array_values(array_unique(array_filter((array) $request->query->all('features'), 'is_string'))), 0, self::MAX_FEATURES);
        $mode = 'all' === $request->query->getString('mode') ? 'all' : 'any';
        $q = trim($request->query->getString('q'));

        /** @var Feature[] $selected */
        $selected = [];
        foreach ($refs as $ref) {
            if (null !== $f = $this->features->findOneByRef($ref)) {
                $selected[] = $f->getRepresentative();
            }
        }
        $selected = array_values(array_unique($selected, SORT_REGULAR));

        // or a whole functional domain ("stock", "stock/lots"): every feature filed under it
        $domain = trim($request->query->getString('domain'), '/');
        if ('' !== $domain && !$this->taxonomy->has($domain)) {
            $domain = '';
        }

        // each picked feature = its class: the representative and its formulations
        $setOf = []; // feature id => list of selected indexes
        foreach ($selected as $i => $rep) {
            foreach ([$rep, ...$this->features->members($rep)] as $f) {
                $setOf[$f->getId()][] = $i;
            }
        }
        if ('' !== $domain) {
            $selected = [];
            $setOf = [];
            foreach ($this->em->getConnection()->fetchFirstColumn('SELECT id FROM feature WHERE domain = :d OR domain LIKE :sub', ['d' => $domain, 'sub' => $domain.'/%']) as $id) {
                $setOf[(int) $id] = [0];
            }
        }

        $modules = $items = $editors = $people = [];
        if ([] !== $setOf) {
            $ids = array_keys($setOf);
            // modules
            $coverages = $this->em->createQueryBuilder()->select('c', 'm', 'f', 'e')
                ->from(Coverage::class, 'c')->join('c.module', 'm')->join('c.feature', 'f')->leftJoin('m.editor', 'e')
                ->where('f.id IN (:ids)')->setParameter('ids', $ids)->getQuery()->getResult();
            foreach ($coverages as $c) {
                $m = $c->getModule();
                $row = $modules[$m->getId()] ?? ['module' => $m, 'covered' => [], 'degrees' => []];
                foreach ($setOf[$c->getFeature()->getId()] as $i) {
                    $row['covered'][$i] = true;
                    $row['degrees'][$i] = $c->getDegree()->label();
                }
                $modules[$m->getId()] = $row;
            }
            // core PRs / issues
            $links = $this->em->createQueryBuilder()->select('l', 'p', 'f')
                ->from(FeatureCoreLink::class, 'l')->join('l.item', 'p')->join('l.feature', 'f')
                ->where('f.id IN (:ids)')->setParameter('ids', $ids)->getQuery()->getResult();
            foreach ($links as $l) {
                $p = $l->getItem();
                $row = $items[$p->getId()] ?? ['item' => $p, 'covered' => []];
                foreach ($setOf[$l->getFeature()->getId()] as $i) {
                    $row['covered'][$i] = true;
                }
                $items[$p->getId()] = $row;
            }
            $need = 'all' === $mode && '' === $domain ? count($selected) : 1;
            $modules = array_filter($modules, static fn ($r) => count($r['covered']) >= $need);
            $items = array_filter($items, static fn ($r) => count($r['covered']) >= $need);
            uasort($modules, static fn ($a, $b) => [count($b['covered']), $a['module']->getName()] <=> [count($a['covered']), $b['module']->getName()]);
            uasort($items, static fn ($a, $b) => [count($b['covered']), $b['item']->getThumbsUp(), $b['item']->getCreatedAt()] <=> [count($a['covered']), $a['item']->getThumbsUp(), $a['item']->getCreatedAt()]);

            // editors of the modules
            foreach ($modules as $r) {
                $e = $r['module']->getEditor();
                $key = null !== $e ? 'e'.$e->getId() : 'n'.mb_strtolower((string) $r['module']->getEditorName());
                $row = $editors[$key] ?? ['editor' => $e, 'name' => $e?->getName() ?? strip_tags((string) $r['module']->getEditorName()), 'modules' => [], 'covered' => []];
                $row['modules'][] = $r['module'];
                $row['covered'] += $r['covered'];
                $editors[$key] = $row;
            }
            uasort($editors, static fn ($a, $b) => [count($b['covered']), count($b['modules'])] <=> [count($a['covered']), count($a['modules'])]);

            // people: committers of the modules, authors of the core items
            $moduleIds = array_keys($modules);
            if ([] !== $moduleIds) {
                $contribs = $this->em->createQueryBuilder()->select('c', 'pe', 'm')->from(ModuleContribution::class, 'c')
                    ->join('c.person', 'pe')->join('c.module', 'm')->where('m.id IN (:m)')->setParameter('m', $moduleIds)->getQuery()->getResult();
                foreach ($contribs as $c) {
                    $pid = $c->getPerson()->getId();
                    $row = $people[$pid] ?? ['person' => $c->getPerson(), 'commits' => 0, 'modules' => [], 'items' => [], 'covered' => []];
                    $row['commits'] += $c->getCommits();
                    $row['modules'][$c->getModule()->getId()] = $c->getModule();
                    $row['covered'] += $modules[$c->getModule()->getId()]['covered'];
                    $people[$pid] = $row;
                }
            }
            $logins = array_values(array_unique(array_filter(array_map(static fn ($r) => $r['item']->getAuthorLogin(), $items))));
            $byLogin = [];
            foreach ([] === $logins ? [] : $this->em->getRepository(Person::class)->findBy(['login' => $logins]) as $p) {
                $byLogin[$p->getLogin()] = $p;
            }
            foreach ($items as $r) {
                $p = $byLogin[mb_strtolower((string) $r['item']->getAuthorLogin())] ?? null;
                if (null === $p) {
                    continue;
                }
                $row = $people[$p->getId()] ?? ['person' => $p, 'commits' => 0, 'modules' => [], 'items' => [], 'covered' => []];
                $row['items'][] = $r['item'];
                $row['covered'] += $r['covered'];
                $people[$p->getId()] = $row;
            }
            uasort($people, static fn ($a, $b) => [count($b['covered']), count($b['items']) + count($b['modules']), $b['commits']] <=> [count($a['covered']), count($a['items']) + count($a['modules']), $a['commits']]);
        }

        if ('csv' === $request->query->getString('format') && [] !== $selected) {
            return $this->csv($selected, $editors, $people);
        }

        $suggestions = '' === $q ? [] : $this->features->createQueryBuilder('f')
            ->where('LOWER(f.labelFr) LIKE :q OR LOWER(f.labelEn) LIKE :q')->andWhere('f.canonical IS NULL')
            ->setParameter('q', '%'.mb_strtolower($q).'%')
            ->addSelect('(SELECT COUNT(x.id) FROM App\Entity\Feature x WHERE x.canonical = f) AS HIDDEN nmembers')
            ->orderBy('nmembers', 'DESC')->addOrderBy('f.labelFr', 'ASC')->setMaxResults(self::MAX_SUGGESTIONS)->getQuery()->getResult();

        return $this->render('who/index.html.twig', [
            'selected' => '' !== $domain ? [['labelFr' => $this->taxonomy->label($domain)]] : $selected,
            'domain' => $domain,
            'refs' => array_map(static fn (Feature $f) => $f->getRef(), $selected),
            'mode' => $mode,
            'q' => $q,
            'suggestions' => $suggestions,
            'modules' => array_slice($modules, 0, 300, true),
            'moduleCount' => count($modules),
            'items' => array_slice($items, 0, 300, true),
            'itemCount' => count($items),
            'editors' => $editors,
            'people' => array_slice($people, 0, 300, true),
            'peopleCount' => count($people),
        ]);
    }

    private function csv(array $selected, array $editors, array $people): Response
    {
        $out = fopen('php://temp', 'w+');
        fputcsv($out, ['type', 'nom', 'site web', 'GitHub', 'fonctionnalités couvertes', 'modules', 'PR / tickets du cœur'], ';', '"', '');
        foreach ($editors as $r) {
            fputcsv($out, ['éditeur', $r['name'], $r['editor']?->getWebsite(), implode(' ', array_map(static fn ($o) => 'https://github.com/'.$o, $r['editor']?->getGithubOwners() ?? [])),
                implode(' | ', array_map(static fn ($i) => $selected[$i]->getLabelFr(), array_keys($r['covered']))), count($r['modules']), ''], ';', '"', '');
        }
        foreach ($people as $r) {
            fputcsv($out, ['intervenant', $r['person']->getName(), '', $r['person']->getGithubUrl(),
                implode(' | ', array_map(static fn ($i) => $selected[$i]->getLabelFr(), array_keys($r['covered']))), count($r['modules']), count($r['items'])], ';', '"', '');
        }
        rewind($out);

        return new Response((string) stream_get_contents($out), 200, [
            'Content-Type' => 'text/csv; charset=utf-8',
            'Content-Disposition' => 'attachment; filename="qui-a-travaille-sur.csv"',
        ]);
    }
}
