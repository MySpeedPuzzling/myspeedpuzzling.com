<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Entity;

use DateTimeImmutable;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping\Column;
use Doctrine\ORM\Mapping\Entity;
use Doctrine\ORM\Mapping\Id;
use Doctrine\ORM\Mapping\Index;
use Doctrine\ORM\Mapping\JoinColumn;
use Doctrine\ORM\Mapping\ManyToOne;
use JetBrains\PhpStorm\Immutable;
use LogicException;
use Ramsey\Uuid\Doctrine\UuidType;
use Ramsey\Uuid\Uuid;
use Ramsey\Uuid\UuidInterface;
use SpeedPuzzling\Web\Attribute\HasDeleteDomainEvent;
use SpeedPuzzling\Web\Doctrine\PuzzlersGroupDoctrineType;
use SpeedPuzzling\Web\Events\EventResultSlotClaimed;
use SpeedPuzzling\Web\Events\GroupSolvingTimeEdited;
use SpeedPuzzling\Web\Events\PuzzleSolved;
use SpeedPuzzling\Web\Events\PuzzleSolvingTimeDeleted;
use SpeedPuzzling\Web\Events\PuzzleSolvingTimeModified;
use SpeedPuzzling\Web\Events\PuzzleSolvingTimeMovedToOtherPuzzle;
use SpeedPuzzling\Web\Events\PuzzleSolvingTimeSuspicionChanged;
use SpeedPuzzling\Web\Value\DatePrecision;
use SpeedPuzzling\Web\Value\PuzzlersGroup;
use SpeedPuzzling\Web\Value\PuzzlingType;
use SpeedPuzzling\Web\Value\RemovedResultSnapshot;
use SpeedPuzzling\Web\Value\SeriesEditionMatchKind;
use SpeedPuzzling\Web\Value\ShownPredictionModel;
use SpeedPuzzling\Web\Value\SolvingTimePrediction;
use SpeedPuzzling\Web\Value\SolvingTimeSource;
use SpeedPuzzling\Web\Value\TimePredictionMethod;
use SpeedPuzzling\Web\Value\TimePredictionSource;
use SpeedPuzzling\Web\Value\UnfinishedResult;
use SpeedPuzzling\Web\Value\UploadedImageMetadata;

#[Entity]
#[Index(columns: ['tracked_at'])]
#[Index(columns: ['puzzlers_count'])]
#[Index(columns: ['puzzling_type'])]
#[HasDeleteDomainEvent(PuzzleSolvingTimeDeleted::class)]
class PuzzleSolvingTime implements EntityWithEvents
{
    use HasEvents;

    #[Column(type: Types::SMALLINT, options: ['default' => 1])]
    public int $puzzlersCount;

    #[Column(options: ['default' => PuzzlingType::Solo->value])]
    public PuzzlingType $puzzlingType;

    // What we predicted for this solve at that moment (docs/features/puzzle-intelligence/prediction-history.md).
    // true = predicted, false = the data was not there, null = not evaluated: duo/team and times without seconds
    // stay null for good, a solo time with seconds is pending until the backfill or a live add fills it.
    // Changed only through recordPrediction() / forgetPrediction()
    #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
    #[Column(nullable: true)]
    public null|bool $predictable = null;

    #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
    #[Column(type: Types::STRING, nullable: true, enumType: TimePredictionMethod::class)]
    public null|TimePredictionMethod $predictionMethod = null;

    #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
    #[Column(nullable: true)]
    public null|int $predictedSeconds = null;

    #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
    #[Column(nullable: true)]
    public null|int $predictedRangeLowSeconds = null;

    #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
    #[Column(nullable: true)]
    public null|int $predictedRangeHighSeconds = null;

    // The 80 % range around the prediction (model v3 on; the range above is then the 50 % "likely" window). Null on
    // predictions of older models and when not predicted
    #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
    #[Column(nullable: true)]
    public null|int $predictedRange80LowSeconds = null;

    #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
    #[Column(nullable: true)]
    public null|int $predictedRange80HighSeconds = null;

    // Personal predictions only: which attempt was predicted, and the time of the attempt before it
    #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
    #[Column(type: Types::SMALLINT, nullable: true)]
    public null|int $predictedAttemptNumber = null;

    #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
    #[Column(nullable: true)]
    public null|int $predictionLastTimeSeconds = null;

    #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
    #[Column(type: Types::STRING, nullable: true, enumType: TimePredictionSource::class)]
    public null|TimePredictionSource $predictionSource = null;

    #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
    #[Column(type: Types::DATETIME_IMMUTABLE, nullable: true)]
    public null|DateTimeImmutable $predictionComputedAt = null;

    #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
    #[Column(type: Types::SMALLINT, nullable: true)]
    public null|int $predictionModelVersion = null;

    // How the edition of a series pick was found (docs/features/events-page/high-frequency-series.md): by a revealed
    // round puzzle or by the solve day - set exactly while a series pick has an edition, null on an explicit link and
    // on a series-level time. Changed only through seriesEditionResolved() (and modify() / takeOverFrom()); the
    // reconciler keeps it in SQL
    #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
    #[Column(type: Types::STRING, nullable: true, enumType: SeriesEditionMatchKind::class)]
    public null|SeriesEditionMatchKind $seriesEditionMatch = null;

    /**
     * Pieces count captured at log time — XP anti-abuse guard: later edits to the puzzle's
     * pieces count never change XP already earned. NULL only for rows that predate the column
     * (backfilled from the puzzle in the migration; fallback to the puzzle value when reading).
     */
    #[Column(type: Types::INTEGER, nullable: true)]
    public null|int $piecesCountSnapshot;

    /**
     * What the finished-puzzle photo's file carried when it was uploaded, UploadedImageMetadata::toArray() - read it as
     * finishedPuzzlePhotoUploadMetadata(); the capture time is evidence next to finishedAt for the time verification
     * and duplicate results. Null when not known: photos stored before it was recorded (2026-10), an unreadable file,
     * no photo. Changes only together with the photo (constructor, modify(), takeOverFrom(), restore(), coverPhotoArranged(),
     * coverPhotoRemovedByModerators()), and goes when
     * the time is handed over to another member of a deleted player's pair/team (docs/features/upload-image-metadata.md)
     *
     * @var null|array<string, mixed>
     */
    #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
    #[Column(type: Types::JSONB, nullable: true)]
    public null|array $finishedPuzzlePhotoUploadMetadata = null;

    /**
     * How exactly the solve day is known (docs/features/data-import/date-precision.md): NULL = to the day - every
     * result typed into a form, and every row older than the column - else `month` or `year`, never `day`. A result
     * known to its month or year has `finishedAt` on the first day of that period (the anchor) - an invented day
     * that nothing may read as a day: ask datePrecision() / hasExactDay(). Written only by
     * solveDayKnownOnlyTo() (the spreadsheet import's writer), restore(), and modify(), where a changed day makes
     * the result exact.
     */
    #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
    #[Column(type: Types::STRING, length: 8, nullable: true, enumType: DatePrecision::class)]
    public null|DatePrecision $finishedAtPrecision = null;

    /**
     * A relay team's result of one of its puzzles (docs/features/event-results-import/solo-and-relays.md §2): the team
     * solved two puzzles at the same time and only the total is known (RelayResult::$seconds). Such a row has no time
     * of its own and no pieces placed - a solve (CountsAsSolve) - with its share of the total as $secondsSpent; it is
     * kept off the puzzle's pages (Query\IsRelayResult) and ranked by the total on the event's round. Null on every
     * other result. Set only by importedRelayFromEvent()
     */
    #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
    #[ManyToOne]
    #[JoinColumn(nullable: true)]
    public null|RelayResult $relayResult = null;

    /**
     * The round was named by the player (Add to my profile, the round picker, the API's roundId) - kept while it is still
     * a candidate (a round of the time's competition, its category, holding its puzzle), see SolvingTimeRoundMatch
     * (docs/features/competitions-management/shared-puzzles-and-divisions.md §2.2, A4). False = the round follows the
     * rule. Written only through chooseCompetitionRound() / changeCompetitionRound() / roundResolved() - and in SQL by
     * the reconciler and every statement that clears competition_round_id (RoundChosenResetCoverageTest)
     */
    #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
    #[Column(options: ['default' => false])]
    public bool $roundChosen = false;

    // See the constructor's $timeLimitTyped
    #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
    #[Column(options: ['default' => false])]
    public bool $timeLimitTyped = false;

    // See the constructor's $keptGoingSeconds
    #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
    #[Column(nullable: true)]
    public null|int $keptGoingSeconds = null;

    public function __construct(
        #[Id]
        #[Immutable]
        #[Column(type: UuidType::NAME, unique: true)]
        public UuidInterface $id,
        #[Column(type: Types::INTEGER, nullable: true)]
        public null|int $secondsToSolve,
        // Whoever tracked it - null only for an imported event result nobody has claimed yet
        // (docs/features/event-results-import/README.md, importedFromEvent())
        #[ManyToOne]
        #[JoinColumn(nullable: true)]
        public null|Player $player,
        #[ManyToOne]
        #[JoinColumn(nullable: false, onDelete: 'CASCADE')]
        public Puzzle $puzzle,
        #[Column(type: Types::DATETIME_IMMUTABLE)]
        public DateTimeImmutable $trackedAt,
        #[Column(type: Types::BOOLEAN)]
        public bool $verified,
        #[Column(type: PuzzlersGroupDoctrineType::NAME, nullable: true)]
        public null|PuzzlersGroup $team,
        #[Column(type: Types::DATETIME_IMMUTABLE, nullable: true)]
        public null|DateTimeImmutable $finishedAt,
        #[Column(type: Types::TEXT, nullable: true)]
        public null|string $comment,
        #[Column(nullable: true)]
        public null|string $finishedPuzzlePhoto,
        #[Column(options: ['default' => 0])]
        public bool $firstAttempt,
        #[Column(options: ['default' => 0])]
        public bool $unboxed,
        #[ManyToOne]
        public null|CompetitionRound $competitionRound = null,
        #[ManyToOne]
        public null|Competition $competition = null,
        // Unfinished competition result: pieces placed when the round's time ran out. Such a result never has
        // secondsToSolve (assertUnfinishedResultIsConsistent()), so no leaderboard, rank or median sees it, and it is
        // not a solve - counts of completed puzzles leave it out (Query\CountsAsSolve)
        #[Column(nullable: true)]
        public null|int $piecesPlaced = null,
        #[Column(nullable: true)]
        public null|bool $qualified = null,
        #[Column(options: ['default' => false])]
        public bool $suspicious = false,
        // Total time of an unfinished result whose solver kept going after the limit - display only
        #[Column(nullable: true)]
        public null|int $finishedLaterSeconds = null,
        // The pair/team this group is (PuzzlingTeamResolver) - always set together with $team, null for solo
        #[ManyToOne]
        #[JoinColumn(onDelete: 'RESTRICT')]
        public null|PuzzlingTeam $puzzlingTeam = null,
        // Where it was saved from (docs/features/duplicate-results.md) - null for results older than the column
        #[Immutable]
        #[Column(type: Types::STRING, nullable: true, enumType: SolvingTimeSource::class)]
        public null|SolvingTimeSource $createdVia = null,
        // A series pick (docs/features/events-page/high-frequency-series.md): the player picked the series and
        // MySpeedPuzzling finds the edition - $competition is then null (series-level) or an edition of it, matched as
        // $seriesEditionMatch says. Null on an explicit link (every time saved before series picks existed). Set it at
        // construction with $competition null, then seriesEditionResolved()
        #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
        #[ManyToOne]
        #[JoinColumn(nullable: true, onDelete: 'SET NULL')]
        public null|CompetitionSeries $competitionSeries = null,
        null|UploadedImageMetadata $finishedPuzzlePhotoUploadMetadata = null,
        // Time spent puzzling on an unfinished result (docs/features/competitions-management/unfinished-results-plan.md):
        // the round's limit, or the total when they finished afterwards - what "time spent puzzling" sums for it
        // instead of secondsToSolve. Null on every other result
        #[Column(nullable: true)]
        public null|int $secondsSpent = null,
        // A relay team's result (see $relayResult) - its $secondsSpent is its share of the relay's total
        null|RelayResult $relayResult = null,
        // An unfinished result's time limit (the round's limit when it was recorded, UnfinishedResult) - its PPM is
        // pieces placed in it (UnfinishedPace). Null on every other result, and on an unfinished one recorded before the
        // column whose round had no limit any more
        #[Column(nullable: true)]
        public null|int $timeLimitSeconds = null,
        // The player typed $timeLimitSeconds because its round had none (or there was no round) and no round took it yet
        // (unfinished-results-plan.md "Typed time limit") - the only limit RoundResultsReconciler may give a round it links
        // the result to later. False once a round's limit is the result's (RoundTimeLimitFromResult filled it, the round's
        // limit followed, the result finished, ...). Changed only through the methods below.
        bool $timeLimitTyped = false,
        // An unfinished result that kept going into its online round's extra time (docs/features/online-competitions/
        // extra-time.md, group 4): how long it solved, over $timeLimitSeconds - its PPM and estimated finish are over it,
        // never over the limit (placedInSeconds()). Its own: a change of the round's limit moves $timeLimitSeconds, never
        // this (UnfinishedResult drops it only when a new limit reaches it). Null = the pieces were placed in the limit -
        // every other result and every row from before the column. Changed only through the methods below.
        null|int $keptGoingSeconds = null,
    ) {
        if ($competitionSeries !== null && $competition !== null) {
            throw new LogicException('A series pick starts without an edition - seriesEditionResolved() links it.');
        }

        self::assertUnfinishedResultIsConsistent($secondsToSolve, $piecesPlaced, $finishedLaterSeconds, $secondsSpent, $relayResult, $timeLimitSeconds);

        if ($timeLimitTyped && $timeLimitSeconds === null) {
            throw new LogicException('A typed time limit is a time limit.');
        }

        self::assertKeptGoingFits($keptGoingSeconds, $piecesPlaced, $timeLimitSeconds);

        $this->timeLimitTyped = $timeLimitTyped;
        $this->keptGoingSeconds = $keptGoingSeconds;
        $this->relayResult = $relayResult;
        $this->finishedPuzzlePhotoUploadMetadata = $finishedPuzzlePhoto !== null ? $finishedPuzzlePhotoUploadMetadata?->toArray() : null;
        $this->puzzlersCount = $this->calculatePuzzlersCount();
        $this->puzzlingType = PuzzlingType::fromPuzzlersCount($this->puzzlersCount);
        $this->piecesCountSnapshot = $puzzle->piecesCount;

        $this->recordThat(
            new PuzzleSolved(
                $this->id,
                $this->puzzle->id,
                newsworthy: in_array($createdVia, [SolvingTimeSource::EventImport, SolvingTimeSource::SpreadsheetImport, SolvingTimeSource::Bulk], true) === false,
            ),
        );
    }

    /**
     * A pair's or team's result from an organizer's results sheet (docs/features/event-results-import/README.md):
     * nobody's yet - no tracker, one anonymous slot per person - until the puzzlers claim their spots. Solved and
     * tracked on the event day, so it falls into that day's and month's statistics; a first try is never known.
     * Either its time or - the team did not finish within the round's limit - its unfinished result.
     */
    public static function importedFromEvent(
        UuidInterface $id,
        Puzzle $puzzle,
        Competition $competition,
        CompetitionRound $competitionRound,
        PuzzlersGroup $anonymousGroup,
        PuzzlingTeam $puzzlingTeam,
        null|int $secondsToSolve,
        DateTimeImmutable $solvedAt,
        null|UnfinishedResult $unfinished = null,
    ): self {
        if (($secondsToSolve === null) === ($unfinished === null)) {
            throw new LogicException('An imported event result has either a time or an unfinished result.');
        }

        foreach ($anonymousGroup->puzzlers as $puzzler) {
            if ($puzzler->anonymousSlot === null) {
                throw new LogicException('An imported event result starts with anonymous slots only.');
            }
        }

        if (count($anonymousGroup->puzzlers) < 2) {
            throw new LogicException('An imported event result is a pair\'s or a team\'s.');
        }

        return new self(
            id: $id,
            secondsToSolve: $secondsToSolve,
            player: null,
            puzzle: $puzzle,
            trackedAt: $solvedAt,
            verified: false,
            team: $anonymousGroup,
            finishedAt: $solvedAt,
            comment: null,
            finishedPuzzlePhoto: null,
            firstAttempt: false,
            unboxed: false,
            competitionRound: $competitionRound,
            competition: $competition,
            piecesPlaced: $unfinished?->piecesPlaced,
            finishedLaterSeconds: $unfinished?->finishedLaterSeconds,
            puzzlingTeam: $puzzlingTeam,
            createdVia: SolvingTimeSource::EventImport,
            secondsSpent: $unfinished?->secondsSpent,
            timeLimitSeconds: $unfinished?->timeLimitSeconds,
        );
    }

    /**
     * A single person's result from an organizer's results sheet (docs/features/event-results-import/solo-and-relays.md
     * §1, shape A): an ordinary solo result without its player - no team snapshot, no pair/team - until the person claims
     * it. The sheet's name lives on EventImportedResult::$name. Either its time or its unfinished result, like a team's.
     */
    public static function importedSoloFromEvent(
        UuidInterface $id,
        Puzzle $puzzle,
        Competition $competition,
        CompetitionRound $competitionRound,
        null|int $secondsToSolve,
        DateTimeImmutable $solvedAt,
        null|UnfinishedResult $unfinished = null,
    ): self {
        if (($secondsToSolve === null) === ($unfinished === null)) {
            throw new LogicException('An imported event result has either a time or an unfinished result.');
        }

        return new self(
            id: $id,
            secondsToSolve: $secondsToSolve,
            player: null,
            puzzle: $puzzle,
            trackedAt: $solvedAt,
            verified: false,
            team: null,
            finishedAt: $solvedAt,
            comment: null,
            finishedPuzzlePhoto: null,
            firstAttempt: false,
            unboxed: false,
            competitionRound: $competitionRound,
            competition: $competition,
            piecesPlaced: $unfinished?->piecesPlaced,
            finishedLaterSeconds: $unfinished?->finishedLaterSeconds,
            puzzlingTeam: null,
            createdVia: SolvingTimeSource::EventImport,
            secondsSpent: $unfinished?->secondsSpent,
            timeLimitSeconds: $unfinished?->timeLimitSeconds,
        );
    }

    /**
     * One puzzle's result of a relay team from an organizer's results sheet (docs/features/event-results-import/
     * solo-and-relays.md §2): finished, but without a time of its own - the team solved both puzzles at the same time
     * and only the total is known (RelayResult). Both results of the team share one anonymous pair/team and its people
     * (or are a single person's, no team); $secondsSpent is this puzzle's share of the total
     * (RelayResult::shares()), so the team's time spent counts the total once. Nobody's until claimed, like any
     * imported result.
     */
    public static function importedRelayFromEvent(
        UuidInterface $id,
        Puzzle $puzzle,
        Competition $competition,
        CompetitionRound $competitionRound,
        null|PuzzlersGroup $anonymousGroup,
        null|PuzzlingTeam $puzzlingTeam,
        RelayResult $relayResult,
        int $secondsSpent,
        DateTimeImmutable $solvedAt,
    ): self {
        if (($anonymousGroup === null) !== ($puzzlingTeam === null)) {
            throw new LogicException('A relay team\'s result has both its people and its pair/team, or is a single person\'s.');
        }

        foreach ($anonymousGroup->puzzlers ?? [] as $puzzler) {
            if ($puzzler->anonymousSlot === null) {
                throw new LogicException('An imported event result starts with anonymous slots only.');
            }
        }

        return new self(
            id: $id,
            secondsToSolve: null,
            player: null,
            puzzle: $puzzle,
            trackedAt: $solvedAt,
            verified: false,
            team: $anonymousGroup,
            finishedAt: $solvedAt,
            comment: null,
            finishedPuzzlePhoto: null,
            firstAttempt: false,
            unboxed: false,
            competitionRound: $competitionRound,
            competition: $competition,
            puzzlingTeam: $puzzlingTeam,
            createdVia: SolvingTimeSource::EventImport,
            secondsSpent: $secondsSpent,
            relayResult: $relayResult,
        );
    }

    public function isRelayResult(): bool
    {
        return $this->relayResult !== null;
    }

    /**
     * The relay's total changed on the sheet - this puzzle's share of it follows (solo-and-relays.md §2).
     *
     * @return bool whether anything changed
     */
    public function correctImportedRelayShare(int $secondsSpent): bool
    {
        if ($this->isImportedFromEvent() === false || $this->relayResult === null) {
            throw new LogicException('Only an imported relay result has a share of the relay\'s total.');
        }

        if ($this->secondsSpent === $secondsSpent) {
            return false;
        }

        self::assertUnfinishedResultIsConsistent(null, null, null, $secondsSpent, $this->relayResult);
        $this->secondsSpent = $secondsSpent;

        $this->recordThat(
            new PuzzleSolvingTimeModified($this->id, $this->puzzle->id),
        );

        return true;
    }

    /**
     * The organizer changed the team to a single person, before anybody claimed it - an anonymous solo result now
     * (solo-and-relays.md §1 "Size changes"). Back to a pair/team: replaceAnonymousGroup().
     */
    public function becomeAnonymousSolo(): void
    {
        if ($this->isImportedFromEvent() === false || $this->isClaimedByAnybody()) {
            throw new LogicException('Only an imported event result nobody has claimed becomes another anonymous person.');
        }

        $this->replaceTeam(null);
        $this->puzzlingTeam = null;

        $this->recordThat(
            new PuzzleSolvingTimeModified($this->id, $this->puzzle->id),
        );
    }

    public function isImportedFromEvent(): bool
    {
        return $this->createdVia === SolvingTimeSource::EventImport;
    }

    /**
     * An imported event result is ranked in the round the import gave it, whatever its people count - a pair at a teams
     * event is the pair's result in the event's teams round (docs/features/event-results-import/README.md D10). So
     * its round is never derived again (SolvingTimeRoundResolver, RoundResultsReconciler - SQL twin
     * SolvingTimeRoundResolver::SQL_ROUND_IS_DERIVED); only one without a round is derived like any time.
     */
    public function keepsItsRound(): bool
    {
        return $this->isImportedFromEvent() && $this->competitionRound !== null;
    }

    /**
     * The file a result came from knows its month or its year only (docs/features/data-import/date-precision.md).
     * `finishedAt` must be the first day of that period. A day is the default and is never stored.
     */
    public function solveDayKnownOnlyTo(DatePrecision $precision): void
    {
        if ($precision === DatePrecision::Day) {
            $this->finishedAtPrecision = null;

            return;
        }

        if ($this->finishedAt === null || $precision->anchorOf($this->finishedAt)->format('Y-m-d') !== $this->finishedAt->format('Y-m-d')) {
            throw new LogicException('A result known to its month or year is dated on the first day of that period.');
        }

        $this->finishedAtPrecision = $precision;
    }

    public function datePrecision(): DatePrecision
    {
        return $this->finishedAtPrecision ?? DatePrecision::Day;
    }

    public function hasExactDay(): bool
    {
        return $this->finishedAtPrecision === null;
    }

    /**
     * The organizer corrected the team's time on the sheet (docs/features/event-results-import/README.md) - also a team
     * that had not finished before (its pieces placed go: a time means it finished).
     *
     * @return bool whether anything changed
     */
    public function correctImportedTime(int $secondsToSolve): bool
    {
        if ($this->isImportedFromEvent() === false) {
            throw new LogicException('Only an imported event result follows the organizer\'s sheet.');
        }

        if ($this->relayResult !== null) {
            throw new LogicException('A relay result has no time of its own - correctImportedRelayShare().');
        }

        if ($secondsToSolve === $this->secondsToSolve && $this->piecesPlaced === null) {
            return false;
        }

        $this->piecesPlaced = null;
        $this->finishedLaterSeconds = null;
        $this->secondsSpent = null;
        $this->timeLimitSeconds = null;
        $this->timeLimitTyped = false;
        $this->keptGoingSeconds = null;
        $this->secondsToSolve = $secondsToSolve;

        $this->recordThat(
            new PuzzleSolvingTimeModified($this->id, $this->puzzle->id),
        );

        return true;
    }

    /**
     * The sheet says the team did not finish within the round's limit (pieces placed instead of a time), or corrected
     * its pieces, or the round's limit changed (its time spent follows) - docs/features/event-results-import/README.md
     * "Unfinished results (D9)".
     *
     * @return bool whether anything changed
     */
    public function correctImportedUnfinishedResult(UnfinishedResult $unfinished): bool
    {
        if ($this->isImportedFromEvent() === false) {
            throw new LogicException('Only an imported event result follows the organizer\'s sheet.');
        }

        if ($this->relayResult !== null) {
            throw new LogicException('An unfinished relay is not imported (solo-and-relays.md §2).');
        }

        if (
            $this->secondsToSolve === null
            && $this->piecesPlaced === $unfinished->piecesPlaced
            && $this->finishedLaterSeconds === $unfinished->finishedLaterSeconds
            && $this->secondsSpent === $unfinished->secondsSpent
            && $this->timeLimitSeconds === $unfinished->timeLimitSeconds
            && $this->keptGoingSeconds === $unfinished->keptGoingSeconds
        ) {
            return false;
        }

        $this->secondsToSolve = null;
        $this->piecesPlaced = $unfinished->piecesPlaced;
        $this->finishedLaterSeconds = $unfinished->finishedLaterSeconds;
        $this->secondsSpent = $unfinished->secondsSpent;
        $this->timeLimitSeconds = $unfinished->timeLimitSeconds;
        $this->keptGoingSeconds = $unfinished->keptGoingSeconds;
        $this->timeLimitTyped = false;

        $this->recordThat(
            new PuzzleSolvingTimeModified($this->id, $this->puzzle->id),
        );

        return true;
    }

    /**
     * The organizer changed how many people the team had, before anybody claimed it - other anonymous people, so
     * another anonymous team.
     */
    public function replaceAnonymousGroup(PuzzlersGroup $anonymousGroup, PuzzlingTeam $puzzlingTeam): void
    {
        if ($this->isImportedFromEvent() === false || $this->isClaimedByAnybody()) {
            throw new LogicException('Only an imported event result nobody has claimed gets other anonymous people.');
        }

        $this->correctGroup($anonymousGroup, $puzzlingTeam);

        $this->recordThat(
            new PuzzleSolvingTimeModified($this->id, $this->puzzle->id),
        );
    }

    /**
     * The player claimed a spot (docs/features/event-results-import/README.md "Claiming a spot"). Their place in the
     * people is already changed in SQL (PuzzlingTeamMemberConversion::anonymousSlotToPlayer()); here the rest: the first
     * claimer tracks the result, and the first-try answer. A pair's/team's result is a first try only if it is
     * everybody's (docs/features/first-try-integrity.md), so a later claimer can keep the tag or take it off, never add it.
     */
    public function slotClaimedBy(Player $player, bool $firstTry, bool $tellOtherClaimers = true): void
    {
        if ($this->isImportedFromEvent() === false) {
            throw new LogicException('Only a spot of an imported event result is claimed.');
        }

        $firstClaim = $this->player === null;
        $this->player ??= $player;
        $this->firstAttempt = $firstTry && ($firstClaim || $this->firstAttempt);

        $this->recordThat(
            new PuzzleSolvingTimeModified($this->id, $this->puzzle->id),
        );

        // A relay team's two results are claimed together - its other claimers are told once (solo-and-relays.md §2)
        if ($tellOtherClaimers) {
            $this->recordThat(
                new EventResultSlotClaimed($this->id, $player->id),
            );
        }
    }

    /**
     * The player's spot is anonymous again - released, removed by somebody else or the account deleted
     * (docs/features/event-results-import/README.md "Gates"); their place in the people is already changed in SQL
     * (PuzzlingTeamMemberConversion::playerToAnonymousSlot()). The tracker moves to $nextTracker - another claimer, or
     * nobody: then the result is nobody's again and a first try is not known (D7).
     */
    public function slotReleasedBy(Player $player, null|Player $nextTracker): void
    {
        if ($this->isImportedFromEvent() === false) {
            throw new LogicException('Only a spot of an imported event result is released.');
        }

        if ($this->isTrackedBy($player)) {
            $this->player = $nextTracker;
        }

        if ($this->player === null) {
            $this->firstAttempt = false;
            // Nobody's again: what was predicted for the claimer is not this result's any more (a single person's claimed
            // result was predicted like any solo one, solo-and-relays.md §1) - like transferOwnership()
            $this->forgetPrediction();
        }

        $this->recordThat(
            new PuzzleSolvingTimeModified($this->id, $this->puzzle->id),
        );
    }

    /**
     * Whether somebody claimed a spot of this imported event result - then only a person changes its people.
     */
    public function isClaimedByAnybody(): bool
    {
        return $this->memberPlayerIds() !== [];
    }

    public function isTrackedBy(Player $player): bool
    {
        return $this->player !== null && $this->player->id->equals($player->id);
    }

    /**
     * Only whoever tracked it, and never an imported event result - that one is the event's; its claimers release
     * their spot instead (docs/features/event-results-import/README.md "Gates").
     */
    public function canBeDeletedBy(Player $player): bool
    {
        return $this->isImportedFromEvent() === false && $this->isTrackedBy($player);
    }

    /**
     * For code that only ever sees a tracked time - a solo time, a time the player may modify (canBeModifiedBy()
     * refuses an imported one), a time just saved from a form. A time without a tracker reaching it is a bug.
     */
    public function tracker(): Player
    {
        return $this->player ?? throw new LogicException(sprintf('Solving time %s has no tracker.', $this->id->toString()));
    }

    /**
     * Brings back a result removed automatically as a copy, with its own id and everything it had
     * (docs/features/duplicate-results.md, "Undo"). Statistics and insights follow PuzzleSolvingTimeModified -
     * not PuzzleSolved: nobody is notified again and no wishlist changes for a result that existed before.
     */
    public static function restore(
        RemovedResultSnapshot $snapshot,
        Player $player,
        Puzzle $puzzle,
        null|Competition $competition,
        null|PuzzlingTeam $puzzlingTeam,
        // The snapshot's series pick, when the series still exists - its edition is resolved again by the caller (P9)
        null|CompetitionSeries $competitionSeries = null,
    ): self {
        $group = $snapshot->group();

        $time = new self(
            id: Uuid::fromString($snapshot->id),
            secondsToSolve: $snapshot->secondsToSolve,
            player: $player,
            puzzle: $puzzle,
            trackedAt: $snapshot->trackedAt,
            verified: $snapshot->verified,
            team: $group,
            finishedAt: $snapshot->finishedAt,
            comment: $snapshot->comment,
            finishedPuzzlePhoto: $snapshot->finishedPuzzlePhoto,
            firstAttempt: $snapshot->firstAttempt,
            unboxed: $snapshot->unboxed,
            competition: $competition,
            piecesPlaced: $snapshot->piecesPlaced,
            qualified: $snapshot->qualified,
            suspicious: $snapshot->suspicious,
            finishedLaterSeconds: $snapshot->finishedLaterSeconds,
            puzzlingTeam: $group === null ? null : $puzzlingTeam,
            createdVia: $snapshot->createdVia,
            competitionSeries: $competitionSeries,
            finishedPuzzlePhotoUploadMetadata: $snapshot->finishedPuzzlePhotoUploadMetadata,
            secondsSpent: $snapshot->secondsSpent,
            timeLimitSeconds: $snapshot->timeLimitSeconds,
            timeLimitTyped: $snapshot->timeLimitTyped && $snapshot->timeLimitSeconds !== null,
            keptGoingSeconds: $snapshot->timeLimitSeconds !== null && $snapshot->piecesPlaced !== null && $snapshot->keptGoingSeconds > $snapshot->timeLimitSeconds ? $snapshot->keptGoingSeconds : null,
        );

        // The shown prediction comes back as it was; its side-by-side rows (solving_time_prediction) went with the
        // deleted row - the prediction backfill cron writes the current model's again (a reconstructed one: the live
        // moment is gone), so nothing here has to rebuild them
        $time->finishedAtPrecision = $snapshot->finishedAt === null || $snapshot->finishedAtPrecision === DatePrecision::Day ? null : $snapshot->finishedAtPrecision;
        $time->predictable = $snapshot->predictable;
        $time->predictionMethod = $snapshot->predictionMethod;
        $time->predictedSeconds = $snapshot->predictedSeconds;
        $time->predictedRangeLowSeconds = $snapshot->predictedRangeLowSeconds;
        $time->predictedRangeHighSeconds = $snapshot->predictedRangeHighSeconds;
        $time->predictedRange80LowSeconds = $snapshot->predictedRange80LowSeconds;
        $time->predictedRange80HighSeconds = $snapshot->predictedRange80HighSeconds;
        $time->predictedAttemptNumber = $snapshot->predictedAttemptNumber;
        $time->predictionLastTimeSeconds = $snapshot->predictionLastTimeSeconds;
        $time->predictionSource = $snapshot->predictionSource;
        $time->predictionComputedAt = $snapshot->predictionComputedAt;
        $time->predictionModelVersion = $snapshot->predictionModelVersion;

        $time->popEvents();
        $time->recordThat(new PuzzleSolvingTimeModified($time->id, $puzzle->id));

        return $time;
    }

    /**
     * The player keeps this copy and deletes its twins: whatever only a twin had - photo, comment, first-try
     * tag, competition - is not lost with it (docs/features/duplicate-results.md, "Keep this one"); with several
     * twins the first one in the list that has it wins. The first-try tag only when the caller checked that it
     * may move here. The round follows from the competition; the caller resolves it once this is done.
     *
     * The event link moves whole - competition, series pick and how its edition was matched together - and only to
     * a copy without any event link: an explicit edition never mixes with another series' pick
     * (docs/features/events-page/high-frequency-series.md P10).
     *
     * @param list<self> $copies
     * @return bool whether anything was taken over
     */
    public function takeOverFrom(array $copies, Player $by, bool $withFirstTry): bool
    {
        $changed = false;

        foreach ($copies as $copy) {
            if ($this->finishedPuzzlePhoto === null && $copy->finishedPuzzlePhoto !== null) {
                $this->finishedPuzzlePhoto = $copy->finishedPuzzlePhoto;
                $this->finishedPuzzlePhotoUploadMetadata = $copy->finishedPuzzlePhotoUploadMetadata;
                $changed = true;
            }

            if (trim($this->comment ?? '') === '' && trim($copy->comment ?? '') !== '') {
                $this->comment = $copy->comment;
                $changed = true;
            }

            if ($withFirstTry && $this->firstAttempt === false && $copy->firstAttempt === true) {
                $this->firstAttempt = true;
                $changed = true;
            }

            if (
                $this->competition === null
                && $this->competitionSeries === null
                && ($copy->competition !== null || $copy->competitionSeries !== null)
            ) {
                $this->competition = $copy->competition;
                $this->competitionSeries = $copy->competitionSeries;
                $this->seriesEditionMatch = $copy->seriesEditionMatch;
                $changed = true;
            }
        }

        if ($changed === false) {
            return false;
        }

        $this->recordThat(
            new PuzzleSolvingTimeModified($this->id, $this->puzzle->id),
        );

        if ($this->team !== null) {
            $this->recordGroupEdit($by, $this->memberPlayerIds());
        }

        return true;
    }

    /**
     * Whoever tracked the time, plus every registered member of its group. Puzzlers stored
     * by name only have no account, so they can never match.
     */
    public function canBeModifiedBy(Player $player): bool
    {
        // An imported event result is the event's: only the organizer's sheet changes it, its claimers release
        // their spot instead (docs/features/event-results-import/README.md "Gates")
        if ($this->isImportedFromEvent()) {
            return false;
        }

        if ($this->player?->id->equals($player->id) === true) {
            return true;
        }

        foreach ($this->team->puzzlers ?? [] as $puzzler) {
            if ($puzzler->playerId === $player->id->toString()) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether a new entry carrying this result's id is this result sent again (docs/features/duplicate-results.md,
     * Layer 1): the same puzzle, time and day. Anything else - the player went back and corrected the time - is a
     * different result that merely reuses the id. Without a date on either side the day is the day it was saved.
     */
    public function isSameEntryAs(string $puzzleId, null|int $secondsToSolve, null|DateTimeImmutable $finishedAt, DateTimeImmutable $now): bool
    {
        if ($this->puzzle->id->toString() !== strtolower($puzzleId) || $this->secondsToSolve !== $secondsToSolve) {
            return false;
        }

        if ($this->finishedAt === null && $finishedAt === null) {
            return true;
        }

        return ($this->finishedAt ?? $this->trackedAt)->format('Y-m-d') === ($finishedAt ?? $now)->format('Y-m-d');
    }

    /**
     * Whoever tracked the time plus every registered puzzler of its group.
     *
     * @return list<string>
     */
    public function memberPlayerIds(): array
    {
        $ids = $this->player === null ? [] : [$this->player->id->toString()];

        foreach ($this->team->puzzlers ?? [] as $puzzler) {
            if ($puzzler->playerId !== null) {
                $ids[] = $puzzler->playerId;
            }
        }

        return array_values(array_unique($ids));
    }

    /**
     * @param list<string> $memberPlayerIdsBeforeEdit
     */
    public function recordGroupEdit(Player $editedBy, array $memberPlayerIdsBeforeEdit): void
    {
        $this->recordThat(
            new GroupSolvingTimeEdited($this->id, $editedBy->id, $memberPlayerIdsBeforeEdit),
        );
    }

    /**
     * Takes the first-try tag off (docs/features/first-try-integrity.md). Statistics and insights follow the
     * PuzzleSolvingTimeModified event; the stored prediction stays - it is what was predicted back then, and
     * the tag of this very result is not among its inputs. Everybody else of a pair/team is told who did it.
     */
    public function unmarkFirstAttempt(Player $by): void
    {
        if ($this->firstAttempt === false) {
            return;
        }

        $this->firstAttempt = false;

        $this->recordThat(
            new PuzzleSolvingTimeModified($this->id, $this->puzzle->id),
        );

        if ($this->team !== null) {
            $this->recordGroupEdit($by, $this->memberPlayerIds());
        }
    }

    /**
     * The player's file said "solved without the box" and the import lost it (MarkImportedResultUnboxed). The prediction
     * goes by modify()'s rule; nobody of a pair/team is told - nobody edited the result.
     */
    public function solvedWithoutBoxAsTheFileSaid(): void
    {
        if ($this->unboxed) {
            return;
        }

        $this->unboxed = true;

        if ($this->predictionReadSolveConditions()) {
            $this->forgetPrediction();
        }

        $this->recordThat(
            new PuzzleSolvingTimeModified($this->id, $this->puzzle->id),
        );
    }

    /**
     * A moderator marked the time (docs/features/suspicious-time-review.md): from now on it is neither counted nor
     * timed anywhere (docs/features/suspicious-times.md). Statistics, insights and duplicate detection follow the
     * PuzzleSolvingTimeModified event like after any edit - none of its consumers notifies anybody.
     */
    public function markSuspicious(): void
    {
        if ($this->suspicious) {
            return;
        }

        $this->suspicious = true;

        $this->recordThat(
            new PuzzleSolvingTimeModified($this->id, $this->puzzle->id),
        );
        $this->recordThat(new PuzzleSolvingTimeSuspicionChanged($this->id));
    }

    /**
     * Unmarked - by a moderator, or automatically after the player fixed the time. Counts again everywhere.
     */
    public function clearSuspicion(): void
    {
        if ($this->suspicious === false) {
            return;
        }

        $this->suspicious = false;

        $this->recordThat(
            new PuzzleSolvingTimeModified($this->id, $this->puzzle->id),
        );
        $this->recordThat(new PuzzleSolvingTimeSuspicionChanged($this->id));
    }

    /**
     * The flag was changed by SQL - only the event, so statistics and insights follow the change already made. The
     * entity itself does not change, so Doctrine sees no update and DomainEventsSubscriber never picks this event
     * up: whoever calls it hands popEvents() to the bus (the suspicious time scan's flag reconciliation).
     */
    public function suspicionChangedOutsideTheApp(): void
    {
        $this->recordThat(
            new PuzzleSolvingTimeModified($this->id, $this->puzzle->id),
        );
        $this->recordThat(new PuzzleSolvingTimeSuspicionChanged($this->id));
    }

    /**
     * The round as the rule derives it - a round named before is forgotten (roundChosen = false)
     */
    public function changeCompetitionRound(null|CompetitionRound $competitionRound): void
    {
        $this->competitionRound = $competitionRound;
        $this->roundChosen = false;
    }

    /**
     * The player (or the API) named the round - kept while it is a candidate of the time (SolvingTimeRoundMatch)
     */
    public function chooseCompetitionRound(CompetitionRound $competitionRound): void
    {
        $this->competitionRound = $competitionRound;
        $this->roundChosen = true;
    }

    /**
     * What SolvingTimeRoundResolver answered (RoundResolution): a named round it kept is still chosen, anything else is
     * derived
     */
    public function roundResolved(null|CompetitionRound $competitionRound, bool $chosen): void
    {
        if ($chosen && $competitionRound !== null) {
            $this->chooseCompetitionRound($competitionRound);

            return;
        }

        $this->changeCompetitionRound($competitionRound);
    }

    /**
     * Its round moved to another competition (MoveRoundToCompetition) - the round link stays, the time follows its round.
     * Records no domain event: nothing about the time itself changed (the round results are reconciled through the
     * round's CompetitionRoundsChanged).
     */
    public function competitionRoundMovedTo(Competition $competition): void
    {
        // A series pick's edition is derived - it follows the matching rule, not the round (P29)
        if ($this->competitionSeries !== null) {
            throw new LogicException('A series pick does not move with a round - the reconcile re-matches it.');
        }

        $this->competition = $competition;
    }

    /**
     * The edition MySpeedPuzzling found for this series pick (SeriesEditionResolver, docs/features/events-page/
     * high-frequency-series.md "The matching rule") - null = series-level, no edition identified. Records no domain
     * event: nothing about the time itself changed. The round follows from the edition - the caller resolves it
     * afterwards (SolvingTimeRoundResolver).
     */
    public function seriesEditionResolved(null|Competition $edition, null|SeriesEditionMatchKind $match): void
    {
        $series = $this->competitionSeries;

        if ($series === null) {
            throw new LogicException('Only a series pick has an edition to resolve - an explicit link stays as it is.');
        }

        if (($edition === null) !== ($match === null)) {
            throw new LogicException('An edition and how it was matched go together.');
        }

        if ($edition !== null && ($edition->series === null || $edition->series->id->equals($series->id) === false)) {
            throw new LogicException('The edition belongs to another series.');
        }

        $this->competition = $edition;
        $this->seriesEditionMatch = $match;
    }

    /**
     * The edition this series pick was matched to moved to another series (MoveEventToSeries) - the result was solved
     * there, so it picks that series from now on, still matched to the edition. The series' reconcile checks the match.
     */
    public function seriesPickMovesWithItsEdition(): void
    {
        if ($this->competitionSeries === null || $this->competition?->series === null) {
            throw new LogicException('Only a series pick matched to an edition moves with it.');
        }

        $this->competitionSeries = $this->competition->series;
    }

    /**
     * Only a solo time with seconds is ever predicted. Records no domain event on purpose: the backfill
     * writes ~450k of these, and PuzzleSolvingTimeModified would recalculate the insights for each one.
     */
    public function recordPrediction(SolvingTimePrediction $prediction, DateTimeImmutable $computedAt): void
    {
        $result = $prediction->result;

        $this->predictable = $prediction->isPredictable();
        $this->predictionMethod = match (true) {
            $result === null => null,
            $result->isPersonalized => TimePredictionMethod::Personal,
            default => TimePredictionMethod::Statistical,
        };
        $this->predictedSeconds = $result?->predictedSeconds;
        $this->predictedRangeLowSeconds = $result?->rangeLowSeconds;
        $this->predictedRangeHighSeconds = $result?->rangeHighSeconds;
        $this->predictedRange80LowSeconds = $result?->range80LowSeconds;
        $this->predictedRange80HighSeconds = $result?->range80HighSeconds;
        $this->predictedAttemptNumber = $result?->isPersonalized === true ? $result->predictedAttemptNumber : null;
        $this->predictionLastTimeSeconds = $result?->isPersonalized === true ? $result->lastTimeSeconds : null;
        $this->predictionSource = $prediction->source;
        $this->predictionComputedAt = $computedAt;
        $this->predictionModelVersion = $prediction->modelVersion;
    }

    public function finishedPuzzlePhotoUploadMetadata(): null|UploadedImageMetadata
    {
        return UploadedImageMetadata::fromArray($this->finishedPuzzlePhotoUploadMetadata);
    }

    /**
     * The cover of the result's photos changed in the photos step of the add/edit form (docs/features/result-photos.md
     * §3): another of its photos was made the cover, a new photo took its place, or the last photo was removed (null).
     * Only ArrangeResultPhotosHandler calls it - never the form's own handlers. Records no domain event: nothing the
     * statistics, the predictions or the duplicate checks read changed (the caller queues the badges when a cover
     * appears or goes).
     */
    public function coverPhotoArranged(null|string $path, null|UploadedImageMetadata $uploadMetadata): void
    {
        $this->finishedPuzzlePhoto = $path;
        $this->finishedPuzzlePhotoUploadMetadata = $path !== null ? $uploadMetadata?->toArray() : null;
    }

    /**
     * The moderators took the cover off after a report (docs/features/result-photos.md §5): the result's next photo takes
     * its place, or the result has no photo any more (null). Only TakeResultPhotoOffHandler calls it. Like
     * coverPhotoArranged() it records no domain event (the caller queues the badges when the last photo goes).
     */
    public function coverPhotoRemovedByModerators(null|string $nextPath, null|UploadedImageMetadata $nextUploadMetadata): void
    {
        $this->finishedPuzzlePhoto = $nextPath;
        $this->finishedPuzzlePhotoUploadMetadata = $nextPath !== null ? $nextUploadMetadata?->toArray() : null;
    }

    /**
     * Solo with seconds and not evaluated yet - what the live add, the edit and the backfill pick up.
     */
    public function isPredictionPending(): bool
    {
        return $this->predictable === null
            && $this->puzzlingType === PuzzlingType::Solo
            && $this->secondsToSolve !== null;
    }

    /**
     * The result is unfinished (UnfinishedResult - built and checked before anything changed): called by the unfinished
     * edit right after modify() without a time, which recorded PuzzleSolvingTimeModified - so it records nothing itself
     * (docs/features/competitions-management/unfinished-results-plan.md, step 3).
     */
    public function unfinishedWith(UnfinishedResult $unfinished, bool $timeLimitTyped = false): void
    {
        if ($this->secondsToSolve !== null) {
            throw new LogicException('An unfinished result (pieces placed) has no time to solve - modify() it without one first.');
        }

        $this->piecesPlaced = $unfinished->piecesPlaced;
        $this->finishedLaterSeconds = $unfinished->finishedLaterSeconds;
        $this->secondsSpent = $unfinished->secondsSpent;
        $this->timeLimitSeconds = $unfinished->timeLimitSeconds;
        $this->keptGoingSeconds = $unfinished->keptGoingSeconds;
        $this->timeLimitTyped = $timeLimitTyped;
    }

    /**
     * Its round took the limit the player typed (RoundTimeLimitFromResult) - it is the round's from now on
     */
    public function timeLimitTakenByRound(): void
    {
        $this->timeLimitTyped = false;
    }

    /**
     * The round's time limit changed (an organiser's edit, the results sheet, another round chosen): the time limit is
     * the same for everyone in the round, so the unfinished result follows it - its limit and, without a later total,
     * its time spent (UnfinishedResult built under the new limit by the caller, which leaves out a result the new limit
     * does not fit). Pieces and the later total stay, and so does the time it kept going into the extra time - unless the
     * new limit reaches it (UnfinishedResult drops it then: they stopped within the limit).
     *
     * @return bool whether anything changed
     */
    public function followRoundTimeLimit(UnfinishedResult $underNewLimit): bool
    {
        if ($this->piecesPlaced === null || $this->secondsToSolve !== null) {
            throw new LogicException('Only an unfinished result follows its round\'s time limit.');
        }

        if ($underNewLimit->piecesPlaced !== $this->piecesPlaced || $underNewLimit->finishedLaterSeconds !== $this->finishedLaterSeconds) {
            throw new LogicException('A round\'s time limit changes neither the pieces placed nor the later total.');
        }

        if ($this->timeLimitSeconds === $underNewLimit->timeLimitSeconds && $this->secondsSpent === $underNewLimit->secondsSpent && $this->keptGoingSeconds === $underNewLimit->keptGoingSeconds && $this->timeLimitTyped === false) {
            return false;
        }

        $secondsSpentChanged = $this->secondsSpent !== $underNewLimit->secondsSpent;
        $this->timeLimitSeconds = $underNewLimit->timeLimitSeconds;
        $this->secondsSpent = $underNewLimit->secondsSpent;
        $this->keptGoingSeconds = $underNewLimit->keptGoingSeconds;
        // The round's limit now - never one the player typed
        $this->timeLimitTyped = false;

        // Time spent is summed in statistics - only a changed one needs them recalculated
        if ($secondsSpentChanged) {
            $this->recordThat(
                new PuzzleSolvingTimeModified($this->id, $this->puzzle->id),
            );
        }

        return true;
    }

    /**
     * An unfinished result becomes a finished (or relax) one: its pieces placed, later total and time spent go. Only
     * EditPuzzleSolvingTimeHandler with EditPuzzleSolvingTime::$endsUnfinishedResult, right before its modify() - which
     * records PuzzleSolvingTimeModified.
     */
    public function endUnfinishedResult(): void
    {
        $this->piecesPlaced = null;
        $this->finishedLaterSeconds = null;
        $this->secondsSpent = null;
        $this->timeLimitSeconds = null;
        $this->timeLimitTyped = false;
        $this->keptGoingSeconds = null;
    }

    public function isUnfinished(): bool
    {
        return $this->piecesPlaced !== null;
    }

    /**
     * The seconds an unfinished result's pieces were placed in - its PPM and estimated finish are over it: the time it
     * kept going into the extra time, else its time limit. Null on every other result and without a known limit.
     */
    public function placedInSeconds(): null|int
    {
        return $this->keptGoingSeconds ?? $this->timeLimitSeconds;
    }

    public function modify(
        null|int $seconds,
        null|string $comment,
        null|PuzzlersGroup $puzzlersGroup,
        null|DateTimeImmutable $finishedAt,
        null|string $finishedPuzzlePhoto,
        bool $firstAttempt,
        bool $unboxed,
        null|Competition $competition,
        null|PuzzlingTeam $puzzlingTeam,
        // A series pick (then $competition is null): the caller resolves its edition afterwards
        // (seriesEditionResolved()) - an edit is always a fresh evaluation
        null|CompetitionSeries $competitionSeries = null,
        // A photo was uploaded with this edit (its object may even have the old path - the name has a seconds timestamp)
        // and what its file carried; without one the summary stays while the path does, and goes when the path changes
        bool $finishedPuzzlePhotoUploaded = false,
        null|UploadedImageMetadata $finishedPuzzlePhotoUploadMetadata = null,
    ): void {
        if ($competitionSeries !== null && $competition !== null) {
            throw new LogicException('A series pick starts without an edition - seriesEditionResolved() links it.');
        }

        // Checked before anything changes - a refused edit must leave nothing behind for a later flush
        self::assertUnfinishedResultIsConsistent($seconds, $this->piecesPlaced, $this->finishedLaterSeconds, $this->secondsSpent, $this->relayResult, $this->timeLimitSeconds);

        $puzzlingTypeBefore = $this->puzzlingType;
        $finishedAtBefore = $this->finishedAt;
        $hadSecondsBefore = $this->secondsToSolve !== null;
        $unboxedBefore = $this->unboxed;
        $atEventBefore = $this->isAtEvent();

        $this->secondsToSolve = $seconds;
        $this->comment = $comment;
        $this->team = $puzzlersGroup;
        $this->puzzlingTeam = $puzzlersGroup === null ? null : $puzzlingTeam;
        $this->finishedAt = $finishedAt;

        // Whoever picks another day has said the day: the result is exact from now on. A date left as it was keeps
        // what is known of it (docs/features/data-import/date-precision.md "Editing")
        if ($finishedAtBefore?->format('Y-m-d') !== $finishedAt?->format('Y-m-d')) {
            $this->finishedAtPrecision = null;
        }

        if ($finishedPuzzlePhotoUploaded) {
            $this->finishedPuzzlePhotoUploadMetadata = $finishedPuzzlePhoto !== null ? $finishedPuzzlePhotoUploadMetadata?->toArray() : null;
        } elseif ($finishedPuzzlePhoto !== $this->finishedPuzzlePhoto) {
            $this->finishedPuzzlePhotoUploadMetadata = null;
        }

        $this->finishedPuzzlePhoto = $finishedPuzzlePhoto;
        $this->firstAttempt = $firstAttempt;
        $this->unboxed = $unboxed;
        $this->setEventLink($competition, $competitionSeries);

        $this->puzzlersCount = $this->calculatePuzzlersCount();
        $this->puzzlingType = PuzzlingType::fromPuzzlersCount($this->puzzlersCount);

        // The prediction stays when only the seconds changed - the outcome follows them; it was made "before the solve"
        // and is never rewritten otherwise (prediction-history.md "A shown prediction is frozen"). It is forgotten when
        // what it predicted changed: another day in the history, solo <-> group, a time appearing or disappearing, and
        // the solve's conditions (unboxed, at an event or not - which event does not matter) when the stored prediction
        // read them (predictionReadSolveConditions()). Days, not seconds: the edit form is date-only, so re-saving a time
        // that came with a time of day (API) must not count as a move
        if (
            $puzzlingTypeBefore !== $this->puzzlingType
            || $finishedAtBefore?->format('Y-m-d') !== $finishedAt?->format('Y-m-d')
            || $hadSecondsBefore !== ($seconds !== null)
            || (($unboxedBefore !== $unboxed || $atEventBefore !== $this->isAtEvent()) && $this->predictionReadSolveConditions())
        ) {
            $this->forgetPrediction();
        }

        $this->recordThat(
            new PuzzleSolvingTimeModified($this->id, $this->puzzle->id),
        );
    }

    /**
     * Only the event link changes - "Link my results" of the creation wizard's backfill path
     * (docs/features/competitions-management/creation-wizard.md "Backfill"): an explicit event (an edition included) or
     * a series pick, set exactly as an edit's modify() sets them. The caller then derives the series pick's edition and
     * the round (SolvingTimeEventDerivation), like EditPuzzleSolvingTimeHandler. Records no domain event: nothing the
     * puzzle's statistics, the predictions or the duplicate checks read changed.
     */
    public function linkToEvent(null|Competition $competition, null|CompetitionSeries $competitionSeries): void
    {
        if ($competitionSeries !== null && $competition !== null) {
            throw new LogicException('A series pick starts without an edition - seriesEditionResolved() links it.');
        }

        $atEventBefore = $this->isAtEvent();

        $this->setEventLink($competition, $competitionSeries);

        // At an event or not is a condition of the candidate's first try (SolveConditions) - like modify(); the caller
        // queues the reconstruction (SolvingTimePredictor::reconstructIfPending())
        if ($atEventBefore !== $this->isAtEvent() && $this->predictionReadSolveConditions()) {
            $this->forgetPrediction();
        }
    }

    /**
     * Whether the stored shown prediction depended on the solve's conditions (unboxed, at an event): only the candidate
     * model's (v7 - a v8 first try is v7's) first try reads them (CandidatePredictionCalculator::firstTry() with SolveConditions) - a repeat's
     * window, the statistical model's predictions and "not predictable" do not, so a change of the conditions keeps those
     * (frozen, prediction-history.md). Nothing stored = nothing to keep.
     */
    private function predictionReadSolveConditions(): bool
    {
        return $this->predictable === true
            && $this->predictionMethod === TimePredictionMethod::Statistical
            && in_array($this->predictionModelVersion, ShownPredictionModel::CANDIDATE_VERSIONS, true);
    }

    /**
     * Solved at an event: linked to an edition / one-time event, or a series pick (the competition condition of
     * SolveConditions - PredictionReconstructor::conditionsOf() reads the same two columns).
     */
    public function isAtEvent(): bool
    {
        return $this->competition !== null || $this->competitionSeries !== null;
    }

    /**
     * Whether the time is linked to this event (explicitly or as the edition its series pick found) or picks this series
     */
    public function isLinkedTo(null|Competition $competition, null|CompetitionSeries $competitionSeries): bool
    {
        if ($competitionSeries !== null) {
            // A series pick, or an explicit link to one of its dates - never rewritten into a series pick
            return $this->competitionSeries?->id->equals($competitionSeries->id) === true
                || ($this->competitionSeries === null && $this->competition?->series?->id->equals($competitionSeries->id) === true);
        }

        return $competition !== null && $this->competitionSeries === null && $this->competition?->id->equals($competition->id) === true;
    }

    private function setEventLink(null|Competition $competition, null|CompetitionSeries $competitionSeries): void
    {
        $this->competition = $competition;
        $this->competitionSeries = $competitionSeries;
        $this->seriesEditionMatch = null;
    }

    /**
     * The tracker picked the wrong puzzle and fixes it in the edit form (docs/features/duplicate-results.md,
     * Layer 4). The puzzle left behind is told like a deletion; the edit's modify() tells the new one. The stored
     * prediction was a prediction for another puzzle, so it goes - the round is re-derived by the caller.
     */
    public function moveToPuzzle(Puzzle $newPuzzle): void
    {
        if ($this->puzzle->id->equals($newPuzzle->id)) {
            return;
        }

        $this->recordThat(
            new PuzzleSolvingTimeMovedToOtherPuzzle($this->id, $this->puzzle->id, $this->player?->id, $this->puzzle->piecesCount),
        );

        $this->puzzle = $newPuzzle;
        // The pieces of the puzzle it really was - XP of the result is priced on them (docs/features/xp-levels/README.md)
        $this->piecesCountSnapshot = $newPuzzle->piecesCount;
        $this->forgetPrediction();
    }

    /**
     * A merge was undone (RevertPuzzleMergeRequestHandler): the result goes back to the puzzle it was logged for. The
     * survivor is told like a deletion (moveToPuzzle()), the restored puzzle like an edit - its statistics are new.
     */
    public function returnAfterMergeRevert(Puzzle $restoredPuzzle): void
    {
        $this->moveToPuzzle($restoredPuzzle);

        $this->recordThat(
            new PuzzleSolvingTimeModified($this->id, $restoredPuzzle->id),
        );
    }

    public function migrateToPuzzle(Puzzle $newPuzzle): void
    {
        $this->puzzle = $newPuzzle;
        // One merged chain must not mix two piece counts nothing could ever correct
        $this->piecesCountSnapshot = $newPuzzle->piecesCount;

        $this->recordThat(
            new PuzzleSolvingTimeModified($this->id, $newPuzzle->id),
        );
    }

    public function transferOwnership(Player $newOwner, null|PuzzlersGroup $newTeam): void
    {
        $this->player = $newOwner;
        $this->team = $newTeam;
        $this->puzzlersCount = $this->calculatePuzzlersCount();
        $this->puzzlingType = PuzzlingType::fromPuzzlersCount($this->puzzlersCount);

        // Someone else's time now - the daily backfill evaluates it again
        $this->forgetPrediction();

        // The photo stays for the others; what its file told about the deleted player's device does not
        $this->finishedPuzzlePhotoUploadMetadata = null;
    }

    public function replaceTeam(null|PuzzlersGroup $newTeam): void
    {
        $puzzlingTypeBefore = $this->puzzlingType;

        $this->team = $newTeam;
        $this->puzzlersCount = $this->calculatePuzzlersCount();
        $this->puzzlingType = PuzzlingType::fromPuzzlersCount($this->puzzlersCount);

        if ($puzzlingTypeBefore !== $this->puzzlingType) {
            $this->forgetPrediction();
        }
    }

    /**
     * The same people written down properly - a guest typed as "Anna, Ben, Clara" is three guests
     * (SplitCombinedGuests). Nobody edited the result, so nothing is recorded.
     */
    public function correctGroup(PuzzlersGroup $group, PuzzlingTeam $puzzlingTeam): void
    {
        $this->replaceTeam($group);
        $this->puzzlingTeam = $puzzlingTeam;
    }

    /**
     * A registered member was added by mistake and is replaced by the guest the tracker meant (ReplaceGroupMemberWithGuest).
     * The group keeps its size, so the prediction stays; statistics and insights follow the event.
     */
    public function replaceMistakenMember(PuzzlersGroup $group, PuzzlingTeam $puzzlingTeam): void
    {
        $this->correctGroup($group, $puzzlingTeam);

        $this->recordThat(
            new PuzzleSolvingTimeModified($this->id, $this->puzzle->id),
        );
    }

    /**
     * Only an unfinished result with a time limit kept going into the extra time, and only past that limit
     */
    private static function assertKeptGoingFits(null|int $keptGoingSeconds, null|int $piecesPlaced, null|int $timeLimitSeconds): void
    {
        if ($keptGoingSeconds !== null && ($piecesPlaced === null || $timeLimitSeconds === null || $keptGoingSeconds <= $timeLimitSeconds)) {
            throw new LogicException('Only an unfinished result kept going into the extra time, past its time limit.');
        }
    }

    /**
     * An unfinished result (pieces placed when the round's time ran out) never has a time to solve - that keeps it off
     * every leaderboard, rank and median - and only an unfinished result has a later total or a time spent
     * (docs/features/competitions-management/unfinished-results-plan.md). The one exception: a relay team's result has
     * neither a time nor pieces placed, but its share of the relay's total as time spent (solo-and-relays.md §2).
     * A programming error, never a user's.
     */
    private static function assertUnfinishedResultIsConsistent(
        null|int $secondsToSolve,
        null|int $piecesPlaced,
        null|int $finishedLaterSeconds,
        null|int $secondsSpent,
        null|RelayResult $relayResult = null,
        null|int $timeLimitSeconds = null,
    ): void {
        if ($relayResult !== null) {
            if ($secondsToSolve !== null || $piecesPlaced !== null || $finishedLaterSeconds !== null || $timeLimitSeconds !== null || $secondsSpent === null || $secondsSpent < 0) {
                throw new LogicException('A relay result has no time and no pieces placed of its own, only its share of the total as time spent.');
            }

            return;
        }

        if ($piecesPlaced !== null && $secondsToSolve !== null) {
            throw new LogicException('An unfinished result (pieces placed) has no time to solve.');
        }

        if ($finishedLaterSeconds !== null && $piecesPlaced === null) {
            throw new LogicException('Only an unfinished result (pieces placed) has a later total time.');
        }

        if ($secondsSpent !== null && $piecesPlaced === null) {
            throw new LogicException('Only an unfinished result (pieces placed) has a time spent.');
        }

        // One direction only: an unfinished result recorded before the column, whose round has no limit any more, has none
        if ($timeLimitSeconds !== null && ($piecesPlaced === null || $timeLimitSeconds < 60)) {
            throw new LogicException('Only an unfinished result (pieces placed) has a time limit, of a minute at least.');
        }
    }

    private function forgetPrediction(): void
    {
        $this->predictable = null;
        $this->predictionMethod = null;
        $this->predictedSeconds = null;
        $this->predictedRangeLowSeconds = null;
        $this->predictedRangeHighSeconds = null;
        $this->predictedRange80LowSeconds = null;
        $this->predictedRange80HighSeconds = null;
        $this->predictedAttemptNumber = null;
        $this->predictionLastTimeSeconds = null;
        $this->predictionSource = null;
        $this->predictionComputedAt = null;
        $this->predictionModelVersion = null;
    }

    private function calculatePuzzlersCount(): int
    {
        if ($this->team === null) {
            return 1;
        }

        return count($this->team->puzzlers);
    }
}
