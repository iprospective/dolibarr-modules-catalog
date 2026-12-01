<?php

namespace App\Search;

use Doctrine\DBAL\Connection;

/**
 * Full-text search over the classes of features: each class (its representative) is indexed with
 * the labels and descriptions of every formulation grouped under it, so that a word of an underlying
 * feature finds its class. French stemming (« factures » finds « facturation »), accents ignored,
 * the words typed as prefixes (« fact » finds « facture »), every word required.
 *
 * The index is a materialized view (feature_search), refreshed with the scores (app:quality:compute)
 * and created on demand where it is missing (test database).
 */
final class FeatureSearch
{
    private const FROM = 'àâäáãéèêëíìîïóòôöõúùûüçñœ';
    private const TO = 'aaaaaeeeeiiiiooooouuuucno';

    /** Words that say nothing on their own (French and English). */
    private const STOP = ['le', 'la', 'les', 'de', 'des', 'du', 'un', 'une', 'et', 'en', 'au', 'aux', 'pour', 'par', 'sur', 'avec', 'dans', 'the', 'of', 'and', 'to', 'for', 'in', 'on', 'with'];

    private bool $ready = false;

    public function __construct(private readonly Connection $db)
    {
    }

    public static function definition(): string
    {
        $t = static fn (string $e) => "translate(LOWER($e), '".self::FROM."', '".self::TO."')";

        return 'SELECT r.id AS class_id,'
            ." setweight(to_tsvector('french', ".$t('r.label_fr')."), 'A')"
            ." || setweight(to_tsvector('simple', ".$t("COALESCE(r.label_en, '') || ' ' || r.ref")."), 'A')"
            ." || setweight(to_tsvector('french', ".$t("COALESCE(string_agg(x.label_fr, ' '), '')")."), 'B')"
            ." || setweight(to_tsvector('simple', ".$t("COALESCE(string_agg(x.label_en, ' '), '')")."), 'B')"
            ." || setweight(to_tsvector('french', ".$t("COALESCE(r.description, '') || ' ' || COALESCE(string_agg(x.description, ' '), '')")."), 'C') AS doc"
            .' FROM feature r LEFT JOIN feature x ON x.canonical_id = r.id WHERE r.canonical_id IS NULL GROUP BY r.id';
    }

    /** @return list<string> */
    public static function createStatements(): array
    {
        return [
            'CREATE MATERIALIZED VIEW IF NOT EXISTS feature_search AS '.self::definition(),
            'CREATE UNIQUE INDEX IF NOT EXISTS feature_search_class ON feature_search (class_id)',
            'CREATE INDEX IF NOT EXISTS feature_search_doc ON feature_search USING GIN (doc)',
        ];
    }

    public function refresh(): void
    {
        if ($this->ensure()) {
            return; // just created: up to date
        }
        $this->db->executeStatement('REFRESH MATERIALIZED VIEW CONCURRENTLY feature_search');
    }

    /**
     * The classes matching what is typed, the most relevant first (a word of the class itself counts
     * more than a word of one of its formulations, and more than a word of a description).
     *
     * @return array<int, float>|null class id => relevance; null when nothing searchable was typed
     */
    public function classes(string $typed, int $limit = 5000): ?array
    {
        $query = self::tsquery($typed);
        if (null === $query) {
            return null;
        }
        $this->ensure();

        return array_map('floatval', $this->db->fetchAllKeyValue(
            "SELECT class_id, ts_rank(doc, q) FROM feature_search, ($query) AS t(q) WHERE doc @@ q ORDER BY 2 DESC, class_id LIMIT ".max(1, $limit),
        ));
    }

    /** The SQL of the tsquery: each word, without accents, as a prefix, in French or as is; all required. */
    public static function tsquery(string $typed): ?string
    {
        $plain = strtr(mb_strtolower($typed), array_combine(mb_str_split(self::FROM), str_split(self::TO)));
        $words = array_slice(array_values(array_filter(preg_split('/[^a-z0-9]+/', $plain), static fn ($w) => mb_strlen($w) >= 2 && !\in_array($w, self::STOP, true))), 0, 8);
        if ([] === $words) {
            return null;
        }
        $parts = array_map(static fn (string $w) => "(to_tsquery('french', '$w:*') || to_tsquery('simple', '$w:*'))", $words);

        return 'SELECT '.implode(' && ', $parts);
    }

    /** @return bool true when the index had to be created */
    private function ensure(): bool
    {
        if ($this->ready) {
            return false;
        }
        $this->ready = true;
        if (null !== $this->db->fetchOne("SELECT to_regclass('feature_search')")) {
            return false;
        }
        foreach (self::createStatements() as $sql) {
            $this->db->executeStatement($sql);
        }

        return true;
    }
}
