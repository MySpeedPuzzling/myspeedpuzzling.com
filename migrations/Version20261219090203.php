<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Auto-generated Migration: Please modify to your needs!
 */
final class Version20261219090203 extends AbstractMigration
{
    public function getDescription(): string
    {
        return '';
    }

    public function up(Schema $schema): void
    {
        // this up() migration is auto-generated, please modify it to your needs
        $this->addSql('CREATE TABLE online_slide (position INT NOT NULL, not_before_start BOOLEAN DEFAULT false NOT NULL, id UUID NOT NULL, path VARCHAR(255) NOT NULL, bytes INT NOT NULL, width INT NOT NULL, height INT NOT NULL, added_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL, competition_id UUID NOT NULL, added_by_id UUID DEFAULT NULL, PRIMARY KEY (id))');
        $this->addSql('CREATE INDEX IDX_4D5029BF7B39D312462CE4F5 ON online_slide (competition_id, position)');
        $this->addSql('CREATE INDEX IDX_4D5029BF7B39D312 ON online_slide (competition_id)');
        $this->addSql('CREATE INDEX IDX_4D5029BF55B127A4 ON online_slide (added_by_id)');
        $this->addSql('CREATE TABLE online_stage (scene VARCHAR(16) DEFAULT \'host\' NOT NULL, live BOOLEAN DEFAULT false NOT NULL, on_air JSONB DEFAULT \'[]\' NOT NULL, spotlight JSONB DEFAULT \'[]\' NOT NULL, screen JSONB DEFAULT NULL, version INT DEFAULT 0 NOT NULL, changed_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL, id UUID NOT NULL, day DATE NOT NULL, label VARCHAR(60) DEFAULT NULL, slide_id UUID DEFAULT NULL, changed_by_id UUID DEFAULT NULL, competition_id UUID NOT NULL, PRIMARY KEY (id))');
        $this->addSql('CREATE INDEX IDX_FDC354B47B39D312E5A02990 ON online_stage (competition_id, day)');
        $this->addSql('CREATE INDEX IDX_FDC354B4DD5AFB87 ON online_stage (slide_id)');
        $this->addSql('CREATE INDEX IDX_FDC354B4828AD0A0 ON online_stage (changed_by_id)');
        $this->addSql('CREATE INDEX IDX_FDC354B47B39D312 ON online_stage (competition_id)');
        $this->addSql('ALTER TABLE online_slide ADD CONSTRAINT FK_4D5029BF7B39D312 FOREIGN KEY (competition_id) REFERENCES competition (id) ON DELETE CASCADE NOT DEFERRABLE');
        $this->addSql('ALTER TABLE online_slide ADD CONSTRAINT FK_4D5029BF55B127A4 FOREIGN KEY (added_by_id) REFERENCES player (id) ON DELETE SET NULL NOT DEFERRABLE');
        $this->addSql('ALTER TABLE online_stage ADD CONSTRAINT FK_FDC354B4DD5AFB87 FOREIGN KEY (slide_id) REFERENCES online_slide (id) ON DELETE SET NULL NOT DEFERRABLE');
        $this->addSql('ALTER TABLE online_stage ADD CONSTRAINT FK_FDC354B4828AD0A0 FOREIGN KEY (changed_by_id) REFERENCES player (id) ON DELETE SET NULL NOT DEFERRABLE');
        $this->addSql('ALTER TABLE online_stage ADD CONSTRAINT FK_FDC354B47B39D312 FOREIGN KEY (competition_id) REFERENCES competition (id) ON DELETE CASCADE NOT DEFERRABLE');
    }

    public function down(Schema $schema): void
    {
        // this down() migration is auto-generated, please modify it to your needs
        $this->addSql('ALTER TABLE online_slide DROP CONSTRAINT FK_4D5029BF7B39D312');
        $this->addSql('ALTER TABLE online_slide DROP CONSTRAINT FK_4D5029BF55B127A4');
        $this->addSql('ALTER TABLE online_stage DROP CONSTRAINT FK_FDC354B4DD5AFB87');
        $this->addSql('ALTER TABLE online_stage DROP CONSTRAINT FK_FDC354B4828AD0A0');
        $this->addSql('ALTER TABLE online_stage DROP CONSTRAINT FK_FDC354B47B39D312');
        $this->addSql('DROP TABLE online_slide');
        $this->addSql('DROP TABLE online_stage');
    }
}
