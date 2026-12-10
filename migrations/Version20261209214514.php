<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Auto-generated Migration: Please modify to your needs!
 */
final class Version20261209214514 extends AbstractMigration
{
    public function getDescription(): string
    {
        return '';
    }

    public function up(Schema $schema): void
    {
        // this up() migration is auto-generated, please modify it to your needs
        $this->addSql('CREATE TABLE voucher_purchase (refunded_at TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL, id UUID NOT NULL, stripe_checkout_session_id VARCHAR(255) NOT NULL, stripe_payment_intent_id VARCHAR(255) DEFAULT NULL, months INT NOT NULL, quantity INT NOT NULL, amount_total INT NOT NULL, currency VARCHAR(3) NOT NULL, locale VARCHAR(8) NOT NULL, paid_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL, player_id UUID DEFAULT NULL, PRIMARY KEY (id))');
        $this->addSql('CREATE UNIQUE INDEX UNIQ_FFB089B25A18FBC7 ON voucher_purchase (stripe_checkout_session_id)');
        $this->addSql('CREATE INDEX IDX_FFB089B2FC72F97E ON voucher_purchase (stripe_payment_intent_id)');
        $this->addSql('CREATE INDEX IDX_FFB089B299E6F5DF ON voucher_purchase (player_id)');
        $this->addSql('ALTER TABLE voucher_purchase ADD CONSTRAINT FK_FFB089B299E6F5DF FOREIGN KEY (player_id) REFERENCES player (id) ON DELETE SET NULL NOT DEFERRABLE');
        $this->addSql('ALTER TABLE voucher ADD revoked_at TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL');
        $this->addSql('ALTER TABLE voucher ADD purchase_id UUID DEFAULT NULL');
        $this->addSql('ALTER TABLE voucher ADD CONSTRAINT FK_1392A5D8558FBEB9 FOREIGN KEY (purchase_id) REFERENCES voucher_purchase (id) NOT DEFERRABLE');
        $this->addSql('CREATE INDEX IDX_1392A5D8558FBEB9 ON voucher (purchase_id)');
    }

    public function down(Schema $schema): void
    {
        // this down() migration is auto-generated, please modify it to your needs
        $this->addSql('ALTER TABLE voucher_purchase DROP CONSTRAINT FK_FFB089B299E6F5DF');
        $this->addSql('DROP TABLE voucher_purchase');
        $this->addSql('ALTER TABLE voucher DROP CONSTRAINT FK_1392A5D8558FBEB9');
        $this->addSql('DROP INDEX IDX_1392A5D8558FBEB9');
        $this->addSql('ALTER TABLE voucher DROP revoked_at');
        $this->addSql('ALTER TABLE voucher DROP purchase_id');
    }
}
