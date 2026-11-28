<?php

namespace App\Controller;

use App\Account\Preferences;
use App\Entity\User;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/** The settings of the connected account: name, panels of the dashboard, Gravatar. */
final class AccountController extends AbstractController
{
    #[Route('/compte', name: 'account_settings', methods: ['GET', 'POST'])]
    public function settings(Request $request, EntityManagerInterface $em): Response
    {
        /** @var User $user */
        $user = $this->getUser();
        if ($request->isMethod('POST')) {
            if ($user->isShared()) {
                $this->addFlash('error', 'Compte commun : ses réglages ne se changent pas.');

                return $this->redirectToRoute('account_settings');
            }
            if (!$this->isCsrfTokenValid('submit', $request->request->getString('_token'))) {
                $this->addFlash('error', 'Formulaire expiré, recommence.');

                return $this->redirectToRoute('account_settings');
            }
            $name = trim($request->request->getString('display_name'));
            if ('' !== $name) {
                $user->setDisplayName(mb_substr($name, 0, 100));
            }
            Preferences::save($user, array_map('strval', $request->request->all('panels')), $request->request->getBoolean('gravatar'));
            $em->flush();
            $this->addFlash('success', 'Réglages enregistrés.');

            return $this->redirectToRoute('account_settings');
        }

        return $this->render('account/settings.html.twig', [
            'panels' => Preferences::PANELS,
            'shown' => Preferences::panels($user),
            'gravatar' => Preferences::gravatar($user),
        ]);
    }
}
