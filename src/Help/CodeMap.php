<?php

namespace App\Help;

use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Routing\RouterInterface;

/**
 * How the code is laid out (RM3990), read from the code itself: folders of src/, pages (routes),
 * console commands, JavaScript and style modules. Nothing to keep up to date by hand but the short
 * description of each folder.
 */
final class CodeMap
{
    /** folder of src/ => what it holds */
    public const FOLDERS = [
        'Account' => 'Comptes : inscription, activation, réglages',
        'Cache' => 'Cache des pages par version des tables',
        'Catalog' => 'Mise à jour du catalogue à partir de ce que disent les sources',
        'Classification' => 'Classement des modules (modèles, tests, forks)',
        'Command' => 'Commandes de la console : collectes, calculs, lots de données',
        'Community' => 'Partenaires, plages de numéros réservées (wiki)',
        'Controller' => 'Pages et API',
        'DataBatch' => 'Lots de données : export en dev, application en production',
        'Analysis' => 'Pipeline d\'analyse des modules : étapes branchables (hooks, triggers, surface d\'impact, bonnes pratiques du code) et puits qui rangent leurs résultats',
        'Docs' => 'README, changelog, code PHP et SQL des dépôts, magasin brut',
        'Dolibarr' => 'Lecture des descripteurs, du code et du SQL des modules et du cœur (analyse statique), éléments du cœur',
        'Dolistore' => 'Dolistore : pages et API',
        'Editor' => 'Regroupement des éditeurs, leurs membres, les comptes et adresses à leur nom',
        'Entity' => 'Entités Doctrine (une table chacune)',
        'Enum' => 'Énumérations',
        'EventSubscriber' => 'Réglages transversaux des réponses (pas d\'indexation…)',
        'Forge' => 'Forges : GitLab, Gitea, Gogs, Codeberg…',
        'Github' => 'GitHub : recherche, comptes, forks, PR et tickets du cœur',
        'Help' => 'Menu Aide : documents, schéma, carte du code',
        'ListView' => 'Modèle unique des listes : tri, filtres, pagination, colonnes',
        'Marketplace' => 'Boutiques WooCommerce des éditeurs',
        'Media' => 'Images gardées chez nous : logos, avatars, captures',
        'Pagination' => 'Pagination',
        'People' => 'Personnes et comptes',
        'Contributor' => 'Adresses des commits et leur activité par mois',
        'Quality' => 'Qualité : score, cycle de vie, compatibilité',
        'Repository' => 'Requêtes Doctrine',
        'Security' => 'Connexion, droits, captcha « Dolibear »',
        'Twig' => 'Extensions Twig (filtres et fonctions des gabarits)',
    ];

    public function __construct(
        #[Autowire('%kernel.project_dir%')] private readonly string $dir,
        private readonly RouterInterface $router,
    ) {
    }

    /** @return list<array{name: string, files: int, about: ?string}> */
    public function folders(): array
    {
        $out = [];
        foreach (glob($this->dir.'/src/*', GLOB_ONLYDIR) ?: [] as $d) {
            $files = iterator_count(new \RegexIterator(new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($d, \FilesystemIterator::SKIP_DOTS)), '/\.php$/'));
            $out[] = ['name' => basename($d), 'files' => $files, 'about' => self::FOLDERS[basename($d)] ?? null];
        }

        return $out;
    }

    /** @return array<string, list<array{name: string, path: string, methods: string}>> controller => routes */
    public function routes(): array
    {
        $out = [];
        foreach ($this->router->getRouteCollection() as $name => $route) {
            $controller = (string) $route->getDefault('_controller');
            if (str_starts_with($name, '_') || !str_starts_with($controller, 'App\\')) {
                continue;
            }
            $class = preg_replace('/^App\\\\Controller\\\\|::.*$/', '', $controller);
            $out[$class][] = ['name' => $name, 'path' => $route->getPath(), 'methods' => implode(', ', $route->getMethods()) ?: 'GET'];
        }
        ksort($out);

        return $out;
    }

    /** @return list<array{name: string, description: string, class: string}> */
    public function commands(): array
    {
        $out = [];
        foreach (glob($this->dir.'/src/Command/*.php') ?: [] as $file) {
            $class = 'App\\Command\\'.basename($file, '.php');
            if (!class_exists($class)) {
                continue;
            }
            foreach ((new \ReflectionClass($class))->getAttributes(AsCommand::class) as $attr) {
                $a = $attr->newInstance();
                $out[] = ['name' => $a->name, 'description' => (string) $a->description, 'class' => basename($file, '.php')];
            }
        }
        usort($out, static fn ($a, $b) => strcmp($a['name'], $b['name']));

        return $out;
    }

    /** @return array{js: list<array{file: string, about: string}>, scss: list<string>} */
    public function assets(): array
    {
        $js = [];
        foreach (glob($this->dir.'/assets/modules/*.js') ?: [] as $f) {
            $head = (string) file_get_contents($f, false, null, 0, 600);
            preg_match('#^\s*(?:/\*(.*?)\*/|//(.*?)\n)#s', $head, $m);
            $about = trim(preg_replace('/\s+/', ' ', ($m[1] ?? '') ?: ($m[2] ?? '')));
            $js[] = ['file' => 'assets/modules/'.basename($f), 'about' => $about];
        }
        $scss = array_map(static fn ($f) => 'assets/styles/modules/'.basename($f), glob($this->dir.'/assets/styles/modules/*.scss') ?: []);

        return ['js' => $js, 'scss' => $scss];
    }
}
