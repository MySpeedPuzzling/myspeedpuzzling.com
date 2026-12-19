<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Auto-generated Migration: Please modify to your needs!
 */
final class Version20261219143548 extends AbstractMigration
{
    public function getDescription(): string
    {
        return '';
    }

    public function up(Schema $schema): void
    {
        // this up() migration is auto-generated, please modify it to your needs
        $this->addSql('CREATE TABLE exchange_rate (id UUID NOT NULL, day DATE NOT NULL, currency VARCHAR(3) NOT NULL, czk_per_unit NUMERIC(14, 6) NOT NULL, PRIMARY KEY (id))');
        $this->addSql('CREATE UNIQUE INDEX UNIQ_E9521FABE5A029906956883F ON exchange_rate (day, currency)');
        $this->addSql('CREATE TABLE revenue_payment (id UUID NOT NULL, external_id VARCHAR(128) NOT NULL, source VARCHAR(16) NOT NULL, platform VARCHAR(10) NOT NULL, kind VARCHAR(16) NOT NULL, paid_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL, amount INT NOT NULL, currency VARCHAR(3) NOT NULL, amount_czk INT NOT NULL, fee_czk INT NOT NULL, billing_interval VARCHAR(8) DEFAULT NULL, subscription_ref VARCHAR(128) DEFAULT NULL, charge_ref VARCHAR(128) DEFAULT NULL, recorded_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL, player_id UUID DEFAULT NULL, PRIMARY KEY (id))');
        $this->addSql('CREATE UNIQUE INDEX UNIQ_A3E3BCCF9F75D7B0 ON revenue_payment (external_id)');
        $this->addSql('CREATE INDEX IDX_A3E3BCCFDEA4208C ON revenue_payment (paid_at)');
        $this->addSql('CREATE INDEX IDX_A3E3BCCFF044D048 ON revenue_payment (subscription_ref)');
        $this->addSql('CREATE INDEX IDX_A3E3BCCF99E6F5DF ON revenue_payment (player_id)');
        $this->addSql('CREATE TABLE stripe_subscription_record (id UUID NOT NULL, stripe_subscription_id VARCHAR(64) NOT NULL, stripe_customer_id VARCHAR(64) NOT NULL, status VARCHAR(24) NOT NULL, price_lookup_key VARCHAR(64) DEFAULT NULL, billing_interval VARCHAR(8) NOT NULL, unit_amount INT NOT NULL, currency VARCHAR(3) NOT NULL, discount_percent SMALLINT NOT NULL, started_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL, trial_ends_at TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL, cancelling BOOLEAN NOT NULL, canceled_at TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL, ended_at TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL, synced_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL, player_id UUID DEFAULT NULL, PRIMARY KEY (id))');
        $this->addSql('CREATE UNIQUE INDEX UNIQ_D2B74D15B5DBB761 ON stripe_subscription_record (stripe_subscription_id)');
        $this->addSql('CREATE INDEX IDX_D2B74D1599E6F5DF ON stripe_subscription_record (player_id)');
        $this->addSql('ALTER TABLE revenue_payment ADD CONSTRAINT FK_A3E3BCCF99E6F5DF FOREIGN KEY (player_id) REFERENCES player (id) ON DELETE SET NULL NOT DEFERRABLE');
        $this->addSql('ALTER TABLE stripe_subscription_record ADD CONSTRAINT FK_D2B74D1599E6F5DF FOREIGN KEY (player_id) REFERENCES player (id) ON DELETE SET NULL NOT DEFERRABLE');
    }

    public function down(Schema $schema): void
    {
        // this down() migration is auto-generated, please modify it to your needs
        $this->addSql('ALTER TABLE revenue_payment DROP CONSTRAINT FK_A3E3BCCF99E6F5DF');
        $this->addSql('ALTER TABLE stripe_subscription_record DROP CONSTRAINT FK_D2B74D1599E6F5DF');
        $this->addSql('DROP TABLE exchange_rate');
        $this->addSql('DROP TABLE revenue_payment');
        $this->addSql('DROP TABLE stripe_subscription_record');
    }
}
