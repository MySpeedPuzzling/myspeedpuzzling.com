<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

/**
 * A sign-out: every remember-me cookie the account was issued until now stops signing anybody in
 * (RevokeRememberMeOnSignOutSubscriber, UserAccount::revokeRememberMeCookies()).
 */
readonly final class RevokeRememberMeCookies
{
    public function __construct(
        public string $userId,
    ) {
    }
}
