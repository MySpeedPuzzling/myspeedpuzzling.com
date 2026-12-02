<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

use SpeedPuzzling\Web\Services\MessengerMiddleware\HandledOutsideTransaction;

/**
 * WP15: the deleted account's Sign in with Apple refresh tokens are revoked at Apple. Dispatched by DeletePlayerHandler
 * with DispatchAfterCurrentBusStamp - handled synchronously once the deletion has committed (never routed to a queue,
 * so the tokens are not written anywhere), outside any transaction (an HTTP call per token). Best effort: a failing
 * revoke never undoes or blocks the deletion.
 */
readonly final class RevokeAppleSignInTokens implements HandledOutsideTransaction
{
    /**
     * @param list<string> $refreshTokens
     */
    public function __construct(
        public string $playerId,
        #[\SensitiveParameter]
        public array $refreshTokens,
    ) {
    }
}
