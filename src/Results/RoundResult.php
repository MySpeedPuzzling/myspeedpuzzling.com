<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

use DateTimeImmutable;
use SpeedPuzzling\Web\Value\DatePrecision;
use SpeedPuzzling\Web\Value\RoundResultStatus;
use SpeedPuzzling\Web\Value\TimeGap;

readonly final class RoundResult
{
    /**
     * @param non-empty-list<RoundResultPlayer> $players
     */
    public function __construct(
        public string $timeId,
        public string $puzzleId,
        public array $players,
        public RoundResultStatus $status,
        public null|int $seconds,
        public null|int $piecesPlaced,
        public null|int $finishedLaterSeconds,
        public null|DateTimeImmutable $finishedAt,
        // Name of the pair/team, when it has one - an imported event result nobody has claimed yet is shown by it
        public null|string $teamName = null,
        // From the organizer's results sheet - the event's official results (docs/features/event-results-import/)
        public bool $fromOrganizer = false,
        // Its official place among the organizer's results (finished ones only); null for every other result
        public null|int $rank = null,
        // How far behind among the organizer's ranked results; null for every other result
        public null|TimeGap $gap = null,
        // How exactly the solve day is known (date-precision.md): a day, or only its month or year
        public DatePrecision $datePrecision = DatePrecision::Day,
        // A relay team (docs/features/event-results-import/solo-and-relays.md §2): its total of every puzzle of the round
        // in $seconds, $timeId its first result (claims go through it), $puzzleId the round's first puzzle
        public null|string $relayResultId = null,
        // An unfinished result's time limit - its PPM (UnfinishedPace)
        public null|int $timeLimitSeconds = null,
        // Kept going into the round's extra time: the seconds the pieces were placed in (placedInSeconds())
        public null|int $keptGoingSeconds = null,
        // Added by a puzzler who is not in the organizer's results of this list: no place, listed after all of them
        public bool $addedBesideOrganizer = false,
    ) {
    }

    /**
     * The seconds an unfinished result's pieces were placed in - its PPM and estimated finish: how long it kept going into
     * the extra time (docs/features/online-competitions/extra-time.md), else its time limit
     */
    public function placedInSeconds(): null|int
    {
        return $this->keptGoingSeconds ?? $this->timeLimitSeconds;
    }

    public function containsPlayer(null|string $playerId): bool
    {
        if ($playerId === null) {
            return false;
        }

        foreach ($this->players as $player) {
            if ($player->playerId === $playerId) {
                return true;
            }
        }

        return false;
    }
}
