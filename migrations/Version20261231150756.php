<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Auto-generated Migration: Please modify to your needs!
 */
final class Version20261231150756 extends AbstractMigration
{
    public function getDescription(): string
    {
        return '';
    }

    public function up(Schema $schema): void
    {
        // this up() migration is auto-generated, please modify it to your needs
        $this->addSql('CREATE TABLE quiet_notice_answer (id UUID NOT NULL, notice VARCHAR(32) NOT NULL, is_on BOOLEAN NOT NULL, answered_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL, player_id UUID NOT NULL, PRIMARY KEY (id))');
        $this->addSql('CREATE UNIQUE INDEX UNIQ_7AFF147299E6F5DF480D45C2 ON quiet_notice_answer (player_id, notice)');
        $this->addSql('CREATE INDEX IDX_7AFF147299E6F5DF ON quiet_notice_answer (player_id)');
        $this->addSql('CREATE TABLE told_wishlist_offer (id UUID NOT NULL, puzzle_id UUID NOT NULL, told_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL, player_id UUID NOT NULL, seller_id UUID NOT NULL, listing_id UUID DEFAULT NULL, notification_id UUID DEFAULT NULL, PRIMARY KEY (id))');
        $this->addSql('CREATE INDEX IDX_274E467299E6F5DF ON told_wishlist_offer (player_id)');
        $this->addSql('CREATE INDEX IDX_274E46728DE820D9 ON told_wishlist_offer (seller_id)');
        $this->addSql('CREATE INDEX IDX_274E4672D4619D1A ON told_wishlist_offer (listing_id)');
        $this->addSql('CREATE INDEX IDX_274E4672EF1A9D84 ON told_wishlist_offer (notification_id)');
        $this->addSql('ALTER TABLE quiet_notice_answer ADD CONSTRAINT FK_7AFF147299E6F5DF FOREIGN KEY (player_id) REFERENCES player (id) ON DELETE CASCADE NOT DEFERRABLE');
        $this->addSql('ALTER TABLE told_wishlist_offer ADD CONSTRAINT FK_274E467299E6F5DF FOREIGN KEY (player_id) REFERENCES player (id) ON DELETE CASCADE NOT DEFERRABLE');
        $this->addSql('ALTER TABLE told_wishlist_offer ADD CONSTRAINT FK_274E46728DE820D9 FOREIGN KEY (seller_id) REFERENCES player (id) ON DELETE CASCADE NOT DEFERRABLE');
        $this->addSql('ALTER TABLE told_wishlist_offer ADD CONSTRAINT FK_274E4672D4619D1A FOREIGN KEY (listing_id) REFERENCES sell_swap_list_item (id) ON DELETE SET NULL NOT DEFERRABLE');
        $this->addSql('ALTER TABLE told_wishlist_offer ADD CONSTRAINT FK_274E4672EF1A9D84 FOREIGN KEY (notification_id) REFERENCES notification (id) ON DELETE SET NULL NOT DEFERRABLE');
    }

    public function down(Schema $schema): void
    {
        // this down() migration is auto-generated, please modify it to your needs
        $this->addSql('ALTER TABLE quiet_notice_answer DROP CONSTRAINT FK_7AFF147299E6F5DF');
        $this->addSql('ALTER TABLE told_wishlist_offer DROP CONSTRAINT FK_274E467299E6F5DF');
        $this->addSql('ALTER TABLE told_wishlist_offer DROP CONSTRAINT FK_274E46728DE820D9');
        $this->addSql('ALTER TABLE told_wishlist_offer DROP CONSTRAINT FK_274E4672D4619D1A');
        $this->addSql('ALTER TABLE told_wishlist_offer DROP CONSTRAINT FK_274E4672EF1A9D84');
        $this->addSql('DROP TABLE quiet_notice_answer');
        $this->addSql('DROP TABLE told_wishlist_offer');
    }
}
