<?php

namespace App\Security;

use App\Entity\User;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Exception\CustomUserMessageAccountStatusException;
use Symfony\Component\Security\Core\User\UserCheckerInterface;
use Symfony\Component\Security\Core\User\UserInterface;

/** Only active accounts log in: a sign-up waits for its e-mail link, then for an administrator. */
final class UserChecker implements UserCheckerInterface
{
    public function checkPreAuth(UserInterface $user, ?TokenInterface $token = null): void
    {
        if (!$user instanceof User) {
            return;
        }
        match ($user->getStatus()) {
            User::STATUS_UNVERIFIED => throw new CustomUserMessageAccountStatusException('Adresse e-mail pas encore confirmée : clique sur le lien reçu par e-mail.'),
            User::STATUS_PENDING => throw new CustomUserMessageAccountStatusException('Compte en attente d\'activation par un administrateur.'),
            User::STATUS_DISABLED => throw new CustomUserMessageAccountStatusException('Compte désactivé.'),
            default => null,
        };
    }

    public function checkPostAuth(UserInterface $user, ?TokenInterface $token = null): void
    {
    }
}
