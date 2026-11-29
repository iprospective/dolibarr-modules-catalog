<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Auto-generated Migration: Please modify to your needs!
 */
final class Version20261129092823 extends AbstractMigration
{
    public function getDescription(): string
    {
        return '';
    }

    public function up(Schema $schema): void
    {
        // this up() migration is auto-generated, please modify it to your needs
        $this->addSql('CREATE TABLE score_history (week DATE NOT NULL, score SMALLINT NOT NULL, module_id INT NOT NULL, PRIMARY KEY (module_id, week))');
        $this->addSql('CREATE INDEX IDX_463255DFAFC2B591 ON score_history (module_id)');
        $this->addSql('CREATE TABLE score_item (criterion VARCHAR(32) NOT NULL, raw DOUBLE PRECISION NOT NULL, why VARCHAR(500) NOT NULL, known BOOLEAN NOT NULL, computed_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL, module_id INT NOT NULL, PRIMARY KEY (module_id, criterion))');
        $this->addSql('CREATE INDEX IDX_3503A468AFC2B591 ON score_item (module_id)');
        $this->addSql('ALTER TABLE score_history ADD CONSTRAINT FK_463255DFAFC2B591 FOREIGN KEY (module_id) REFERENCES module (id) ON DELETE CASCADE NOT DEFERRABLE');
        $this->addSql('ALTER TABLE score_item ADD CONSTRAINT FK_3503A468AFC2B591 FOREIGN KEY (module_id) REFERENCES module (id) ON DELETE CASCADE NOT DEFERRABLE');
    }

    public function down(Schema $schema): void
    {
        // this down() migration is auto-generated, please modify it to your needs
        $this->addSql('ALTER TABLE score_history DROP CONSTRAINT FK_463255DFAFC2B591');
        $this->addSql('ALTER TABLE score_item DROP CONSTRAINT FK_3503A468AFC2B591');
        $this->addSql('DROP TABLE score_history');
        $this->addSql('DROP TABLE score_item');
    }
}
