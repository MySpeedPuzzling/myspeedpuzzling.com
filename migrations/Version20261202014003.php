<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Auto-generated Migration: Please modify to your needs!
 */
final class Version20261202014003 extends AbstractMigration
{
    public function getDescription(): string
    {
        return '';
    }

    public function up(Schema $schema): void
    {
        // this up() migration is auto-generated, please modify it to your needs
        $this->addSql('CREATE TABLE store_notification (outcome VARCHAR(24) DEFAULT NULL, processed_at TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL, id UUID NOT NULL, store VARCHAR(16) NOT NULL, notification_id VARCHAR(128) NOT NULL, type VARCHAR(48) NOT NULL, subtype VARCHAR(48) DEFAULT NULL, environment VARCHAR(16) DEFAULT NULL, store_key VARCHAR(255) DEFAULT NULL, signed_at TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL, received_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL, PRIMARY KEY (id))');
        $this->addSql('CREATE UNIQUE INDEX store_notification_store_id ON store_notification (store, notification_id)');
        $this->addSql('CREATE TABLE store_subscription (account_token UUID DEFAULT NULL, environment VARCHAR(16) NOT NULL, linked_store_key VARCHAR(255) DEFAULT NULL, product_id VARCHAR(128) NOT NULL, base_plan_id VARCHAR(64) DEFAULT NULL, plan VARCHAR(32) DEFAULT NULL, state VARCHAR(24) NOT NULL, auto_renew BOOLEAN NOT NULL, expires_at TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL, grace_expires_at TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL, revoked_at TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL, revocation_reason VARCHAR(32) DEFAULT NULL, ended_seen_at TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL, access_granted_at TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL, offer_phase VARCHAR(24) DEFAULT NULL, offer_ends_at TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL, acknowledged_at TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL, last_snapshot JSONB DEFAULT NULL, started_at TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL, latest_transaction_id VARCHAR(64) DEFAULT NULL, last_event_signed_at TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL, last_synced_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL, shared_ownership BOOLEAN DEFAULT false NOT NULL, conflict VARCHAR(24) DEFAULT NULL, updated_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL, id UUID NOT NULL, store VARCHAR(16) NOT NULL, store_key VARCHAR(255) NOT NULL, created_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL, player_id UUID DEFAULT NULL, replaced_by_id UUID DEFAULT NULL, PRIMARY KEY (id))');
        $this->addSql('CREATE INDEX store_subscription_account_token ON store_subscription (account_token)');
        $this->addSql('CREATE INDEX store_subscription_expires_at ON store_subscription (expires_at)');
        $this->addSql('CREATE UNIQUE INDEX store_subscription_store_key ON store_subscription (store, store_key)');
        $this->addSql('CREATE INDEX IDX_B4AF4FE799E6F5DF ON store_subscription (player_id)');
        $this->addSql('CREATE INDEX IDX_B4AF4FE79AC69B54 ON store_subscription (replaced_by_id)');
        $this->addSql('ALTER TABLE store_subscription ADD CONSTRAINT FK_B4AF4FE799E6F5DF FOREIGN KEY (player_id) REFERENCES player (id) ON DELETE SET NULL NOT DEFERRABLE');
        $this->addSql('ALTER TABLE store_subscription ADD CONSTRAINT FK_B4AF4FE79AC69B54 FOREIGN KEY (replaced_by_id) REFERENCES store_subscription (id) ON DELETE SET NULL NOT DEFERRABLE');
        $this->addSql('ALTER TABLE membership ADD store_subscription_id UUID DEFAULT NULL');
        $this->addSql('ALTER TABLE membership ADD CONSTRAINT FK_86FFD285FB64EE12 FOREIGN KEY (store_subscription_id) REFERENCES store_subscription (id) ON DELETE SET NULL NOT DEFERRABLE');
        $this->addSql('CREATE UNIQUE INDEX UNIQ_86FFD285FB64EE12 ON membership (store_subscription_id)');
        $this->addSql('ALTER TABLE player ADD store_account_token UUID DEFAULT NULL');
        $this->addSql('CREATE UNIQUE INDEX UNIQ_98197A65481BE5D4 ON player (store_account_token)');
    }

    public function down(Schema $schema): void
    {
        // this down() migration is auto-generated, please modify it to your needs
        $this->addSql('ALTER TABLE store_subscription DROP CONSTRAINT FK_B4AF4FE799E6F5DF');
        $this->addSql('ALTER TABLE store_subscription DROP CONSTRAINT FK_B4AF4FE79AC69B54');
        $this->addSql('DROP TABLE store_notification');
        $this->addSql('DROP TABLE store_subscription');
        $this->addSql('ALTER TABLE membership DROP CONSTRAINT FK_86FFD285FB64EE12');
        $this->addSql('DROP INDEX UNIQ_86FFD285FB64EE12');
        $this->addSql('ALTER TABLE membership DROP store_subscription_id');
        $this->addSql('DROP INDEX UNIQ_98197A65481BE5D4');
        $this->addSql('ALTER TABLE player DROP store_account_token');
    }
}
