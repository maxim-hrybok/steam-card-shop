<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Auto-generated Migration: Please modify to your needs!
 */
final class Version20261202172928 extends AbstractMigration
{
    public function getDescription(): string
    {
        return '';
    }

    public function up(Schema $schema): void
    {
        // this up() migration is auto-generated, please modify it to your needs
        $this->addSql('DROP INDEX idx_keys_avail');
        $this->addSql('CREATE INDEX idx_keys_avail ON activation_keys (product_id) WHERE status = \'AVAILABLE\'');
    }

    public function down(Schema $schema): void
    {
        // this down() migration is auto-generated, please modify it to your needs
        $this->addSql('DROP INDEX idx_keys_avail');
        $this->addSql('CREATE INDEX idx_keys_avail ON activation_keys (product_id) WHERE ((status)::text = \'AVAILABLE\'::text)');
    }
}
