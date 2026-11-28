<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * RM3948: indexes the mapping cannot express (Doctrine would propose to drop them in a diff: keep them).
 * - the search of the PR and tickets of the core by words of their title (LIKE '%…%', feature pages):
 *   trigram index (pg_trgm, a trusted extension the owner of the database may create);
 * - a PR or ticket by the number it references (refs @> '[123]', pages of the core).
 */
final class Version20261128230000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Index trigrammes sur le titre des PR et tickets du cœur, index GIN sur leurs références';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE EXTENSION IF NOT EXISTS pg_trgm');
        $this->addSql('CREATE INDEX IF NOT EXISTS core_proposal_title_trgm ON core_proposal USING gin (LOWER(title) gin_trgm_ops)');
        $this->addSql('CREATE INDEX IF NOT EXISTS core_proposal_refs_gin ON core_proposal USING gin ((refs::jsonb))');
        $this->addSql('ANALYZE core_proposal');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP INDEX IF EXISTS core_proposal_refs_gin');
        $this->addSql('DROP INDEX IF EXISTS core_proposal_title_trgm');
    }
}
