<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

use SpeedPuzzling\Web\Results\PlayerProfile;

/**
 * The people of a pair/team time being typed, for Services\SuspiciousTimes\GroupTimeExpectation: whoever fills the form in
 * and the form's co-puzzlers.
 */
readonly final class SuspicionGroupEntry
{
    /**
     * @param list<string> $coPuzzlers one person each: "#CODE" or a guest's name (SuspiciousTimeFormCheck::coPuzzlers())
     */
    public function __construct(
        public PlayerProfile $viewer,
        public array $coPuzzlers,
        // The model predicts boxed solves only
        public bool $unboxed,
    ) {
    }
}
