<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261222215629 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Referral program: the account remembers who sent the player (pending_referral)';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE pending_referral (source VARCHAR(255) NOT NULL, remembered_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL, id UUID NOT NULL, affiliate_player_id UUID DEFAULT NULL, player_id UUID NOT NULL, PRIMARY KEY (id))');
        $this->addSql('CREATE UNIQUE INDEX UNIQ_F4C4512599E6F5DF ON pending_referral (player_id)');
        $this->addSql('CREATE INDEX IDX_F4C451257820E771 ON pending_referral (affiliate_player_id)');
        $this->addSql('ALTER TABLE pending_referral ADD CONSTRAINT FK_F4C451257820E771 FOREIGN KEY (affiliate_player_id) REFERENCES player (id) ON DELETE CASCADE NOT DEFERRABLE');
        $this->addSql('ALTER TABLE pending_referral ADD CONSTRAINT FK_F4C4512599E6F5DF FOREIGN KEY (player_id) REFERENCES player (id) ON DELETE CASCADE NOT DEFERRABLE');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE pending_referral DROP CONSTRAINT FK_F4C451257820E771');
        $this->addSql('ALTER TABLE pending_referral DROP CONSTRAINT FK_F4C4512599E6F5DF');
        $this->addSql('DROP TABLE pending_referral');
    }
}
