<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Auto-generated Migration: Please modify to your needs!
 */
final class Version20261202145653 extends AbstractMigration
{
    public function getDescription(): string
    {
        return '';
    }

    public function up(Schema $schema): void
    {
        // this up() migration is auto-generated, please modify it to your needs
        $this->addSql('DROP INDEX idx_keys_avail');
        $this->addSql('DROP INDEX uniq_39cc38eee415fb15');
        $this->addSql('CREATE INDEX IDX_39CC38EEE415FB15 ON activation_keys (order_item_id)');
        $this->addSql('ALTER TABLE products RENAME COLUMN abailable_stock TO available_stock');
        $this->addSql('ALTER TABLE products RENAME COLUMN crated_at TO created_at');
    }

    public function down(Schema $schema): void
    {
        // this down() migration is auto-generated, please modify it to your needs
        $this->addSql('DROP INDEX IDX_39CC38EEE415FB15');
        $this->addSql('CREATE INDEX idx_keys_avail ON activation_keys (product_id) WHERE ((status)::text = \'AVAILABLE\'::text)');
        $this->addSql('CREATE UNIQUE INDEX uniq_39cc38eee415fb15 ON activation_keys (order_item_id)');
        $this->addSql('ALTER TABLE products RENAME COLUMN available_stock TO abailable_stock');
        $this->addSql('ALTER TABLE products RENAME COLUMN created_at TO crated_at');
    }
}
