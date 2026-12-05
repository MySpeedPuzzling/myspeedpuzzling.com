<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * The sign-out generation the remember-me cookie is signed with (RevokeRememberMeOnSignOutSubscriber). A constant
 * default makes the ADD COLUMN a catalogue change only, no table rewrite - but it takes an ACCESS EXCLUSIVE lock on
 * user_account (read on every signed-in request), and waits for the transactions already using the table; lock_timeout
 * caps that wait at 5 s (Version20260930163200), so the deploy fails fast instead of queueing every sign-in behind it.
 */
final class Version20261205083109 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'user_account.remember_me_generation: a sign-out revokes the remember-me cookies issued before it';
    }

    public function up(Schema $schema): void
    {
        $this->addSql("SET LOCAL lock_timeout = '5s'");
        $this->addSql('ALTER TABLE user_account ADD remember_me_generation INT DEFAULT 0 NOT NULL');
        $this->addSql('SET LOCAL lock_timeout = DEFAULT');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE user_account DROP remember_me_generation');
    }
}
