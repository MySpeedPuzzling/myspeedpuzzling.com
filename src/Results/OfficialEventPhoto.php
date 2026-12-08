<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

/**
 * One photo of an event's Official tab (docs/features/galleries.md §3.3, E2) - the event's own, credited to nobody: the
 * row carries no uploader. `$held` = uploaded while a round kept a puzzle's picture back and still held now
 * (EventPhotosHold) - only ever true in the team's view, whose tile then says "Shown to everybody once every puzzle is
 * revealed".
 */
readonly final class OfficialEventPhoto
{
    public function __construct(
        public string $id,
        public string $path,
        public bool $held,
    ) {
    }
}
