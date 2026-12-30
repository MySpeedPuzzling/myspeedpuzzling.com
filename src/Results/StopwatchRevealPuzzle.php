<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

use SpeedPuzzling\Web\Services\SecretRevealPreview;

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
        // ... kept by no round but by the puzzle's own hide (a placeholder hidden by hand)
        public bool $isKeptBySite,
        // Its picture waits for the round's results
        public bool $unboxed,
        // The moment a ticked start has already given it - null = none
        public null|\DateTimeImmutable $revealsAt,
    ) {
    }

    /**
     * How far it comes out, a translation key - null = on this event, which goes without saying.
     */
    public function scopeKey(): null|string
    {
        return match (true) {
            ($this->isKept || $this->isPictureKept) && $this->isKeptBySite => 'competition_toolkit.secret_puzzles.scope_kept.site',
            $this->isKept => 'competition_toolkit.secret_puzzles.scope_kept.all',
            $this->isPictureKept => 'competition_toolkit.secret_puzzles.scope_kept.picture',
            $this->unboxed => 'competition_toolkit.reveal_stopwatch.scope_unboxed.' . $this->scope,
            $this->scope === SecretRevealPreview::SCOPE_EVENT => null,
            default => 'competition_toolkit.reveal_stopwatch.scope.' . $this->scope,
        };
    }
}
