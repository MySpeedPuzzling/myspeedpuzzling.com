<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Auto-generated Migration: Please modify to your needs!
 */
final class Version20261224004529 extends AbstractMigration
{
    public function getDescription(): string
    {
        return '';
    }

    public function up(Schema $schema): void
    {
        // this up() migration is auto-generated, please modify it to your needs
        $this->addSql('CREATE TABLE online_broadcast_seat (removed_at TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL, id UUID NOT NULL, day DATE NOT NULL, label VARCHAR(60) NOT NULL, token_hash VARCHAR(64) DEFAULT NULL, public_id VARCHAR(32) NOT NULL, created_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL, competition_id UUID NOT NULL, host_id UUID DEFAULT NULL, PRIMARY KEY (id))');
        $this->addSql('CREATE UNIQUE INDEX UNIQ_51CDAE33B5B48B91 ON online_broadcast_seat (public_id)');
        $this->addSql('CREATE INDEX IDX_51CDAE337B39D312E5A02990 ON online_broadcast_seat (competition_id, day)');
        $this->addSql('CREATE INDEX IDX_51CDAE337B39D312 ON online_broadcast_seat (competition_id)');
        $this->addSql('CREATE INDEX IDX_51CDAE331FB8D185 ON online_broadcast_seat (host_id)');
        $this->addSql('CREATE TABLE online_stage_settings (spectators_allowed BOOLEAN DEFAULT false NOT NULL, broadcast_enabled BOOLEAN DEFAULT false NOT NULL, stage_screen_share BOOLEAN DEFAULT false NOT NULL, broadcast_enabled_at TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL, program_token_hash VARCHAR(64) DEFAULT NULL, program_token_created_at TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL, youtube_url VARCHAR(255) DEFAULT NULL, changed_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL, id UUID NOT NULL, changed_by_id UUID DEFAULT NULL, competition_id UUID NOT NULL, PRIMARY KEY (id))');
        $this->addSql('CREATE UNIQUE INDEX UNIQ_5B9806D97B39D312 ON online_stage_settings (competition_id)');
        $this->addSql('CREATE INDEX IDX_5B9806D9828AD0A0 ON online_stage_settings (changed_by_id)');
        $this->addSql('ALTER TABLE online_broadcast_seat ADD CONSTRAINT FK_51CDAE337B39D312 FOREIGN KEY (competition_id) REFERENCES competition (id) ON DELETE CASCADE NOT DEFERRABLE');
        $this->addSql('ALTER TABLE online_broadcast_seat ADD CONSTRAINT FK_51CDAE331FB8D185 FOREIGN KEY (host_id) REFERENCES player (id) ON DELETE CASCADE NOT DEFERRABLE');
        $this->addSql('ALTER TABLE online_stage_settings ADD CONSTRAINT FK_5B9806D9828AD0A0 FOREIGN KEY (changed_by_id) REFERENCES player (id) ON DELETE SET NULL NOT DEFERRABLE');
        $this->addSql('ALTER TABLE online_stage_settings ADD CONSTRAINT FK_5B9806D97B39D312 FOREIGN KEY (competition_id) REFERENCES competition (id) ON DELETE CASCADE NOT DEFERRABLE');
        $this->addSql('DROP INDEX idx_fdc354b47b39d312e5a02990');
        $this->addSql('ALTER TABLE online_stage ADD overlays JSONB DEFAULT \'{}\' NOT NULL');
        $this->addSql('ALTER TABLE online_stage ADD kind VARCHAR(16) DEFAULT \'stage\' NOT NULL');
        $this->addSql('CREATE INDEX IDX_FDC354B47B39D312E5A029903BC4BCD9 ON online_stage (competition_id, day, kind)');
    }

    public function down(Schema $schema): void
    {
        // this down() migration is auto-generated, please modify it to your needs
        $this->addSql('ALTER TABLE online_broadcast_seat DROP CONSTRAINT FK_51CDAE337B39D312');
        $this->addSql('ALTER TABLE online_broadcast_seat DROP CONSTRAINT FK_51CDAE331FB8D185');
        $this->addSql('ALTER TABLE online_stage_settings DROP CONSTRAINT FK_5B9806D9828AD0A0');
        $this->addSql('ALTER TABLE online_stage_settings DROP CONSTRAINT FK_5B9806D97B39D312');
        $this->addSql('DROP TABLE online_broadcast_seat');
        $this->addSql('DROP TABLE online_stage_settings');
        $this->addSql('DROP INDEX IDX_FDC354B47B39D312E5A029903BC4BCD9');
        $this->addSql('ALTER TABLE online_stage DROP overlays');
        $this->addSql('ALTER TABLE online_stage DROP kind');
        $this->addSql('CREATE INDEX idx_fdc354b47b39d312e5a02990 ON online_stage (competition_id, day)');
    }
}
