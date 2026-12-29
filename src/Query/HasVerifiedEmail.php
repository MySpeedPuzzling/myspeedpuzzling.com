<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Query;

use Doctrine\DBAL\Connection;

/**
 * Whether a player proved that the e-mail address of their account is theirs: by a link from our mail or by a sign-in
 * provider. A player without an account of their own is a no.
 */
readonly final class HasVerifiedEmail
{
    public function __construct(
        private Connection $database,
    ) {
    }

    public function check(string $playerId): bool
    {
        return $this->database->executeQuery(<<<SQL
SELECT 1
FROM player
INNER JOIN user_account ON user_account.user_id = player.user_id
WHERE player.id = :playerId
    AND user_account.email_verified_at IS NOT NULL
SQL, ['playerId' => $playerId])->fetchOne() !== false;
    }
}
