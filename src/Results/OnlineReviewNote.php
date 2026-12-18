<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

/**
 * Something the review mentions without asking anybody to look at it (docs/features/online-competitions/venue.md §4) -
 * never a flag: it is shown calmly, not counted on the participant's row, and holds no automatic confirmation.
 */
readonly final class OnlineReviewNote implements \JsonSerializable
{
    // The camera moved to the other device of a pairing (Jan, 2026-12-17) - with the photos around it in the timeline
    public const string CAMERA_MOVED = 'camera_moved';

    public function __construct(
        public string $code,
        // When, on the synced clock
        public int $atMs,
    ) {
    }

    /**
     * @return array{code: string, atMs: int}
     */
    public function jsonSerialize(): array
    {
        return ['code' => $this->code, 'atMs' => $this->atMs];
    }
}
