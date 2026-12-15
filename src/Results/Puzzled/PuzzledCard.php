<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results\Puzzled;

/**
 * A "Puzzled" share image to serve (PuzzledCards::get()). `complete` = every cover its facts name was read; false: storage
 * failed to give one and a colour tile stands in - fine to show, never for a browser or a proxy to keep.
 */
readonly final class PuzzledCard
{
    public function __construct(
        public string $content,
        public bool $complete,
    ) {
    }
}
