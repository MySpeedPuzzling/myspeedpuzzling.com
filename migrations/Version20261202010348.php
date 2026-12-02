<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Auto-generated Migration: Please modify to your needs!
 */
final class Version20261202010348 extends AbstractMigration
{
    public function getDescription(): string
    {
        return '"Report" on profiles, results and marketplace listings (docs/features/content-reports.md)';
    }

    public function up(Schema $schema): void
    {
        // this up() migration is auto-generated, please modify it to your needs
        $this->addSql('CREATE TABLE content_report (resolved_at TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL, admin_note TEXT DEFAULT NULL, id UUID NOT NULL, subject_type VARCHAR(20) NOT NULL, subject_id VARCHAR(36) NOT NULL, reason VARCHAR(30) NOT NULL, details TEXT DEFAULT NULL, content_snapshot TEXT NOT NULL, status VARCHAR(255) NOT NULL, reported_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL, resolved_by_id UUID DEFAULT NULL, reported_player_id UUID DEFAULT NULL, reporter_id UUID DEFAULT NULL, PRIMARY KEY (id))');
        $this->addSql('CREATE INDEX IDX_AC1907287B00651C ON content_report (status)');
        $this->addSql('CREATE INDEX IDX_AC19072841D374DA ON content_report (reported_at)');
        $this->addSql('CREATE INDEX IDX_AC190728E1CFE6F51E14D3F223EDC87 ON content_report (reporter_id, subject_type, subject_id)');
        $this->addSql('CREATE INDEX IDX_AC1907286713A32B ON content_report (resolved_by_id)');
        $this->addSql('CREATE INDEX IDX_AC190728F37C1D8F ON content_report (reported_player_id)');
        $this->addSql('CREATE INDEX IDX_AC190728E1CFE6F5 ON content_report (reporter_id)');
        $this->addSql('ALTER TABLE content_report ADD CONSTRAINT FK_AC1907286713A32B FOREIGN KEY (resolved_by_id) REFERENCES player (id) NOT DEFERRABLE');
        $this->addSql('ALTER TABLE content_report ADD CONSTRAINT FK_AC190728F37C1D8F FOREIGN KEY (reported_player_id) REFERENCES player (id) NOT DEFERRABLE');
        $this->addSql('ALTER TABLE content_report ADD CONSTRAINT FK_AC190728E1CFE6F5 FOREIGN KEY (reporter_id) REFERENCES player (id) NOT DEFERRABLE');
    }

    public function down(Schema $schema): void
    {
        // this down() migration is auto-generated, please modify it to your needs
        $this->addSql('ALTER TABLE content_report DROP CONSTRAINT FK_AC1907286713A32B');
        $this->addSql('ALTER TABLE content_report DROP CONSTRAINT FK_AC190728F37C1D8F');
        $this->addSql('ALTER TABLE content_report DROP CONSTRAINT FK_AC190728E1CFE6F5');
        $this->addSql('DROP TABLE content_report');
    }
}
