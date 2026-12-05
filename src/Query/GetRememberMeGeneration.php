<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Query;

use Doctrine\DBAL\Connection;
use Ramsey\Uuid\UuidInterface;

/**
 * The account's sign-out generation as committed right now - not the copy the request loaded when it started
 * (RememberMeSignInRaceGuard).
 */
readonly final class GetRememberMeGeneration
{
    public function __construct(
        private Connection $database,
    ) {
    }

    /**
     * Null when the account is gone.
     */
    public function current(UuidInterface $userAccountId): null|int
    {
        $generation = $this->database->fetchOne(
            'SELECT remember_me_generation FROM user_account WHERE id = :id',
            ['id' => $userAccountId->toString()],
        );

        return is_numeric($generation) ? (int) $generation : null;
    }
}
