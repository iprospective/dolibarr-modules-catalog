<?php

namespace App\Help;

use App\DataBatch\RowCodec;
use Doctrine\DBAL\Types\Type;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Contracts\Cache\CacheInterface;

/**
 * The database as it is (RM3990), for the Help menu: every table, its columns and foreign keys, read
 * from PostgreSQL, with the entity that maps it and what the code says of it. Grouped as the data
 * batches see them: the catalogue (goes from dev to prod in batches), what lives in prod only, and
 * the technical tables. Kept in cache until the next migration.
 */
final class SchemaMap
{
    public const GROUPS = [
        'catalogue' => ['Catalogue', 'Produit par les collectes et les agents ; passe du dev à la production par lots de données, ligne par ligne, chacune repérée par sa clé naturelle.'],
        'prod' => ['Vit en production', 'Comptes, avis, décisions des administrateurs, chiffres privés, jetons : jamais dans un lot.'],
        'tech' => ['Technique', 'Cache, suivi des lots et des migrations.'],
    ];

    public function __construct(private readonly EntityManagerInterface $em, private readonly CacheInterface $cache)
    {
    }

    /**
     * @return array<string, list<array{name: string, entity: ?string, doc: ?string, key: ?list<string>, columns: list<array>, referencedBy: list<string>}>> group => tables
     */
    public function groups(): array
    {
        $db = $this->em->getConnection();
        $version = (string) $db->fetchOne('SELECT MAX(version) FROM doctrine_migration_versions');

        return $this->cache->get('help_schema_'.sha1($version), fn () => $this->read());
    }

    private function read(): array
    {
        $sm = $this->em->getConnection()->createSchemaManager();
        $entities = [];
        foreach ($this->em->getMetadataFactory()->getAllMetadata() as $meta) {
            $entities[$meta->getTableName()] = $meta->getName();
        }
        $tables = [];
        $referencedBy = [];
        foreach ($sm->listTableNames() as $table) {
            $fks = [];
            foreach ($sm->listTableForeignKeys($table) as $fk) {
                $target = $fk->getReferencedTableName()->toString();
                $fks[$fk->getReferencingColumnNames()[0]->toString()] = $target;
                $referencedBy[$target][$table] = true;
            }
            $pk = [];
            foreach ($sm->listTableIndexes($table) as $index) {
                if ($index->isPrimary()) {
                    $pk = $index->getColumns();
                }
            }
            $computed = RowCodec::PROD_COMPUTED[$table] ?? [];
            $columns = [];
            foreach ($sm->listTableColumns($table) as $c) {
                $name = $c->getObjectName()->toString();
                $columns[] = [
                    'name' => $name,
                    'type' => Type::lookupName($c->getType()).(null !== $c->getLength() ? '('.$c->getLength().')' : ''),
                    'null' => !$c->getNotnull(),
                    'pk' => \in_array($name, $pk, true),
                    'fk' => $fks[$name] ?? null,
                    'computed' => \in_array($name, $computed, true),
                ];
            }
            $class = $entities[$table] ?? null;
            $tables[$table] = [
                'name' => $table,
                'entity' => null !== $class ? (new \ReflectionClass($class))->getShortName() : null,
                'doc' => null !== $class ? self::doc($class) : null,
                'key' => RowCodec::KEYS[$table] ?? null,
                'columns' => $columns,
            ];
        }
        ksort($tables);
        $groups = array_fill_keys(array_keys(self::GROUPS), []);
        foreach ($tables as $name => $t) {
            $t['referencedBy'] = array_keys($referencedBy[$name] ?? []);
            sort($t['referencedBy']);
            $groups[isset(RowCodec::KEYS[$name]) ? 'catalogue' : (null !== $t['entity'] ? 'prod' : 'tech')][] = $t;
        }

        return $groups;
    }

    /** The first paragraph of the comment of a class, on one line. */
    private static function doc(string $class): ?string
    {
        $comment = (new \ReflectionClass($class))->getDocComment();
        if (false === $comment) {
            return null;
        }
        $text = trim(preg_replace(['#^/\*\*|\*/$#', '#^\s*\* ?#m'], '', $comment));
        $text = preg_split('/\n\s*\n|\n\s*@/', $text)[0];

        return '' !== trim($text) ? trim(preg_replace('/\s+/', ' ', $text)) : null;
    }
}
