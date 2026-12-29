<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

use DateTimeImmutable;
use SpeedPuzzling\Web\Services\SuspiciousTimes\SuspiciousTimeClassifier;

/**
 * The bar in force for a time raised as too slow (docs/features/suspicious-time-review.md, "Too slow: the others and the
 * bar"): from how many times slower the rule that raised it says so, or from the puzzle's own threshold when a moderator
 * set a higher one ("a hard puzzle"). The numbers are the classifier's constants, never typed again.
 */
readonly final class SlowTimeBar
{
    private function __construct(
        // The rule that raised the time - what it is slower than: the prediction, the player's usual time, most puzzlers
        public SuspiciousTimeReasonCode $rule,
        public float $times,
        // When the puzzle's own threshold was set - null while the rule's usual bar is in force
        public null|DateTimeImmutable $setAt,
    ) {
    }

    /**
     * Null for a time no slow rule raised (a fast one, or one flagged by hand).
     *
     * @param list<SuspiciousTimeReason> $reasons
     */
    public static function inForce(array $reasons, null|float $slowThreshold, null|DateTimeImmutable $slowThresholdSetAt): null|self
    {
        foreach ($reasons as $reason) {
            $usual = SuspiciousTimeClassifier::slowRuleRatio($reason->code);

            if ($usual === null) {
                continue;
            }

            return $slowThreshold !== null && $slowThreshold > $usual
                ? new self($reason->code, $slowThreshold, $slowThresholdSetAt)
                : new self($reason->code, $usual, null);
        }

        return null;
    }

    public function isThePuzzlesOwn(): bool
    {
        return $this->setAt !== null;
    }
}
