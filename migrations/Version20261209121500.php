<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Auto-generated Migration: Please modify to your needs!
 */
final class Version20261209121500 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Referral link clicks (docs/features/referral-program.md)';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE referral_click (id UUID NOT NULL, clicked_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL, affiliate_player_id UUID NOT NULL, PRIMARY KEY (id))');
        $this->addSql('CREATE INDEX IDX_D23823AD7820E771DD3CA9E3 ON referral_click (affiliate_player_id, clicked_at)');
        $this->addSql('CREATE INDEX IDX_D23823AD7820E771 ON referral_click (affiliate_player_id)');
        $this->addSql('ALTER TABLE referral_click ADD CONSTRAINT FK_D23823AD7820E771 FOREIGN KEY (affiliate_player_id) REFERENCES player (id) ON DELETE CASCADE NOT DEFERRABLE');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE referral_click DROP CONSTRAINT FK_D23823AD7820E771');
        $this->addSql('DROP TABLE referral_click');
    }
}
