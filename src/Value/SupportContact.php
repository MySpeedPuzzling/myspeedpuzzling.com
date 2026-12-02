<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

/**
 * The addresses the Support page (`contact` route, also the stores' support URL) and the legal texts give people.
 * Split as in the FAQ: general questions to the footer's address, account / sign-in / personal data to the one the
 * privacy policy names. Jan to confirm (2026-12-02) - one line each to change.
 */
final class SupportContact
{
    public const string GENERAL_EMAIL = 'simona@speedpuzzling.cz';

    public const string ACCOUNT_EMAIL = 'jan@myspeedpuzzling.com';
}
