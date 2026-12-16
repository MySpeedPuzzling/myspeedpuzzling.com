<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

/**
 * The top of the result page (docs/features/result-page.md), decided by RecapHeroBuilder: which words greet the player
 * and which facts stand under the time. The template only prints and translates.
 */
readonly final class RecapHero
{
    /** Never more: they stand side by side on the narrowest phone */
    public const int MAX_FACTS = 3;

    /**
     * @param list<RecapHeroFact> $facts
     */
    public function __construct(
        // result_page.say.<say>.headline / .line
        public string $say,
        public array $facts,
        // Seconds faster than the try before, for the player's own eyes
        public null|int $fasterThanLastTry,
        // Tries of this puzzle with a time, this one included
        public int $tries,
    ) {
    }

    public function hasRoomForFacts(): bool
    {
        return count($this->facts) < self::MAX_FACTS;
    }

    /**
     * @param list<RecapHeroFact> $facts
     */
    public function withMoreFacts(array $facts): self
    {
        return new self($this->say, array_slice([...$this->facts, ...$facts], 0, self::MAX_FACTS), $this->fasterThanLastTry, $this->tries);
    }
}
