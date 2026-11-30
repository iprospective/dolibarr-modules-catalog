<?php

namespace App\Twig;

use App\Entity\Person;
use Doctrine\DBAL\Connection;
use Twig\Extension\AbstractExtension;
use Twig\TwigFilter;
use Twig\TwigFunction;

/**
 * The addresses that signed the commits of a person (RM4009), never shown in full:
 * « jdupont@example.org » → « jd*****@ex*****.org ».
 */
final class EmailExtension extends AbstractExtension
{
    public function __construct(private readonly Connection $db)
    {
    }

    public function getFilters(): array
    {
        return [new TwigFilter('mask_email', self::mask(...))];
    }

    public function getFunctions(): array
    {
        return [new TwigFunction('commit_emails', $this->emails(...))];
    }

    public static function mask(string $email): string
    {
        $at = strrpos($email, '@');
        if (false === $at) {
            return self::hide($email);
        }
        $domain = substr($email, $at + 1);
        $dot = strrpos($domain, '.');

        return self::hide(substr($email, 0, $at)).'@'.(false === $dot ? self::hide($domain) : self::hide(substr($domain, 0, $dot)).substr($domain, $dot));
    }

    /** The first two characters, the rest as stars (at least 3, at most 8). */
    private static function hide(string $s): string
    {
        $len = mb_strlen($s);

        return mb_substr($s, 0, min(2, max(1, $len - 1))).str_repeat('*', max(3, min(8, $len - 2)));
    }

    /** @return list<array{email: string, commits: int, first_at: ?string, last_at: ?string, core: int}> the addresses of the person and of its accounts */
    public function emails(Person $person): array
    {
        return $this->db->fetchAllAssociative(
            "SELECT e.email, e.commits, e.first_at, e.last_at, COALESCE((SELECT SUM(m.commits) FROM person_email_month m WHERE m.email_id = e.id AND m.scope = '@core'), 0) AS core
             FROM person_email e JOIN person p ON p.id = e.person_id WHERE p.id = ? OR p.owner_id = ? ORDER BY e.commits DESC",
            [$person->getId(), $person->getId()]
        );
    }
}
