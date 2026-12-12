<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Auto-generated Migration: Please modify to your needs!
 */
final class Version20261212022833 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Search-query log: search_query_log (docs/features/search-query-log.md)';
    }

    public function up(Schema $schema): void
    {
        // this up() migration is auto-generated, please modify it to your needs
        $this->addSql('CREATE TABLE search_query_log (id UUID NOT NULL, searched_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL, query TEXT NOT NULL, locale VARCHAR(8) NOT NULL, surface VARCHAR(32) NOT NULL, result_count INT DEFAULT NULL, signed_in BOOLEAN NOT NULL, platform VARCHAR(16) NOT NULL, PRIMARY KEY (id))');
        $this->addSql('CREATE INDEX IDX_D6CCAF7169E58C48 ON search_query_log (searched_at)');
    }

    public function down(Schema $schema): void
    {
        // this down() migration is auto-generated, please modify it to your needs
        $this->addSql('DROP TABLE search_query_log');
    }
}
