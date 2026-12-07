<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

/**
 * How many photos of a puzzle's / a player's results are shown to the viewer in the photo rows
 * (docs/features/result-photos.md "As built: phase 3"), and a stamp of exactly what the rows would show: the strip's
 * frame URL carries it, so a changed strip is a new URL - the apps' refresh reloads a loaded frame whose URL changed.
 */
readonly final class SharedResultPhotosSummary
{
    public function __construct(
        public int $count,
        public string $version,
    ) {
    }

    public static function none(): self
    {
        return new self(0, '');
    }

    public function hasAny(): bool
    {
        return $this->count > 0;
    }
}
