<?php

namespace App\Account;

use App\Entity\Setting;
use App\Entity\User;
use Doctrine\ORM\EntityManagerInterface;

/**
 * The settings of the tool (administration › Configuration), stored in the setting table; a
 * setting never saved takes its default value.
 */
final class AppSettings
{
    /** name => [label, type (bool|int|group|text), default, help] */
    public const DEFINITIONS = [
        'registration_open' => ['Inscription ouverte', 'bool', false, 'Affiche « Créer un compte » sur la page de connexion. Fermée : seuls les comptes créés par un administrateur existent.'],
        'email_verification' => ['Vérifier l\'adresse e-mail', 'bool', true, 'Le compte n\'est pris en compte qu\'après un clic sur le lien envoyé par e-mail.'],
        'verification_hours' => ['Validité du lien (heures)', 'int', 48, 'Au-delà, il faut se réinscrire.'],
        'admin_approval' => ['Activation par un administrateur', 'bool', true, 'Le compte reste en attente jusqu\'à son activation dans Administration › Comptes.'],
        'default_group' => ['Groupe des nouveaux comptes', 'group', 'ROLE_USER', 'Le groupe limité « Inscrits » par défaut ; un administrateur peut ensuite changer le groupe de chacun.'],
        'notify_admins' => ['Prévenir les administrateurs', 'bool', true, 'Un e-mail à chaque administrateur quand un compte attend son activation.'],
        'allowed_domains' => ['Domaines d\'e-mail acceptés', 'text', '', 'Séparés par des virgules (ex. : iprospective.fr, dolibarr.org). Vide : tous.'],
    ];

    /** @var array<string, mixed>|null */
    private ?array $cache = null;

    public function __construct(private readonly EntityManagerInterface $em)
    {
    }

    public function get(string $name): mixed
    {
        if (!isset(self::DEFINITIONS[$name])) {
            throw new \InvalidArgumentException("Réglage inconnu : $name");
        }
        $this->cache ??= array_column(array_map(static fn (Setting $s) => ['n' => $s->getName(), 'v' => $s->getValue()], $this->em->getRepository(Setting::class)->findAll()), 'v', 'n');

        return \array_key_exists($name, $this->cache) ? $this->cache[$name] : self::DEFINITIONS[$name][2];
    }

    /** @return array<string, mixed> all the settings, with their current value */
    public function all(): array
    {
        $out = [];
        foreach (array_keys(self::DEFINITIONS) as $name) {
            $out[$name] = $this->get($name);
        }

        return $out;
    }

    /** Saves the values of a form (a missing checkbox = false); returns the names changed. */
    public function save(array $input, ?User $by): array
    {
        $changed = [];
        foreach (self::DEFINITIONS as $name => [, $type, $default]) {
            $raw = $input[$name] ?? null;
            $value = match ($type) {
                'bool' => (bool) $raw,
                'int' => max(1, (int) ($raw ?? $default)),
                'group' => \array_key_exists((string) $raw, User::GROUPS) && 'ROLE_ADMIN' !== $raw ? (string) $raw : $default,
                default => trim((string) $raw),
            };
            if ($value === $this->get($name)) {
                continue;
            }
            $setting = $this->em->find(Setting::class, $name);
            if (null === $setting) {
                $this->em->persist($setting = new Setting($name, $value));
            }
            $setting->set($value, $by?->getUserIdentifier());
            $changed[] = $name;
        }
        $this->em->flush();
        $this->cache = null;

        return $changed;
    }

    /** Is this address accepted for a sign-up (allowed_domains)? */
    public function acceptsEmail(string $email): bool
    {
        $domains = array_filter(array_map(static fn ($d) => ltrim(mb_strtolower(trim($d)), '@'), explode(',', (string) $this->get('allowed_domains'))));
        $domain = mb_strtolower(substr(strrchr($email, '@') ?: '', 1));

        return [] === $domains || \in_array($domain, $domains, true);
    }
}
