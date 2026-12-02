<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

/**
 * The minimum age for an account, stated by the Terms of Service and the privacy policy (`%min_age%` in their texts) -
 * the app stores ask for it (docs/features/mobile-apps/store/privacy-answers.md P5).
 *
 * PLACEHOLDER until Jan decides between 13, 15 (the Czech age of digital consent) and 16 - change only this line.
 */
final class MinimumAge
{
    public const int YEARS = 15;
}
