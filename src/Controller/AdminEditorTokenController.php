<?php

namespace App\Controller;

use App\Entity\EditorApiToken;
use App\Repository\EditorRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/** API tokens of the editors (statistics of their modules): created and revoked by an administrator. */
#[IsGranted('ROLE_ADMIN')]
final class AdminEditorTokenController extends AbstractController
{
    #[Route('/admin/editors/{slug}/jetons', name: 'admin_editor_token_new', methods: ['POST'], requirements: ['slug' => '[a-z0-9-]+'])]
    public function new(string $slug, Request $request, EditorRepository $editors, EntityManagerInterface $em): Response
    {
        $editor = $editors->findOneBySlug($slug) ?? throw $this->createNotFoundException();
        if ($this->isCsrfTokenValid('submit', $request->request->getString('_token'))) {
            [$token, $clear] = EditorApiToken::issue($editor, $request->request->getString('label'), $request->request->getString('visibility'), $this->getUser()->getUserIdentifier());
            $em->persist($token);
            $em->flush();
            $this->addFlash('api_token', $clear); // shown once, on the editor page
        }

        return $this->redirectToRoute('editor_show', ['slug' => $slug]);
    }

    #[Route('/admin/editors/{slug}/jetons/{id}/revoquer', name: 'admin_editor_token_revoke', methods: ['POST'], requirements: ['slug' => '[a-z0-9-]+', 'id' => '\d+'])]
    public function revoke(string $slug, int $id, Request $request, EntityManagerInterface $em): Response
    {
        $token = $em->find(EditorApiToken::class, $id);
        if (null !== $token && $token->getEditor()->getSlug() === $slug && $this->isCsrfTokenValid('submit', $request->request->getString('_token'))) {
            $token->revoke();
            $em->flush();
            $this->addFlash('success', 'Jeton révoqué.');
        }

        return $this->redirectToRoute('editor_show', ['slug' => $slug]);
    }
}
