<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Entity;

use DateTimeImmutable;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping\Column;
use Doctrine\ORM\Mapping\JoinColumn;
use Doctrine\ORM\Mapping\ManyToOne;
use JetBrains\PhpStorm\Immutable;
use SpeedPuzzling\Web\Value\RoundEntryPuzzles;
use SpeedPuzzling\Web\Value\RoundEntryResult;

/**
 * The organiser's official record of one round entry - a person in a solo round (CompetitionParticipantRound) or a
 * pair/team (CompetitionTeam): the result, who entered it and when, the qualified mark and the table number for this
 * round, and a `pick` round's per-puzzle record (docs/features/competitions-management/official-results.md). Written
 * only through RecordRoundResults, AssignTableNumbers and AdvanceQualified - the methods below never check anything,
 * the handlers do.
 */
trait HasOfficialResult
{
    // Finished: total seconds
    #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
    #[Column(nullable: true)]
    public null|int $resultSeconds = null;

    // Did not finish: pieces placed when the time ran out
    #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
    #[Column(nullable: true)]
    public null|int $resultPiecesPlaced = null;

    #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
    #[Column(options: ['default' => false])]
    public bool $resultDidNotStart = false;

    // Finished with pieces missing (competition toolkit T6 - e.g. a piece missing from the factory): how many, 1..; only
    // next to a finished result (recordResult() clears it with any other), null = the puzzle was complete
    #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
    #[Column(type: Types::SMALLINT, nullable: true)]
    public null|int $resultMissingPieces = null;

    // In extra time (docs/features/online-competitions/extra-time.md): finished after the time limit, or not finished after
    // keeping going past it - only next to a finished or unfinished result (recordResult() clears it with any other).
    // Ranks a result after those of its kind without it (OfficialResultsRanking); set by the online confirmation,
    // switched at the results desk
    #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
    #[Column(options: ['default' => false])]
    public bool $resultInExtraTime = false;

    // Solved offline - recorded with a camera before the round and checked by a host (AdvanceRunRelease): when that solve
    // began, null = solved in the round. Only next to a finished or unfinished result (recordResult() clears it with any
    // other), a correction keeps it. A fact beside the result: never ranked by (docs/features/online-competitions/venue-parts.md §7)
    #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
    #[Column(type: Types::DATETIME_IMMUTABLE, nullable: true)]
    public null|DateTimeImmutable $resultSolvedOfflineAt = null;

    // When the result was last changed - also when it was cleared
    #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
    #[Column(type: Types::DATETIME_IMMUTABLE, nullable: true)]
    public null|DateTimeImmutable $resultEnteredAt = null;

    #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
    #[ManyToOne]
    #[JoinColumn(onDelete: 'SET NULL')]
    public null|Player $resultEnteredBy = null;

    // The organiser's qualified mark - always an explicit decision, never derived from the ranking
    #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
    #[Column(type: Types::DATETIME_IMMUTABLE, nullable: true)]
    public null|DateTimeImmutable $qualifiedAt = null;

    // The entry's table number in this round (1..9999), unique within the round - checked by the write path under the
    // participants lock, not by an index, so swaps and renumbering in one change set work
    #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
    #[Column(type: Types::SMALLINT, nullable: true)]
    public null|int $tableNumber = null;

    // A `pick` round's per-puzzle record (RoundEntryPuzzles' wire format, competition toolkit A3): the round puzzles the
    // entry chose in solving order, each finished or not. Null = nothing recorded - every entry of a `total` round
    /** @var null|list<array{roundPuzzleId: string, done: bool, atSeconds?: int, piecesPlaced?: int}> */
    #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
    #[Column(type: Types::JSON, nullable: true, options: ['jsonb' => true])]
    public null|array $resultPuzzles = null;

    public function officialResult(): RoundEntryResult
    {
        return RoundEntryResult::fromColumns($this->resultSeconds, $this->resultPiecesPlaced, $this->resultDidNotStart, $this->resultInExtraTime);
    }

    /**
     * A finished result recorded or corrected while the round's results are published may be news for somebody not
     * told yet - RecordRoundResultsHandler runs the notification again once per change set (OfficialRoundResultsPublished).
     */
    public function recordResult(RoundEntryResult $result, null|Player $enteredBy, DateTimeImmutable $enteredAt): void
    {
        $this->resultSeconds = $result->seconds;
        $this->resultPiecesPlaced = $result->piecesPlaced;
        $this->resultDidNotStart = $result->didNotStart;
        // Pieces missing belong to a finished result only - another kind of result drops them (official-results.md T6)
        $this->resultMissingPieces = $result->isFinished() ? $this->resultMissingPieces : null;
        // In extra time belongs to a ranked result only - none or did not start drops it, a correction keeps it (extra-time.md)
        $this->resultInExtraTime = $result->isRanked() && $this->resultInExtraTime;
        $this->resultSolvedOfflineAt = $result->isRanked() ? $this->resultSolvedOfflineAt : null;
        $this->resultEnteredBy = $enteredBy;
        $this->resultEnteredAt = $enteredAt;
    }

    /**
     * Checked by RecordRoundResultsHandler (1.., the entry finished as the set leaves it) - never here.
     */
    public function recordMissingPieces(null|int $missingPieces): void
    {
        $this->resultMissingPieces = $missingPieces;
    }

    /**
     * Checked by RecordRoundResultsHandler (a ranked result as the set leaves it) - never here.
     */
    public function recordExtraTime(bool $inExtraTime): void
    {
        $this->resultInExtraTime = $inExtraTime;
    }

    /**
     * The result standing is a solve recorded offline (AdvanceRunRelease, right after it wrote the result)
     */
    public function markSolvedOffline(DateTimeImmutable $solvedAt): void
    {
        $this->resultSolvedOfflineAt = $this->officialResult()->isRanked() ? $solvedAt : null;
    }

    public function officialPuzzles(): null|RoundEntryPuzzles
    {
        return RoundEntryPuzzles::fromStored($this->resultPuzzles);
    }

    /**
     * Checked by RecordRoundResultsHandler against the round and the result (RoundEntryPuzzles' rules) - never here.
     */
    public function recordPuzzles(null|RoundEntryPuzzles $puzzles): void
    {
        $this->resultPuzzles = $puzzles?->toWire();
    }

    public function isQualified(): bool
    {
        return $this->qualifiedAt !== null;
    }

    public function markQualified(DateTimeImmutable $at): void
    {
        $this->qualifiedAt ??= $at;
    }

    public function unmarkQualified(): void
    {
        $this->qualifiedAt = null;
    }

    public function assignTableNumber(null|int $tableNumber): void
    {
        $this->tableNumber = $tableNumber;
    }

    /**
     * A result, a qualified mark or a recorded puzzle choice - official data that must never disappear as a side effect
     * of another change (removing the entry, deleting the team, removing the person from the event).
     * OfficialResultsGuard::sqlEntryHoldsOfficialData() is the SQL twin.
     */
    public function hasOfficialData(): bool
    {
        return $this->officialResult()->isNone() === false || $this->isQualified() || $this->resultPuzzles !== null;
    }
}
