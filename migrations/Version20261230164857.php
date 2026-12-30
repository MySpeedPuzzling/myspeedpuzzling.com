<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Auto-generated Migration: Please modify to your needs!
 */
final class Version20261230164857 extends AbstractMigration
{
    public function getDescription(): string
    {
        return '';
    }

    public function up(Schema $schema): void
    {
        // this up() migration is auto-generated, please modify it to your needs
        $this->addSql('CREATE TABLE competition_registration_name_declined (id UUID NOT NULL, declined_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL, competition_id UUID NOT NULL, named_by_id UUID NOT NULL, player_id UUID NOT NULL, PRIMARY KEY (id))');
        $this->addSql('CREATE UNIQUE INDEX competition_registration_name_declined_unique ON competition_registration_name_declined (competition_id, named_by_id, player_id)');
        $this->addSql('CREATE INDEX IDX_FFF067197B39D312 ON competition_registration_name_declined (competition_id)');
        $this->addSql('CREATE INDEX IDX_FFF067198CC3AE7D ON competition_registration_name_declined (named_by_id)');
        $this->addSql('CREATE INDEX IDX_FFF0671999E6F5DF ON competition_registration_name_declined (player_id)');
        $this->addSql('ALTER TABLE competition_registration_name_declined ADD CONSTRAINT FK_FFF067197B39D312 FOREIGN KEY (competition_id) REFERENCES competition (id) ON DELETE CASCADE NOT DEFERRABLE');
        $this->addSql('ALTER TABLE competition_registration_name_declined ADD CONSTRAINT FK_FFF067198CC3AE7D FOREIGN KEY (named_by_id) REFERENCES player (id) ON DELETE CASCADE NOT DEFERRABLE');
        $this->addSql('ALTER TABLE competition_registration_name_declined ADD CONSTRAINT FK_FFF0671999E6F5DF FOREIGN KEY (player_id) REFERENCES player (id) ON DELETE CASCADE NOT DEFERRABLE');
    }

    public function down(Schema $schema): void
    {
        // this down() migration is auto-generated, please modify it to your needs
        $this->addSql('ALTER TABLE competition_registration_name_declined DROP CONSTRAINT FK_FFF067197B39D312');
        $this->addSql('ALTER TABLE competition_registration_name_declined DROP CONSTRAINT FK_FFF067198CC3AE7D');
        $this->addSql('ALTER TABLE competition_registration_name_declined DROP CONSTRAINT FK_FFF0671999E6F5DF');
        $this->addSql('DROP TABLE competition_registration_name_declined');
    }
}
