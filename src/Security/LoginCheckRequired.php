<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Security;

use Symfony\Component\Security\Core\Exception\AuthenticationException;

/**
 * Too many wrong passwords lately (PasswordGuessGuard) and no passed Turnstile check with this one: the password was not
 * looked at. The login page shows the check and asks to type it again.
 */
final class LoginCheckRequired extends AuthenticationException
{
    public function getMessageKey(): string
    {
        return 'Invalid credentials.';
    }
}
