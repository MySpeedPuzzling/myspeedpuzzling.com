<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\OnlineRounds;

use DateTimeImmutable;
use SpeedPuzzling\Web\Entity\CompetitionRoundPuzzle;
use SpeedPuzzling\Web\Query\RoundPuzzlesVisibleNow;
use SpeedPuzzling\Web\Results\OnlineRoundPuzzleNow;
use SpeedPuzzling\Web\Twig\ImageThumbnailTwigExtension;
use SpeedPuzzling\Web\Value\RoundClock;

/**
 * The puzzle at GO (docs/features/online-competitions/join-link.md §3.5): what of an online round's one puzzle a
 * participant's page shows now - read through RoundPuzzlesVisibleNow only, the public rule every competition surface
 * follows (secret reveal, hide entirely / picture only, the puzzle's own embargo, unboxed pictures), never from the
 * puzzle row. The picture goes through the images proxy like on the public puzzle pages, never a storage URL. One
 * statement.
 *
 * The participant state (OnlineRoundState) and the heartbeat's cached hashes (OnlineAccessLight) both take their state
 * hash from here - they must agree, or every phone would fetch its state on every beat.
 */
readonly final class OnlineRoundPuzzle
{
    public const string IMAGE_PRESET = 'puzzle_medium';

    public function __construct(
        private RoundPuzzlesVisibleNow $roundPuzzlesVisibleNow,
        private ImageThumbnailTwigExtension $imageThumbnail,
    ) {
    }

    public function forRound(string $roundId, DateTimeImmutable $now): OnlineRoundPuzzleNow
    {
        $visibleNow = $this->roundPuzzlesVisibleNow->forRound($roundId, $now);

        // Several puzzles (a pick round, a block of challenges) or none: nothing - the page shows no puzzle
        if (count($visibleNow->slots) !== 1) {
            return OnlineRoundPuzzleNow::nothing();
        }

        $slot = $visibleNow->slots[0];
        $visible = $slot->puzzle;

        if ($visible === null) {
            return new OnlineRoundPuzzleNow(
                puzzle: null,
                heldBack: OnlineRoundPuzzleNow::HELD_NAME,
                revealsAtMs: self::knownMoment($slot->revealsAt === null ? null : RoundClock::milliseconds($slot->revealsAt)),
                // Its piece count only - never its name, brand, picture, codes or ids (join-link.md §3.5)
                hiddenPieces: $slot->piecesWhileHidden,
            );
        }

        $imageShown = $visible->imageHidden === false && $visible->puzzleImage !== null;
        // A picture an unboxed round keeps until its results are published is no reveal's business
        $imageHeld = $visible->imageHidden && $visible->pictureWaitsForResults === false;

        return new OnlineRoundPuzzleNow(
            puzzle: [
                'name' => $visible->puzzleName,
                'brand' => $visible->manufacturerName,
                'pieces' => $visible->piecesCount,
                'imageUrl' => $imageShown ? $this->imageThumbnail->thumbnailUrl($visible->puzzleImage, self::IMAGE_PRESET) : null,
            ],
            heldBack: $imageHeld ? OnlineRoundPuzzleNow::HELD_IMAGE : null,
            revealsAtMs: $imageHeld ? self::knownMoment($visibleNow->nextRevealAtMs) : null,
        );
    }

    /**
     * A puzzle created for the round keeps its site-wide hide dates at a far-future stand-in while a manual or stopwatch
     * reveal waits (CompetitionRoundPuzzle::HIDDEN_UNTIL_REVEALED) - no moment anybody can wait for: unknown
     */
    private static function knownMoment(null|int $momentMs): null|int
    {
        if ($momentMs === null || $momentMs >= RoundClock::milliseconds(new DateTimeImmutable(CompetitionRoundPuzzle::HIDDEN_UNTIL_REVEALED))) {
            return null;
        }

        return $momentMs;
    }
}
