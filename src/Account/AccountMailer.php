<?php

namespace App\Account;

use App\Entity\User;
use App\Repository\UserRepository;
use Symfony\Bridge\Twig\Mime\TemplatedEmail;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\UriSigner;
use Symfony\Component\Mailer\MailerInterface;
use Symfony\Component\Mime\Address;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

/** The e-mails of the accounts: link to confirm an address, notice to the administrators, activation. */
final class AccountMailer
{
    public function __construct(
        private readonly MailerInterface $mailer,
        private readonly UrlGeneratorInterface $urls,
        private readonly UriSigner $signer,
        private readonly AppSettings $settings,
        private readonly UserRepository $users,
        #[Autowire('%env(MAILER_FROM)%')]
        private readonly string $from,
    ) {
    }

    /** The signed link confirming the address: valid verification_hours, bound to the account and its address. */
    public function verificationUrl(User $user): string
    {
        $url = $this->urls->generate('register_confirm', ['u' => $user->getId(), 'h' => self::emailHash($user)], UrlGeneratorInterface::ABSOLUTE_URL);

        return $this->signer->sign($url, new \DateInterval('PT'.(int) $this->settings->get('verification_hours').'H'));
    }

    public static function emailHash(User $user): string
    {
        return substr(hash('sha256', $user->getEmail()), 0, 16);
    }

    public function sendVerification(User $user): void
    {
        $this->send($user, 'Confirme ton adresse — Catalogue des modules Dolibarr', 'email/verify.html.twig', [
            'url' => $this->verificationUrl($user),
            'hours' => $this->settings->get('verification_hours'),
        ]);
    }

    /**
     * Link to choose a new password: valid one hour, and only once — it carries a fingerprint of
     * the current password hash, which changes with the new password.
     */
    public function passwordUrl(User $user): string
    {
        $url = $this->urls->generate('password_new', ['u' => $user->getId(), 'h' => self::passwordHash($user)], UrlGeneratorInterface::ABSOLUTE_URL);

        return $this->signer->sign($url, new \DateInterval('PT1H'));
    }

    public static function passwordHash(User $user): string
    {
        return substr(hash('sha256', $user->getEmail().'|'.$user->getPassword()), 0, 24);
    }

    public function sendPasswordLink(User $user): void
    {
        $this->send($user, 'Changer ton mot de passe — Catalogue des modules Dolibarr', 'email/password.html.twig', ['url' => $this->passwordUrl($user)]);
    }

    public function sendPasswordChanged(User $user): void
    {
        $this->send($user, 'Ton mot de passe a été changé — Catalogue des modules Dolibarr', 'email/password_changed.html.twig', [
            'url' => $this->urls->generate('app_login', [], UrlGeneratorInterface::ABSOLUTE_URL),
        ]);
    }

    public function sendActivated(User $user): void
    {
        $this->send($user, 'Ton compte est activé — Catalogue des modules Dolibarr', 'email/activated.html.twig', [
            'url' => $this->urls->generate('app_login', [], UrlGeneratorInterface::ABSOLUTE_URL),
        ]);
    }

    /** To every active administrator: an account waits for its activation. */
    public function notifyAdmins(User $user): void
    {
        if (!$this->settings->get('notify_admins')) {
            return;
        }
        foreach ($this->users->findBy(['status' => User::STATUS_ACTIVE]) as $admin) {
            if ($admin->isAdmin()) {
                $this->send($admin, 'Compte à activer : '.$user->getDisplayName(), 'email/admin_pending.html.twig', [
                    'account' => $user,
                    'url' => $this->urls->generate('admin_users', ['status' => User::STATUS_PENDING], UrlGeneratorInterface::ABSOLUTE_URL),
                ]);
            }
        }
    }

    private function send(User $to, string $subject, string $template, array $context): void
    {
        $this->mailer->send((new TemplatedEmail())
            ->from(new Address($this->from, 'Catalogue des modules Dolibarr'))
            ->to(new Address($to->getEmail(), $to->getDisplayName()))
            ->subject($subject)
            ->htmlTemplate($template)
            ->context(['user' => $to] + $context));
    }
}
