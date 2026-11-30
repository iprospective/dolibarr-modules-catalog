<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Auto-generated Migration: Please modify to your needs!
 */
final class Version20261130110203 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'RM3982 : versions de Dolibarr prises en charge par un module (minimum déclaré, plus récente déduite et sa source)';
    }

    public function up(Schema $schema): void
    {
        // this up() migration is auto-generated, please modify it to your needs
        $this->addSql('ALTER TABLE module ADD dolibarr_min SMALLINT DEFAULT NULL');
        $this->addSql('ALTER TABLE module ADD dolibarr_max SMALLINT DEFAULT NULL');
        $this->addSql('ALTER TABLE module ADD dolibarr_max_source VARCHAR(160) DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        // this down() migration is auto-generated, please modify it to your needs
        $this->addSql('ALTER TABLE module DROP dolibarr_min');
        $this->addSql('ALTER TABLE module DROP dolibarr_max');
        $this->addSql('ALTER TABLE module DROP dolibarr_max_source');
    }
}
