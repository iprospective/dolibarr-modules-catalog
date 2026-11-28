<?php

namespace App\Twig;

use App\Account\Preferences;
use App\Entity\User;
use Twig\Extension\AbstractExtension;
use Twig\TwigFunction;

/**
 * avatar_url(user, size): the Gravatar of an account (https://gravatar.com, from the SHA-256 of its
 * e-mail: the address itself is never sent; "mp" silhouette when none). Turned off on the account
 * page: a local silhouette, and no request at all to gravatar.com.
 */
final class AvatarExtension extends AbstractExtension
{
    private const SILHOUETTE = 'data:image/svg+xml,'
        .'%3Csvg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 32 32"%3E%3Crect width="32" height="32" fill="%23c9d3df"/%3E'
        .'%3Ccircle cx="16" cy="12" r="6" fill="%23fff"/%3E%3Cpath d="M5 30c1-7 6-10 11-10s10 3 11 10z" fill="%23fff"/%3E%3C/svg%3E';

    public function getFunctions(): array
    {
        return [new TwigFunction('avatar_url', $this->avatarUrl(...))];
    }

    public function avatarUrl(User $user, int $size = 32): string
    {
        if (!Preferences::gravatar($user)) {
            return self::SILHOUETTE;
        }

        return sprintf('https://gravatar.com/avatar/%s?s=%d&d=mp', hash('sha256', mb_strtolower(trim($user->getEmail()))), $size * 2);
    }
}
