<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Auto-generated Migration: Please modify to your needs!
 */
final class Version20261223025238 extends AbstractMigration
{
    public function getDescription(): string
    {
        return '';
    }

    public function up(Schema $schema): void
    {
        // this up() migration is auto-generated, please modify it to your needs
        $this->addSql('CREATE TABLE collection_librarian (id UUID NOT NULL, added_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL, collection_id UUID NOT NULL, player_id UUID NOT NULL, PRIMARY KEY (id))');
        $this->addSql('CREATE INDEX IDX_1B9F4C1699E6F5DF ON collection_librarian (player_id)');
        $this->addSql('CREATE UNIQUE INDEX UNIQ_1B9F4C16514956FD99E6F5DF ON collection_librarian (collection_id, player_id)');
        // Doctrine's index on collection_id is left out: the unique index leads with it (.claude/rules/database.md)
        $this->addSql('ALTER TABLE collection_librarian ADD CONSTRAINT FK_1B9F4C16514956FD FOREIGN KEY (collection_id) REFERENCES collection (id) ON DELETE CASCADE NOT DEFERRABLE');
        $this->addSql('ALTER TABLE collection_librarian ADD CONSTRAINT FK_1B9F4C1699E6F5DF FOREIGN KEY (player_id) REFERENCES player (id) ON DELETE CASCADE NOT DEFERRABLE');
        $this->addSql('ALTER TABLE lent_puzzle ADD collection_id UUID DEFAULT NULL');
        $this->addSql('ALTER TABLE lent_puzzle ADD CONSTRAINT FK_FCC55859514956FD FOREIGN KEY (collection_id) REFERENCES collection (id) ON DELETE SET NULL NOT DEFERRABLE');
        // NULL on every player's loan: partial in place of Doctrine's full index (.claude/rules/database.md)
        $this->addSql('CREATE INDEX custom_lent_puzzle_fk_collection ON lent_puzzle (collection_id) WHERE collection_id IS NOT NULL');
        $this->addSql('ALTER TABLE lent_puzzle_transfer ADD collection_id UUID DEFAULT NULL');
        $this->addSql('ALTER TABLE lent_puzzle_transfer ADD CONSTRAINT FK_CAB390B0514956FD FOREIGN KEY (collection_id) REFERENCES collection (id) ON DELETE SET NULL NOT DEFERRABLE');
        // The same for its history
        $this->addSql('CREATE INDEX custom_lent_puzzle_transfer_fk_collection ON lent_puzzle_transfer (collection_id) WHERE collection_id IS NOT NULL');
    }

    public function down(Schema $schema): void
    {
        // this down() migration is auto-generated, please modify it to your needs
        $this->addSql('ALTER TABLE collection_librarian DROP CONSTRAINT FK_1B9F4C16514956FD');
        $this->addSql('ALTER TABLE collection_librarian DROP CONSTRAINT FK_1B9F4C1699E6F5DF');
        $this->addSql('DROP TABLE collection_librarian');
        $this->addSql('ALTER TABLE lent_puzzle DROP CONSTRAINT FK_FCC55859514956FD');
        $this->addSql('DROP INDEX custom_lent_puzzle_fk_collection');
        $this->addSql('ALTER TABLE lent_puzzle DROP collection_id');
        $this->addSql('ALTER TABLE lent_puzzle_transfer DROP CONSTRAINT FK_CAB390B0514956FD');
        $this->addSql('DROP INDEX custom_lent_puzzle_transfer_fk_collection');
        $this->addSql('ALTER TABLE lent_puzzle_transfer DROP collection_id');
    }
}
