<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

/**
 * The accounts Apple's and Google's reviewers (and Google Play's test robot) sign in with -
 * docs/features/mobile-apps/releasing.md "Store review demo accounts"
 */
final class StoreReviewAccount
{
    private const array EMAILS = [
        'app-review@myspeedpuzzling.com',
        'app-review-expired@myspeedpuzzling.com',
        'app-review-new@myspeedpuzzling.com',
        'play-review@myspeedpuzzling.com',
    ];

    public static function is(string $email): bool
    {
        return in_array(mb_strtolower(trim($email)), self::EMAILS, true);
    }
}
