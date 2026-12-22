<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Api\V1;

use ApiPlatform\Metadata\ApiProperty;
use SpeedPuzzling\Web\Services\Api\ApiImageUrl;

/**
 * One puzzle of a managed round as its organisers see it on the round puzzles page - the secret ones included
 * (docs/features/api/README.md "Competition management"). Only ever in the answers of the competition management
 * operations, which only the competition's organisers reach.
 */
final class ManagedRoundPuzzleResponse
{
    public function __construct(
        // The id "Reveal now" and the stopwatch's expected list take
        public string $roundPuzzleId,
        public string $puzzleId,
        public string $name,
        public int $piecesCount,
        #[ApiProperty(description: ApiImageUrl::PATH_DESCRIPTION, deprecationReason: ApiImageUrl::PATH_DEPRECATION)]
        public null|string $image,
        #[ApiProperty(description: ApiImageUrl::URL_DESCRIPTION)]
        public null|string $imageUrl,
        public null|string $manufacturerName,
        // The organiser's order, 1..N, and the label judges and competitors see before the reveal
        public int $position,
        public string $label,
        // The round keeps the puzzle secret until its reveal (hide_until_round_starts)
        public bool $secret,
        // entirely | image_only | null (not secret)
        public null|string $hideMode,
        // automatic | scheduled | manual | stopwatch
        public string $revealMode,
        // This round's reveal moment (ISO 8601) - null = none yet (manual, or waiting for the stopwatch start)
        public null|string $revealsAt,
        // This round still keeps it secret right now
        public bool $hidden,
        // A stopwatch start with reveal_puzzles: true reveals it
        public bool $waitsForStopwatchStart,
        // What is effectively true right now: not_secret | revealed | hidden | image_hidden
        public string $status,
        public null|string $statusUntil,
        // Another round keeps it hidden on the rest of the site longer: "Reveal now" lets it out on this round only
        // (confirm_held_by_another_round: true)
        public bool $heldByAnotherRound,
    ) {
    }
}
