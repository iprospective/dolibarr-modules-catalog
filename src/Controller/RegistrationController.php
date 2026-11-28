<?php

namespace App\Controller;

use App\Account\AccountMailer;
use App\Account\AppSettings;
use App\Account\DolibearCaptcha;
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
 * Self-service sign-up (when the administrators open it): the account is created unverified, the
 * link sent by e-mail confirms the address, then an administrator activates it (both steps can be
 * turned off in Administration › Configuration). New accounts join the limited group by default.
 * The same answer is given whether the address is already known or not (no account enumeration).
 */
final class RegistrationController extends AbstractController
{
    public const MIN_PASSWORD = 12;

    public function __construct(
        private readonly AppSettings $settings,
        private readonly AccountMailer $mailer,
        private readonly EntityManagerInterface $em,
    ) {
    }

    #[Route('/inscription', name: 'register', methods: ['GET', 'POST'])]
    public function register(
        Request $request,
        UserRepository $users,
        UserPasswordHasherInterface $hasher,
        #[Autowire(service: 'limiter.registration')] RateLimiterFactoryInterface $limiter,
        DolibearCaptcha $captcha,
    ): Response {
        if (null !== $this->getUser()) {
            return $this->redirectToRoute('home');
        }
        if (!$this->settings->get('registration_open')) {
            return $this->render('registration/closed.html.twig', [], new Response('', Response::HTTP_FORBIDDEN));
        }
        $data = ['email' => '', 'display_name' => ''];
        $errors = [];
        if ($request->isMethod('POST')) {
            $data = ['email' => mb_strtolower(trim($request->request->getString('email'))), 'display_name' => trim($request->request->getString('display_name'))];
            $password = $request->request->getString('password');
            if (!$this->isCsrfTokenValid('submit', $request->request->getString('_token'))) {
                $errors[] = 'Formulaire expiré, recommence.';
            }
            if ('' !== $request->request->getString('website')) {
                return $this->redirectToRoute('register_sent'); // honeypot: a robot filled the hidden field
            }
            if (!filter_var($data['email'], FILTER_VALIDATE_EMAIL) || mb_strlen($data['email']) > 180) {
                $errors[] = 'Adresse e-mail invalide.';
            } elseif (!$this->settings->acceptsEmail($data['email'])) {
                $errors[] = 'Les inscriptions sont réservées à certains domaines d\'e-mail.';
            }
            if ('' === $data['display_name'] || mb_strlen($data['display_name']) > 100) {
                $errors[] = 'Indique un nom (100 caractères au plus).';
            }
            if (mb_strlen($password) < self::MIN_PASSWORD) {
                $errors[] = sprintf('Le mot de passe doit faire au moins %d caractères.', self::MIN_PASSWORD);
            } elseif ($password !== $request->request->getString('password_repeat')) {
                $errors[] = 'Les deux mots de passe diffèrent.';
            }
            if (!$captcha->verify($request->getSession(), $request->request->getString('captcha'))) {
                $errors[] = 'Le Dolibear n\'a pas compté pareil : recompte (nouveau dessin).';
            }
            if ([] === $errors && !$limiter->create($request->getClientIp() ?? 'unknown')->consume()->isAccepted()) {
                $errors[] = 'Trop d\'inscriptions depuis ta connexion : réessaie dans une heure.';
            }
            if ([] === $errors) {
                $existing = $users->findOneBy(['email' => $data['email']]);
                if (null === $existing) {
                    $user = (new User($data['email'], $data['display_name']))->markRegistered()->setGroup((string) $this->settings->get('default_group'));
                    $user->setPassword($hasher->hashPassword($user, $password));
                    $user->setStatus(User::STATUS_UNVERIFIED);
                    $this->em->persist($user);
                    $this->em->flush();
                    if ($this->settings->get('email_verification')) {
                        $this->mailer->sendVerification($user);
                    } else {
                        $this->confirmed($user);
                    }
                } elseif (User::STATUS_UNVERIFIED === $existing->getStatus() && $this->settings->get('email_verification')) {
                    $this->mailer->sendVerification($existing); // signed up again: a new link
                }

                return $this->redirectToRoute('register_sent');
            }
        }

        return $this->render('registration/register.html.twig', ['data' => $data, 'errors' => $errors, 'min' => self::MIN_PASSWORD, 'captcha' => $captcha->generate($request->getSession())]);
    }

    #[Route('/inscription/envoyee', name: 'register_sent', methods: ['GET'])]
    public function sent(): Response
    {
        return $this->render('registration/sent.html.twig', ['verification' => $this->settings->get('email_verification'), 'approval' => $this->settings->get('admin_approval')]);
    }

    #[Route('/inscription/confirmer', name: 'register_confirm', methods: ['GET'])]
    public function confirm(Request $request, UriSigner $signer, UserRepository $users): Response
    {
        $user = $users->find($request->query->getInt('u'));
        if (!$signer->checkRequest($request) || null === $user || !hash_equals(AccountMailer::emailHash($user), $request->query->getString('h'))) {
            return $this->render('registration/confirmed.html.twig', ['state' => 'invalid'], new Response('', Response::HTTP_BAD_REQUEST));
        }
        if (User::STATUS_UNVERIFIED === $user->getStatus()) {
            $this->confirmed($user);
        }

        return $this->render('registration/confirmed.html.twig', ['state' => $user->getStatus()]);
    }

    /** The address is confirmed: active, or waiting for an administrator. */
    private function confirmed(User $user): void
    {
        $user->markEmailVerified();
        $user->setStatus($this->settings->get('admin_approval') ? User::STATUS_PENDING : User::STATUS_ACTIVE);
        $this->em->flush();
        if (User::STATUS_PENDING === $user->getStatus()) {
            $this->mailer->notifyAdmins($user);
        }
    }
}
