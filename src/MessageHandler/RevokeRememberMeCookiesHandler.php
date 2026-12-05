<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use Doctrine\DBAL\Connection;
use SpeedPuzzling\Web\Message\RevokeRememberMeCookies;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler]
final readonly class RevokeRememberMeCookiesHandler
{
    public function __construct(
        private Connection $database,
    ) {
    }

    public function __invoke(RevokeRememberMeCookies $message): void
    {
        // The one write to user_account.remember_me_generation, and on purpose not through the entity (CLAUDE.md's
        // exception for writes that must not go through a loaded object):
        //  - atomic: two sign-outs that overlap (two devices, a double tap) must both count. The entity the request
        //    loaded at its start may be stale, and writing back "that copy + 1" could lose a bump - the cookies issued
        //    between the two sign-outs would stay valid;
        //  - nothing is flushed: if this fails, the EntityManager stays open, so the account deletion that signs out
        //    first (ConfirmAccountDeletionController) still runs;
        //  - lock_timeout: a sign-out never hangs behind a long transaction holding the account row - it fails after
        //    3 s, RevokeRememberMeOnSignOutSubscriber logs it, and the sign-out itself still happens.
        $this->database->executeStatement("SET LOCAL lock_timeout = '3s'");
        $this->database->executeStatement(
            'UPDATE user_account SET remember_me_generation = remember_me_generation + 1 WHERE user_id = :userId',
            ['userId' => $message->userId],
        );
        $this->database->executeStatement('SET LOCAL lock_timeout = DEFAULT');
    }
}
