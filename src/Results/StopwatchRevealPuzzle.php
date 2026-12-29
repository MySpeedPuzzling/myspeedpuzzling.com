<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

/**
 * One puzzle that a stopwatch start with "Reveal" lets out (SecretRevealPreview::byStopwatchStart()) as the start's page may
 * name it: by its name only when everybody knows it already (RoundSecretPuzzles::atStopwatchStart()).
 */
readonly final class StopwatchRevealPuzzle
{
    public function __construct(
        // Null = "Secret puzzle" without a number
        public null|int $number,
        public null|string $name,
        public null|int $pieces,
        // SecretRevealPreview::SCOPE_*
        public string $scope,
        // Another round still keeps it / its picture secret: the start does not let that out, on this event neither
        public bool $isKept,
        public bool $isPictureKept,
        // Its picture waits for the round's results
        public bool $unboxed,
        // The moment a ticked start has already given it - null = none
        public null|\DateTimeImmutable $revealsAt,
    ) {
    }
}
