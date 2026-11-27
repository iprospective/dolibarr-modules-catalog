<?php

namespace App\Editor;

/** Normalization of editor names and websites, to group the spellings of one editor. */
final class EditorNames
{
    /** Texts left by module generators instead of a real editor name. */
    private const PLACEHOLDERS = ['editorname', 'mycompany', 'yourcompany', 'nomediteur', 'editor', 'author', 'unknown', 'none', 'na', 'test', 'dolibarr'];

    /** Legal forms and filler words removed before comparing. */
    private const NOISE = ['sarl', 'sarlu', 'sas', 'sasu', 'eurl', 'sa', 'sci', 'scop', 'ltd', 'llc', 'inc', 'gmbh', 'srl', 'sl', 'spa', 'bv', 'oy', 'ab', 'services', 'service', 'the', 'societe', 'company', 'cie', 'et'];

    /** Hosts that say nothing about the editor. */
    private const GENERIC_HOSTS = ['dolistore.com', 'dolibarr.org', 'dolibarr.fr', 'wiki.dolibarr.org', 'github.com', 'gitlab.com', 'bitbucket.org', 'sourceforge.net', 'example.com', 'example.org', 'mydomain.com', 'mycompany.com', 'yourdomain.com', 'yourcompany.com', 'www.dolibarr.org', 'localhost', 'youtube.com', 'google.com', 'facebook.com', 'linkedin.com'];

    private const TLD_COUNTRIES = ['fr' => 'France', 'be' => 'Belgique', 'ch' => 'Suisse', 'de' => 'Allemagne', 'es' => 'Espagne', 'it' => 'Italie', 'nl' => 'Pays-Bas', 'pt' => 'Portugal', 'uk' => 'Royaume-Uni', 'ca' => 'Canada', 'ma' => 'Maroc', 'tn' => 'Tunisie', 'dz' => 'Algérie', 'sn' => 'Sénégal', 'ci' => "Côte d'Ivoire", 'lu' => 'Luxembourg', 'at' => 'Autriche', 'pl' => 'Pologne', 'gr' => 'Grèce', 'br' => 'Brésil', 'mx' => 'Mexique', 'ar' => 'Argentine', 'co' => 'Colombie', 'cl' => 'Chili', 'in' => 'Inde', 'ro' => 'Roumanie', 'tr' => 'Turquie', 're' => 'La Réunion', 'mu' => 'Maurice', 'cm' => 'Cameroun', 'bj' => 'Bénin', 'mg' => 'Madagascar'];

    /** Display form of a raw name: HTML removed (some descriptors put <b>…</b>), spaces collapsed. */
    public static function clean(?string $name): ?string
    {
        if (null === $name) {
            return null;
        }
        $clean = trim((string) preg_replace('/\s+/u', ' ', html_entity_decode(strip_tags($name), ENT_QUOTES | ENT_HTML5, 'UTF-8')));

        return '' === $clean ? null : $clean;
    }

    /** Comparison key of a name, or null when the name is a placeholder / unusable. */
    public static function key(?string $name): ?string
    {
        $name = self::clean($name);
        if (null === $name) {
            return null;
        }
        $ascii = iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', mb_strtolower(trim($name)));
        $words = preg_split('/[^a-z0-9]+/', false !== $ascii ? $ascii : '', -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $compact = implode('', $words);
        if ('' === $compact || in_array($compact, self::PLACEHOLDERS, true) || str_starts_with($compact, 'http')) {
            return null;
        }
        $kept = array_filter($words, static fn (string $w) => !in_array($w, self::NOISE, true));
        $key = implode('', $kept);

        return strlen($key) >= 2 ? $key : $compact;
    }

    /** "https://www.Acme.example/fr/" → "acme.example", null for generic or invalid hosts. */
    public static function host(?string $url): ?string
    {
        if (null === $url || '' === trim($url)) {
            return null;
        }
        $url = trim($url);
        if (!preg_match('#^https?://#i', $url)) {
            $url = 'https://'.$url;
        }
        $host = parse_url($url, PHP_URL_HOST);
        if (!is_string($host) || !str_contains($host, '.') || false !== filter_var($host, FILTER_VALIDATE_IP)) {
            return null;
        }
        $host = (string) preg_replace('/^www\./', '', strtolower($host));
        foreach (self::GENERIC_HOSTS as $generic) {
            if ($host === $generic || str_ends_with($host, '.'.$generic)) {
                return null;
            }
        }

        return $host;
    }

    public static function countryFromHost(?string $host): ?string
    {
        if (null === $host) {
            return null;
        }
        $tld = substr((string) strrchr($host, '.'), 1);

        return self::TLD_COUNTRIES[$tld] ?? null;
    }

    public static function slug(string $name): string
    {
        $ascii = iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', mb_strtolower($name));
        $slug = trim((string) preg_replace('/[^a-z0-9]+/', '-', false !== $ascii ? $ascii : ''), '-');

        return '' === $slug ? 'editeur' : substr($slug, 0, 100);
    }
}
