<?php

namespace App\Controller;

use App\Account\AccountMailer;
use App\Entity\User;
use App\Repository\UserRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\UriSigner;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Password change, always through a link sent by e-mail (from the account page, or "forgotten
 * password" on the login page): the mailbox proves the identity. Never for a shared account, nor
 * for an administrator (bin/console app:user:create <email> --ask-password only). The same answer
 * is given whatever the address (no account enumeration).
 */
final class PasswordController extends AbstractController
{
    public function __construct(
        private readonly AccountMailer $mailer,
        #[Autowire(service: 'limiter.password_reset')] private readonly RateLimiterFactoryInterface $limiter,
    ) {
    }

    #[Route('/compte/mot-de-passe', name: 'password_request_self', methods: ['POST'])]
    public function requestSelf(Request $request): Response
    {
        /** @var User $user */
        $user = $this->getUser();
        if (!$this->isCsrfTokenValid('submit', $request->request->getString('_token'))) {
            $this->addFlash('error', 'Formulaire expiré, recommence.');
        } elseif (!$user->canResetPasswordByEmail()) {
            $this->addFlash('error', $user->isShared() ? 'Compte commun : son mot de passe ne se change pas depuis le site.' : 'Administrateur : le mot de passe se change en ligne de commande (app:user:create --ask-password).');
        } elseif ($this->limiter->create('u'.$user->getId())->consume()->isAccepted()) {
            $this->mailer->sendPasswordLink($user);
            $this->addFlash('success', 'Un lien pour changer ton mot de passe vient de partir à '.$user->getEmail().' (valable une heure).');
        } else {
            $this->addFlash('error', 'Trop de demandes : réessaie dans une heure.');
        }

        return $this->redirectToRoute('account_settings');
    }

    #[Route('/mot-de-passe-oublie', name: 'password_forgotten', methods: ['GET', 'POST'])]
    public function forgotten(Request $request, UserRepository $users): Response
    {
        if ($request->isMethod('POST')) {
            if (!$this->isCsrfTokenValid('submit', $request->request->getString('_token'))) {
                $this->addFlash('error', 'Formulaire expiré, recommence.');

                return $this->redirectToRoute('password_forgotten');
            }
            $email = mb_strtolower(trim($request->request->getString('email')));
            $user = $users->findOneBy(['email' => $email]);
            if (null !== $user && $user->canResetPasswordByEmail() && $this->limiter->create($request->getClientIp() ?? 'unknown')->consume()->isAccepted()) {
                $this->mailer->sendPasswordLink($user);
            }

            return $this->render('password/sent.html.twig');
        }

        return $this->render('password/forgotten.html.twig');
    }

    #[Route('/mot-de-passe/nouveau', name: 'password_new', methods: ['GET', 'POST'])]
    public function choose(Request $request, UriSigner $signer, UserRepository $users, UserPasswordHasherInterface $hasher, EntityManagerInterface $em): Response
    {
        $user = $users->find($request->query->getInt('u'));
        if (!$signer->checkRequest($request) || null === $user || !$user->canResetPasswordByEmail()
            || !hash_equals(AccountMailer::passwordHash($user), $request->query->getString('h'))) {
            return $this->render('password/invalid.html.twig', [], new Response('', Response::HTTP_BAD_REQUEST));
        }
        $errors = [];
        if ($request->isMethod('POST')) {
            $password = $request->request->getString('password');
            if (!$this->isCsrfTokenValid('submit', $request->request->getString('_token'))) {
                $errors[] = 'Formulaire expiré, recommence.';
            } elseif (mb_strlen($password) < RegistrationController::MIN_PASSWORD) {
                $errors[] = sprintf('Le mot de passe doit faire au moins %d caractères.', RegistrationController::MIN_PASSWORD);
            } elseif ($password !== $request->request->getString('password_repeat')) {
                $errors[] = 'Les deux mots de passe diffèrent.';
            } else {
                $user->setPassword($hasher->hashPassword($user, $password)); // the link is now spent
                $em->flush();
                $this->mailer->sendPasswordChanged($user);
                $this->addFlash('success', 'Mot de passe changé : connecte-toi avec le nouveau.');

                return $this->redirectToRoute('app_login');
            }
        }

        return $this->render('password/choose.html.twig', ['errors' => $errors, 'min' => RegistrationController::MIN_PASSWORD, 'account' => $user]);
    }
}
