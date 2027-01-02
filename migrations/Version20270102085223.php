<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Auto-generated Migration: Please modify to your needs!
 */
final class Version20270102085223 extends AbstractMigration
{
    public function getDescription(): string
    {
        return '';
    }

    public function up(Schema $schema): void
    {
        // this up() migration is auto-generated, please modify it to your needs
        $this->addSql('ALTER TABLE stopwatch ADD tap_id UUID DEFAULT NULL');
        $this->addSql('ALTER TABLE stopwatch ADD tap_before UUID DEFAULT NULL');
        $this->addSql('ALTER TABLE stopwatch ADD tapped_at_ms BIGINT DEFAULT NULL');
        $this->addSql('ALTER TABLE stopwatch ADD tap_late_ms INT DEFAULT NULL');
        $this->addSql('ALTER TABLE stopwatch ADD saved_time_id UUID DEFAULT NULL');
        $this->addSql('ALTER TABLE stopwatch ADD tapped_by_id UUID DEFAULT NULL');
        $this->addSql('ALTER TABLE stopwatch ADD saved_by_id UUID DEFAULT NULL');
        $this->addSql('ALTER TABLE stopwatch ADD CONSTRAINT FK_E7C8F822BDC6D843 FOREIGN KEY (tapped_by_id) REFERENCES player (id) ON DELETE SET NULL NOT DEFERRABLE');
        $this->addSql('ALTER TABLE stopwatch ADD CONSTRAINT FK_E7C8F822C734FB1D FOREIGN KEY (saved_by_id) REFERENCES player (id) ON DELETE SET NULL NOT DEFERRABLE');
        $this->addSql('CREATE INDEX IDX_E7C8F822BDC6D843 ON stopwatch (tapped_by_id)');
        $this->addSql('CREATE INDEX IDX_E7C8F822C734FB1D ON stopwatch (saved_by_id)');
    }

    public function down(Schema $schema): void
    {
        // this down() migration is auto-generated, please modify it to your needs
        $this->addSql('ALTER TABLE stopwatch DROP CONSTRAINT FK_E7C8F822BDC6D843');
        $this->addSql('ALTER TABLE stopwatch DROP CONSTRAINT FK_E7C8F822C734FB1D');
        $this->addSql('DROP INDEX IDX_E7C8F822BDC6D843');
        $this->addSql('DROP INDEX IDX_E7C8F822C734FB1D');
        $this->addSql('ALTER TABLE stopwatch DROP tap_id');
        $this->addSql('ALTER TABLE stopwatch DROP tap_before');
        $this->addSql('ALTER TABLE stopwatch DROP tapped_at_ms');
        $this->addSql('ALTER TABLE stopwatch DROP tap_late_ms');
        $this->addSql('ALTER TABLE stopwatch DROP saved_time_id');
        $this->addSql('ALTER TABLE stopwatch DROP tapped_by_id');
        $this->addSql('ALTER TABLE stopwatch DROP saved_by_id');
    }
}
