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
    /**
     * name => [label, type, default, help, options]
     * type: bool | int | float | text | group | choice; options: [min, max] for int and float, the
     * allowed values for choice. Defaults = the behaviour before the setting existed.
     */
    public const DEFINITIONS = [
        // Comptes
        'registration_open' => ['Inscription ouverte', 'bool', false, 'Affiche « Créer un compte » sur la page de connexion. Fermée : seuls les comptes créés par un administrateur existent.'],
        'allowed_domains' => ['Domaines d\'e-mail acceptés', 'text', '', 'Séparés par des virgules (ex. : iprospective.fr, dolibarr.org). Vide : tous.'],
        'default_group' => ['Groupe des nouveaux comptes', 'group', 'ROLE_USER', 'Le groupe limité « Inscrits » par défaut ; un administrateur peut ensuite changer le groupe de chacun.'],
        'email_verification' => ['Vérifier l\'adresse e-mail', 'bool', true, 'Le compte n\'est pris en compte qu\'après un clic sur le lien envoyé par e-mail.'],
        'verification_hours' => ['Validité du lien (heures)', 'int', 48, 'Au-delà, il faut se réinscrire.', [1, 720]],
        'admin_approval' => ['Activation par un administrateur', 'bool', true, 'Le compte reste en attente jusqu\'à son activation dans Administration › Comptes.'],
        'notify_admins' => ['Prévenir les administrateurs', 'bool', true, 'Un e-mail à chaque administrateur quand un compte attend son activation.'],
        // Ouverture à d'autres outils (D091 : chaque ouverture a son interrupteur, fermée par défaut)
        'dolimods_index_public' => ['Publier l\'index DoliMods', 'bool', false, 'Sert /repo/index.json : la liste des modules installables depuis leur dépôt git d\'origine, à ajouter comme dépôt dans le module Dolibarr MMI DoliMods. Fermé : 404.'],
        // Consultation sans compte (limite par adresse IP, config/packages/rate_limiter.yaml : 30 pages / minute par type)
        'rate_limit' => ['Limiter la consultation sans compte', 'bool', true, 'Au-delà de 30 pages du même type par minute (fiches de modules, d\'éditeurs…), un visiteur non connecté reçoit une erreur 403 jusqu\'à la minute suivante. Les membres connectés ne sont jamais limités.'],
        'rate_limit_whitelist' => ['Adresses IP jamais limitées', 'text', '', 'Séparées par des virgules ou des espaces ; une plage s\'écrit en CIDR (ex. : 203.0.113.7, 198.51.100.0/24, 2001:db8::/32).'],
        // Qualité : poids des critères (points sur 100)
        'weight_entretien' => ['Entretien', 'int', 25, 'Dernier signe de vie : sortie, activité du dépôt, mise à jour en boutique.', [0, 100]],
        'weight_compatibilite' => ['Compatibilité Dolibarr', 'int', 20, 'Écart entre la dernière version de Dolibarr déclarée compatible et la version actuelle.', [0, 100]],
        'weight_popularite' => ['Popularité', 'int', 10, 'Étoiles, copies et forks, chiffres privés transmis par l\'éditeur.', [0, 100]],
        'weight_collaboration' => ['Collaboration', 'int', 5, 'Nombre de personnes qui ont commité dans le module (forks compris) : un module collaboratif ou l\'œuvre d\'une seule personne.', [0, 100]],
        'collab_full' => ['Contributeurs d\'un module pour avoir tous les points de collaboration', 'int', 8, 'Progression logarithmique : 1 personne → 0, puis jusqu\'à ce nombre.', [2, 100]],
        'weight_pratiques' => ['Bonnes pratiques Dolibarr', 'int', 10, 'Note des contrôles automatiques du code du module (GETPOST, échappement SQL, jeton CSRF, droits, menus protégés, tables du cœur…).', [0, 100]],
        'weight_avis' => ['Avis des membres', 'int', 15, 'Notes et avis déposés dans l\'outil.', [0, 100]],
        'weight_editeur' => ['Éditeur', 'int', 10, 'Avis sur l\'éditeur, partenaire privilégié.', [0, 100]],
        'weight_transparence' => ['Transparence', 'int', 5, 'Licence libre, code public.', [0, 100]],
        'compat_points_per_version' => ['Compatibilité : points perdus par version de retard', 'float', 4.0, 'Sur 20 : un module maintenu pour la dernière version stable a tout ; pour 2 versions de moins, 20 − 2 × 4 = 12.', [0, 20]],
        // Qualité : note des éditeurs et contributeurs
        'editor_pop_full' => ['Popularité d\'un éditeur : signaux pour avoir tous les points', 'int', 200, 'Étoiles + forks + téléchargements publics et chiffres d\'usage (20 téléchargements comptent pour une étoile), sur une échelle logarithmique : 14 donnent la moitié des points avec 200.', [10, 100000]],
        'rank_decay' => ['Décroissance par rang', 'float', 0.25, 'Le n-ième meilleur module pèse 1 / (1 + décroissance × n) : plus elle est forte, plus les meilleurs modules font la note.', [0, 5]],
        'obsolete_weight' => ['Poids d\'un module obsolète', 'float', 0.5, 'Abandonné, remplacé, intégré au cœur ou retiré : jugé sans entretien ni compatibilité, avec ce poids relatif.', [0, 1]],
        'volume_max' => ['Points pour le nombre de modules (max.)', 'int', 15, 'Sur 100 : à qualité égale, l\'éditeur de 10 modules passe devant celui d\'un seul. 0 : le nombre ne compte pas.', [0, 50]],
        'volume_full' => ['Modules pour avoir tous ces points', 'int', 30, 'Progression logarithmique jusqu\'à ce nombre.', [2, 1000]],
        'partner_points' => ['Points d\'un éditeur partenaire privilégié', 'int', 5, 'Partenaire privilégié de l\'association Dolibarr : ajoutés à sa note.', [0, 30]],
        'devcamp_points' => ['Points par DevCamp où l\'on était', 'float', 2.0, 'Éditeurs et contributeurs présents à un DevCamp (lu sur le wiki) : ajoutés à leur note.', [0, 20]],
        'devcamp_max' => ['Points de DevCamp (max.)', 'int', 6, '', [0, 30]],
        'team_members_max' => ['Points pour les membres d\'un éditeur (max.)', 'int', 5, 'Ses membres connus (comptes à son nom, adresses de son domaine, organisation GitHub…) : ajoutés à sa note.', [0, 30]],
        'team_members_full' => ['Membres pour avoir tous ces points', 'int', 10, 'Progression logarithmique jusqu\'à ce nombre.', [1, 1000]],
        'team_contributors_max' => ['Points pour les contributeurs des modules d\'un éditeur (max.)', 'int', 5, 'Les personnes qui ont commité dans ses modules, forks compris : ajoutés à sa note.', [0, 30]],
        'team_contributors_full' => ['Contributeurs pour avoir tous ces points', 'int', 50, 'Progression logarithmique jusqu\'à ce nombre.', [1, 10000]],
        'editor_reviews_share' => ['Part des avis sur l\'éditeur (%)', 'int', 30, 'Quand l\'éditeur a reçu des avis, leur part dans sa note.', [0, 100]],
        'prior_weight' => ['Prudence (a priori)', 'float', 2.0, 'Poids d\'un a priori neutre (50) : un acteur avec peu de modules reste près de 50.', [0, 50]],
        'core_share_min' => ['Part du cœur dans la note d\'un contributeur : min. (%)', 'int', 33, 'Contributions au cœur de Dolibarr (PR, tickets) : leur part dans la note pour un petit contributeur. Elles ne font jamais baisser la note d\'un auteur de modules.', [0, 100]],
        'core_share_max' => ['Part du cœur : max. (%)', 'int', 50, 'Leur part pour un grand contributeur du cœur (progression logarithmique jusqu\'au seuil ci-dessous).', [0, 100]],
        'core_never_lowers' => ['Le cœur ne fait jamais baisser la note', 'bool', true, 'Pour un auteur de modules : la part du cœur ne s\'applique que si elle fait monter sa note (contribuer au cœur n\'est jamais pénalisant).'],
        'core_weight_merged' => ['Cœur : poids des PR fusionnées', 'int', 55, 'Dans l\'élément « contributions au cœur » (sur 100 avec les trois suivants, ramenés à 100).', [0, 100]],
        'core_weight_acceptance' => ['Cœur : poids du taux d\'acceptation', 'int', 15, 'PR fusionnées / PR fermées (prudent quand il y en a peu).', [0, 100]],
        'core_weight_issues' => ['Cœur : poids des tickets', 'int', 15, 'Tickets ouverts sur le dépôt Dolibarr (signalements, demandes).', [0, 100]],
        'core_weight_recency' => ['Cœur : poids de la récence', 'int', 15, 'Contribution de moins d\'un an : tout ; moins de 3 ans : la moitié.', [0, 100]],
        'core_full_merged' => ['PR fusionnées pour la part max.', 'int', 100, 'Nombre de PR acceptées dans le cœur pour atteindre la part max. et tous les points de volume.', [2, 10000]],
        // Cycle de vie et activité
        'module_active_months' => ['Module actif : activité de moins de (mois)', 'int', 12, 'Au-delà, « stable » s\'il reste compatible, sinon « en sommeil ».', [1, 120]],
        'module_dormant_versions' => ['Module en sommeil : compatible au mieux avec une version au-delà des N dernières', 'int', 3, 'Sans activité récente : compatible avec l\'une des N dernières versions de Dolibarr, il est « stable » ; au-delà, « en sommeil » (3 versions : un an et demi).', [1, 20]],
        'module_abandoned_versions' => ['Module abandonné : compatible au mieux avec une version au-delà des N dernières', 'int', 6, 'Sans activité récente et compatible au mieux avec une version plus ancienne : « abandonné ».', [2, 30]],
        'module_abandoned_months' => ['Module abandonné : sans activité depuis (mois), compatibilité inconnue', 'int', 36, 'Seulement quand le module ne déclare aucune version de Dolibarr : avant, « en sommeil ».', [2, 240]],
        'actor_active_months' => ['Éditeur ou contributeur actif : moins de (mois)', 'int', 12, 'Au-delà : « ralentit ».', [1, 120]],
        'actor_stopped_months' => ['Éditeur ou contributeur arrêté : sans activité depuis (mois)', 'int', 36, '', [2, 240]],
        // Affichage
        'per_page_default' => ['Lignes par page (par défaut)', 'choice', 50, 'Chaque visiteur peut en choisir un autre sous chaque liste.', [10, 25, 50, 100, 200, 500, 1000]],
        'sources_visible' => ['Sources affichées avant défilement', 'int', 6, 'Au-delà, la liste des sources d\'un module défile.', [1, 100]],
        'dolibear' => ['Dolibear animé sur le dashboard', 'bool', true, 'L\'ours à baguette magique (jamais affiché si le navigateur demande moins d\'animations).'],
        'html_minify' => ['HTML minifié', 'bool', true, 'Pages envoyées sans blancs inutiles ni commentaires. À couper pour lire le code source d\'une page.'],
        'page_cache' => ['Cache des pages du menu', 'bool', true, 'Pages recalculées seulement quand leurs données changent. À couper pour un diagnostic.'],
        // Collectes
        'docs_workers' => ['Dépôts lus en parallèle', 'int', 6, 'app:collect:docs (sauf --workers).', [1, 32]],
        'docs_recheck_hours' => ['Ne revérifier un dépôt qu\'après (heures)', 'int', 0, '0 : chaque collecte vérifie le commit de chaque dépôt (rapide, rien n\'est téléchargé s\'il n\'a pas changé).', [0, 2160]],
        'dolistore_listing_hours' => ['Listes Dolistore en cache (heures)', 'int', 24, 'app:collect:dolistore (sauf --listing-max-age).', [1, 720]],
        'dolistore_product_days' => ['Fiches Dolistore en cache (jours)', 'int', 7, 'app:collect:dolistore (sauf --product-max-age).', [1, 365]],
    ];

    /** tab => [label, [section label => [setting names], …], note] */
    public const TABS = [
        'comptes' => ['Comptes', [
            'Inscription' => ['registration_open', 'allowed_domains', 'default_group'],
            'Vérification et activation' => ['email_verification', 'verification_hours', 'admin_approval', 'notify_admins'],
            'Consultation sans compte' => ['rate_limit', 'rate_limit_whitelist'],
        ], null],
        'qualite' => ['Qualité', [
            'Poids des critères du score des modules' => ['weight_entretien', 'weight_compatibilite', 'weight_popularite', 'weight_avis', 'weight_editeur', 'weight_transparence', 'weight_collaboration', 'weight_pratiques', 'collab_full', 'compat_points_per_version'],
            'Note des éditeurs et contributeurs' => ['editor_pop_full', 'rank_decay', 'obsolete_weight', 'volume_max', 'volume_full', 'partner_points', 'devcamp_points', 'devcamp_max', 'team_members_max', 'team_members_full', 'team_contributors_max', 'team_contributors_full', 'editor_reviews_share', 'prior_weight', 'core_share_min', 'core_share_max', 'core_never_lowers', 'core_full_merged', 'core_weight_merged', 'core_weight_acceptance', 'core_weight_issues', 'core_weight_recency'],
        ], 'Les scores sont recalculés à la prochaine collecte, ou par bin/console app:quality:compute. Les poids sont ramenés à 100 s\'ils n\'y font pas.'],
        'cycle' => ['Cycle de vie', [
            'Modules' => ['module_active_months', 'module_dormant_versions', 'module_abandoned_versions', 'module_abandoned_months'],
            'Éditeurs et contributeurs' => ['actor_active_months', 'actor_stopped_months'],
        ], 'Appliqué au prochain calcul (app:quality:compute). Les statuts décidés par un administrateur ne changent pas.'],
        'affichage' => ['Affichage', [
            'Listes' => ['per_page_default', 'sources_visible'],
            'Dashboard, cache et HTML' => ['dolibear', 'page_cache', 'html_minify'],
        ], null],
        'collectes' => ['Collectes', [
            'README et changelog' => ['docs_workers', 'docs_recheck_hours'],
            'Dolistore' => ['dolistore_listing_hours', 'dolistore_product_days'],
        ], 'Valeurs par défaut des commandes ; une option donnée en ligne de commande l\'emporte.'],
    ];

    /** The settings read by static code (scores, thresholds): loaded once per request or command. */
    private static ?array $loaded = null;

    /** A setting from static code: its saved value once loaded (SettingsLoader), else its default. */
    public static function value(string $name): mixed
    {
        return self::$loaded[$name] ?? self::DEFINITIONS[$name][2];
    }

    public function load(): void
    {
        self::$loaded = $this->all();
    }

    /** @return list<string> the settings of a tab */
    public static function tabSettings(string $tab): array
    {
        return array_merge(...array_values(self::TABS[$tab][1] ?? [[]]));
    }

    /** Tests: back to the defaults. */
    public static function unload(): void
    {
        self::$loaded = null;
    }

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

    /**
     * Saves the values of a form (a missing checkbox = false); returns the names changed.
     *
     * @param list<string>|null $only the settings of the form (one tab), null = all
     */
    public function save(array $input, ?User $by, ?array $only = null): array
    {
        $changed = [];
        foreach (self::DEFINITIONS as $name => $def) {
            [, $type, $default] = $def;
            $options = $def[4] ?? null;
            if (null !== $only && !\in_array($name, $only, true)) {
                continue; // another tab
            }
            $raw = $input[$name] ?? null;
            $value = match ($type) {
                'bool' => (bool) $raw,
                'int' => (int) max($options[0] ?? 1, min($options[1] ?? PHP_INT_MAX, (int) ($raw ?? $default))),
                'float' => (float) max($options[0] ?? 0, min($options[1] ?? PHP_FLOAT_MAX, (float) str_replace(',', '.', (string) ($raw ?? $default)))),
                'choice' => \in_array((int) $raw, $options, true) ? (int) $raw : $default,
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
        if (null !== self::$loaded) {
            $this->load();
        }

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
