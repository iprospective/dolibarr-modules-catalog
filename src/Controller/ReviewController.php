<?php

namespace App\Controller;

use App\Entity\Editor;
use App\Entity\Module;
use App\Entity\Review;
use App\Entity\User;
use App\Quality\QualityScorer;
use App\Repository\EditorRepository;
use App\Repository\ModuleRepository;
use App\Repository\ReviewRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Reviews of modules and editors. Writing one is reserved to members (ROLE_MEMBER), never from a
 * shared account (several people behind it); one review per member and per target, which he can
 * change or remove; an administrator can remove any review (moderation).
 */
final class ReviewController extends AbstractController
{
    public function __construct(
        private readonly ReviewRepository $reviews,
        private readonly EntityManagerInterface $em,
        private readonly QualityScorer $scorer,
    ) {
    }

    public static function canReview(?User $user): bool
    {
        return null !== $user && !$user->isShared() && \in_array('ROLE_MEMBER', $user->getRoles(), true) || (null !== $user && !$user->isShared() && $user->isAdmin());
    }

    #[Route('/modules/{key}/avis', name: 'review_module', methods: ['POST'], requirements: ['key' => '[a-z0-9_-]+'])]
    public function module(string $key, Request $request, ModuleRepository $modules): Response
    {
        $module = $modules->findOneByKey($key) ?? throw $this->createNotFoundException();
        $this->save($module, $request);

        return $this->redirect($this->generateUrl('module_show', ['key' => $key]).'#avis');
    }

    #[Route('/editors/{slug}/avis', name: 'review_editor', methods: ['POST'], requirements: ['slug' => '[a-z0-9-]+'])]
    public function editor(string $slug, Request $request, EditorRepository $editors): Response
    {
        $editor = $editors->findOneBySlug($slug) ?? throw $this->createNotFoundException();
        $this->save($editor, $request);

        return $this->redirect($this->generateUrl('editor_show', ['slug' => $slug]).'#avis');
    }

    private function save(Module|Editor $target, Request $request): void
    {
        $user = $this->getUser();
        if (!$user instanceof User || !self::canReview($user)) {
            throw $this->createAccessDeniedException('Les avis sont réservés aux membres (pas aux comptes communs).');
        }
        if (!$this->isCsrfTokenValid('submit', $request->request->getString('_token'))) {
            $this->addFlash('error', 'Formulaire expiré, recommence.');

            return;
        }
        $review = $this->reviews->findOneFor($user, $target);
        if ('delete' === $request->request->getString('action')) {
            $id = $request->request->getInt('review');
            $victim = $id > 0 && $user->isAdmin() ? $this->reviews->find($id) : $review; // admins moderate any review
            if (null !== $victim && ($victim->getModule() === $target || $victim->getEditor() === $target)) {
                $this->em->remove($victim);
                $this->em->flush();
                $this->addFlash('success', $victim === $review ? 'Ton avis est retiré.' : 'Avis retiré (modération).');
            }
        } else {
            $rating = $request->request->getInt('rating');
            if ($rating < 1 || $rating > 5) {
                $this->addFlash('error', 'Choisis une note de 1 à 5 étoiles.');

                return;
            }
            if (null === $review) {
                $review = $target instanceof Module ? Review::ofModule($user, $target) : Review::ofEditor($user, $target);
                $this->em->persist($review);
            }
            $review->update($rating, $request->request->all('criteria'), $request->request->getString('comment'), $request->request->getString('version'));
            $this->em->flush();
            $this->addFlash('success', 'Merci, ton avis est enregistré.');
        }
        // the score of the module, or of every module of the editor
        $modules = $target instanceof Module ? [$target] : $this->em->getRepository(Module::class)->findBy(['editor' => $target, 'core' => false]);
        foreach ($modules as $m) {
            $this->scorer->refresh($m);
        }
        $this->em->flush();
    }
}
