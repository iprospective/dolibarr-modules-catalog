<?php

namespace App\Controller;

use App\Catalog\TestModuleDetector;
use App\Entity\Editor;
use App\Entity\Module;
use App\Entity\Person;
use App\Entity\StatusDecision;
use App\Entity\User;
use App\Quality\Activity;
use App\Quality\LifecycleResolver;
use App\Quality\QualityScorer;
use App\Repository\ModuleRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * Decisions of an administrator: test / template module or a real one; lifecycle of a module
 * (replaced by…, integrated into the core…); activity of an editor or a contributor (RM3941).
 * Every decision is kept by key in StatusDecision, so that it survives the reloads of the
 * catalogue; "auto" removes it and gives the computed status back.
 */
#[IsGranted('ROLE_ADMIN')]
final class AdminModuleController extends AbstractController
{
    public function __construct(private readonly EntityManagerInterface $em)
    {
    }

    #[Route('/admin/modules/{key}/test', name: 'admin_module_test', methods: ['POST'], requirements: ['key' => '[a-z0-9_-]+'])]
    public function test(string $key, Request $request, ModuleRepository $modules, TestModuleDetector $detector): Response
    {
        $module = $modules->findOneByKey($key) ?? throw $this->createNotFoundException();
        if ($this->isCsrfTokenValid('submit', $request->request->getString('_token')) && !$module->isCore()) {
            $verdict = $request->request->getString('verdict');
            match ($verdict) {
                'test' => $module->setTestFlag('admin:test'),
                'real' => $module->setTestFlag('admin:real'),
                'auto' => $module->setTestFlag(null !== ($rule = $detector->detect($module)) ? 'auto:'.$rule : null),
                default => null,
            };
            if (\in_array($verdict, ['test', 'real', 'auto'], true)) {
                $this->record(StatusDecision::MODULE, $key, 'test', 'auto' === $verdict ? null : $verdict);
            }
            $this->em->flush();
            $this->addFlash('success', $module->isTest() ? 'Classé comme module de test : il n\'est plus compté.' : 'Classé comme vrai module.');
        }

        return $this->redirectToRoute('module_show', ['key' => $key]);
    }

    /** The families of repositories waiting for a reference (D092): the original stale or unreadable, forks active. */
    #[Route('/admin/familles', name: 'admin_families', methods: ['GET'])]
    public function families(\App\Repo\DoliModsIndex $index): Response
    {
        return $this->render('admin/families.html.twig', ['families' => $index->familiesToDecide(), 'built' => is_file($index->familiesFile()) ? filemtime($index->familiesFile()) : null]);
    }

    /** Accepts the suggested fork of one family, or of all those listed (D092, 28/12). */
    #[Route('/admin/familles/valider', name: 'admin_families_accept', methods: ['POST'])]
    public function acceptSuggestions(Request $request, \App\Repo\DoliModsIndex $index, ModuleRepository $modules, \App\Repo\ForkFamily $family): Response
    {
        if (!$this->isCsrfTokenValid('submit', $request->request->getString('_token'))) {
            return $this->redirectToRoute('admin_families');
        }
        $only = $request->request->getString('key');
        $done = [];
        foreach ($index->familiesToDecide() as $f) {
            if ('' !== $only && $f['key'] !== $only) {
                continue;
            }
            $module = $modules->findOneByKey($f['key']);
            $current = null !== $module ? $family->of($module) : null;
            // the suggestion still stands: the family has no reference, and the fork is still one of its repositories
            if (null === $current || null !== $current['reference'] || !isset($current['repos'][$f['suggestion']['url']])) {
                continue;
            }
            $this->record(StatusDecision::MODULE, $f['key'], \App\Repo\ForkFamily::FIELD, 'repository', 'suggestion acceptée', $f['suggestion']['url']);
            $done[] = $f['key'];
        }
        $this->em->flush();
        $this->addFlash('success', [] === $done ? 'Aucune suggestion à valider.' : sprintf('Référence validée pour %d famille(s) : %s. Elles entreront dans l\'index à sa prochaine génération.', \count($done), implode(', ', $done)));

        return $this->redirectToRoute('admin_families');
    }

    /** The repository of its family the module follows (D092): one of its repositories, or « auto ». */
    #[Route('/admin/modules/{key}/reference', name: 'admin_module_reference', methods: ['POST'], requirements: ['key' => '[a-z0-9_-]+'])]
    public function reference(string $key, Request $request, ModuleRepository $modules, \App\Repo\ForkFamily $family): Response
    {
        $module = $modules->findOneByKey($key) ?? throw $this->createNotFoundException();
        if (!$this->isCsrfTokenValid('submit', $request->request->getString('_token')) || $module->isCore()) {
            return $this->redirectToRoute('module_show', ['key' => $key]);
        }
        $url = $request->request->getString('reference');
        if ('auto' !== $url && !isset($family->of($module)['repos'][$url])) {
            return $this->redirectToRoute('module_show', ['key' => $key, '_fragment' => 'sources']);
        }
        $this->record(StatusDecision::MODULE, $key, \App\Repo\ForkFamily::FIELD, 'auto' === $url ? null : 'repository', $request->request->getString('note'), 'auto' === $url ? null : $url);
        $this->em->flush();
        $this->addFlash('success', 'auto' === $url ? 'Référence suivie : calculée automatiquement.' : 'Référence suivie : '.$url.'.');

        return $this->redirectToRoute('module_show', ['key' => $key, '_fragment' => 'sources']);
    }

    #[Route('/admin/modules/{key}/cycle-de-vie', name: 'admin_module_lifecycle', methods: ['POST'], requirements: ['key' => '[a-z0-9_-]+'])]
    public function lifecycle(string $key, Request $request, ModuleRepository $modules, LifecycleResolver $resolver, QualityScorer $scorer): Response
    {
        $module = $modules->findOneByKey($key) ?? throw $this->createNotFoundException();
        if (!$this->isCsrfTokenValid('submit', $request->request->getString('_token')) || $module->isCore()) {
            return $this->redirectToRoute('module_show', ['key' => $key]);
        }
        $value = $request->request->getString('lifecycle');
        $successor = null;
        if (Activity::REPLACED === $value) {
            $ref = trim($request->request->getString('replaced_by'));
            // a module key, or the URL of its page
            $ref = (string) preg_replace('#^.*/modules/([a-z0-9_-]+).*$#', '$1', mb_strtolower($ref));
            $successor = '' !== $ref ? $modules->findOneByKey($ref) : null;
            if (null === $successor || $successor === $module) {
                $this->addFlash('error', 'Module de remplacement introuvable : indiquez sa clé (ou l\'adresse de sa fiche).');

                return $this->redirectToRoute('module_show', ['key' => $key, '_fragment' => 'cycle-de-vie']);
            }
        }
        if ('auto' !== $value && !\in_array($value, Activity::MODULE_DECIDABLE, true)) {
            return $this->redirectToRoute('module_show', ['key' => $key]);
        }
        $decision = $this->record(StatusDecision::MODULE, $key, 'lifecycle', 'auto' === $value ? null : $value, $request->request->getString('note'), $successor?->getModuleKey());
        $resolver->apply($module, $decision, $successor);
        $scorer->refresh($module);
        $this->em->flush();
        $this->addFlash('success', sprintf('Cycle de vie : %s%s.', Activity::moduleLabel($module->getLifecycle()), 'auto' === $value ? ' (calculé)' : ''));

        return $this->redirectToRoute('module_show', ['key' => $key, '_fragment' => 'cycle-de-vie']);
    }

    #[Route('/admin/editors/{slug}/activite', name: 'admin_editor_activity', methods: ['POST'], requirements: ['slug' => '[a-z0-9-]+'])]
    public function editorActivity(string $slug, Request $request): Response
    {
        $editor = $this->em->getRepository(Editor::class)->findOneBy(['slug' => $slug]) ?? throw $this->createNotFoundException();
        $this->actor($editor, StatusDecision::EDITOR, $slug, $request);

        return $this->redirectToRoute('editor_show', ['slug' => $slug]);
    }

    /**
     * RM3995: an administrator says whether a GitHub account is a member of the editor (member=1), is
     * not (member=0, a member found by mistake), or gives the word back to the catalogue (member=auto).
     */
    #[Route('/admin/editors/{slug}/membres', name: 'admin_editor_member', methods: ['POST'], requirements: ['slug' => '[a-z0-9-]+'])]
    public function editorMember(string $slug, Request $request, \App\Editor\EditorMembers $members): Response
    {
        $editor = $this->em->getRepository(Editor::class)->findOneBy(['slug' => $slug]) ?? throw $this->createNotFoundException();
        if (!$this->isCsrfTokenValid('submit', $request->request->getString('_token'))) {
            throw $this->createAccessDeniedException();
        }
        $login = \App\Editor\EditorMembers::login($request->request->getString('login'));
        if (null === $login) {
            $this->addFlash('error', 'Compte GitHub invalide : indiquez son identifiant ou l\'adresse de son profil.');
        } else {
            $member = match ($request->request->getString('member')) {
                '1' => true,
                '0' => false,
                default => null,
            };
            $user = $this->getUser();
            $members->decide($editor, $login, $member, $user instanceof \App\Entity\User ? $user : null);
            $this->em->flush();
            $this->addFlash('success', match ($member) {
                true => sprintf('@%s est déclaré membre de l\'éditeur.', $login),
                false => sprintf('@%s n\'est pas membre de l\'éditeur.', $login),
                null => sprintf('@%s : le catalogue décide à nouveau.', $login),
            });
        }

        return $this->redirectToRoute('editor_show', ['slug' => $slug, '_fragment' => 'membres']);
    }

    #[Route('/admin/people/{id}/activite', name: 'admin_person_activity', methods: ['POST'], requirements: ['id' => '\d+'])]
    public function personActivity(int $id, Request $request): Response
    {
        $person = $this->em->getRepository(Person::class)->find($id) ?? throw $this->createNotFoundException();
        $this->actor($person, StatusDecision::PERSON, StatusDecision::personKey($person), $request);

        return $this->redirectToRoute('person_show', ['id' => $id]);
    }

    /**
     * RM3976: an administrator ties accounts as he sees fit — this person (and its accounts) becomes an
     * account of another person, or an account leaves its person. Decisions kept (person_link), never
     * deleted: undone.
     */
    #[Route('/admin/people/{id}/rattacher', name: 'admin_person_link', methods: ['POST'], requirements: ['id' => '\d+'])]
    public function personLink(int $id, Request $request, \App\Quality\ScoreRecalculator $recalculator): Response
    {
        $repo = $this->em->getRepository(Person::class);
        $person = $repo->find($id) ?? throw $this->createNotFoundException();
        if (!$this->isCsrfTokenValid('person-link', $request->request->getString('_token'))) {
            $this->addFlash('error', 'Formulaire expiré, recommence.');

            return $this->redirectToRoute('person_show', ['id' => $id]);
        }
        $user = $this->getUser() instanceof \App\Entity\User ? $this->getUser() : null;
        $note = trim($request->request->getString('note')) ?: null;
        $back = $id;
        if ('' !== ($accountId = $request->request->getString('detach'))) {
            // an account leaves its person
            $account = $repo->find((int) $accountId) ?? throw $this->createNotFoundException();
            $this->em->persist(new \App\Entity\PersonLink($account->getAccountKey(), null, \App\Entity\PersonLink::ADMIN, $user, $note ?? 'détaché par un administrateur'));
            $this->addFlash('success', sprintf('« %s » est détaché : c\'est de nouveau une personne à part.', $account->getLabel()));
        } else {
            // this person goes to another one, given by its GitHub login, its page or its number
            $target = trim($request->request->getString('owner'));
            $owner = preg_match('#(?:/people/)?(\d+)/?$#', $target, $m) ? $repo->find((int) $m[1]) : $repo->findOneBy(['login' => mb_strtolower(ltrim($target, '@'))]);
            $owner = $owner?->getPerson();
            if (null === $owner || $owner->getId() === $person->getId()) {
                $this->addFlash('error', 'Personne introuvable : donne son login GitHub, l\'adresse de sa page ou son numéro.');

                return $this->redirectToRoute('person_show', ['id' => $id]);
            }
            $this->em->persist(new \App\Entity\PersonLink($person->getAccountKey(), $owner->getAccountKey(), \App\Entity\PersonLink::ADMIN, $user, $note ?? 'rattaché par un administrateur'));
            $this->addFlash('success', sprintf('« %s » et ses comptes sont rattachés à %s.', $person->getLabel(), $owner->getLabel()));
            $back = $owner->getId();
        }
        $this->em->flush();
        $recalculator->resum(); // the accounts to their person, then the scores of the people

        return $this->redirectToRoute('person_show', ['id' => $back, '_fragment' => 'comptes']);
    }

    private function actor(Editor|Person $actor, string $type, string $key, Request $request): void
    {
        if (!$this->isCsrfTokenValid('submit', $request->request->getString('_token'))) {
            return;
        }
        $value = $request->request->getString('activity');
        if ('auto' !== $value && !\in_array($value, Activity::ACTOR_DECIDABLE, true)) {
            return;
        }
        $decision = $this->record($type, $key, 'activity', 'auto' === $value ? null : $value, $request->request->getString('note'));
        $last = $actor->getLastActivityAt();
        if (null !== $decision) {
            $actor->setActivity($decision->getValue(), $decision->getNote() ?? 'décision d\'un administrateur', true, $last);
        } else {
            $actor->setActivity(Activity::actor($last, new \DateTimeImmutable()), null !== $last ? 'dernier signe de vie : '.$last->format('Y-m-d') : 'aucune date connue', false, $last);
        }
        $this->em->flush();
        $this->addFlash('success', 'Activité : '.Activity::actorLabel($actor->getActivity()).('auto' === $value ? ' (calculée)' : '').'.');
    }

    /** Writes (or removes, when $value is null) the decision on a target. */
    private function record(string $type, string $key, string $field, ?string $value, ?string $note = null, ?string $related = null): ?StatusDecision
    {
        $repo = $this->em->getRepository(StatusDecision::class);
        $decision = $repo->findOneBy(['targetType' => $type, 'targetKey' => $key, 'field' => $field]);
        if (null === $value) {
            if (null !== $decision) {
                $this->em->remove($decision);
            }

            return null;
        }
        $by = $this->getUser() instanceof User ? $this->getUser()->getUserIdentifier() : 'admin';
        if (null === $decision) {
            $decision = new StatusDecision($type, $key, $field, $value, $by);
            $this->em->persist($decision);
        }

        return $decision->decide($value, $note, $related, $by);
    }
}
