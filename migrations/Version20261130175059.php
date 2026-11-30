<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Auto-generated Migration: Please modify to your needs!
 */
final class Version20261130175059 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Liens classe ↔ hook / trigger : par le rôle (justification), plus par cooccurrence';
    }

    public function up(Schema $schema): void
    {
        // this up() migration is auto-generated, please modify it to your needs
        $this->addSql("DELETE FROM feature_hook WHERE origin = 'cooccurrence'");
        $this->addSql("DELETE FROM feature_trigger WHERE origin = 'cooccurrence'");
        $this->addSql('ALTER TABLE feature_hook ADD note VARCHAR(500) DEFAULT NULL');
        $this->addSql('ALTER TABLE feature_hook DROP modules');
        $this->addSql('ALTER TABLE feature_hook DROP lift');
        $this->addSql('ALTER TABLE feature_trigger ADD note VARCHAR(500) DEFAULT NULL');
        $this->addSql('ALTER TABLE feature_trigger DROP modules');
        $this->addSql('ALTER TABLE feature_trigger DROP lift');
    }

    public function down(Schema $schema): void
    {
        // this down() migration is auto-generated, please modify it to your needs
        $this->addSql('ALTER TABLE feature_hook ADD modules INT DEFAULT 0 NOT NULL');
        $this->addSql('ALTER TABLE feature_hook ADD lift DOUBLE PRECISION DEFAULT NULL');
        $this->addSql('ALTER TABLE feature_hook DROP note');
        $this->addSql('ALTER TABLE feature_trigger ADD modules INT DEFAULT 0 NOT NULL');
        $this->addSql('ALTER TABLE feature_trigger ADD lift DOUBLE PRECISION DEFAULT NULL');
        $this->addSql('ALTER TABLE feature_trigger DROP note');
    }
}
