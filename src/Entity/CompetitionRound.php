<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Entity;

use DateTimeImmutable;
use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping\Column;
use Doctrine\ORM\Mapping\Entity;
use Doctrine\ORM\Mapping\Id;
use Doctrine\ORM\Mapping\JoinColumn;
use Doctrine\ORM\Mapping\ManyToOne;
use Doctrine\ORM\Mapping\OneToMany;
use Doctrine\ORM\Mapping\UniqueConstraint;
use JetBrains\PhpStorm\Immutable;
use Ramsey\Uuid\Doctrine\UuidType;
use Ramsey\Uuid\UuidInterface;
use SpeedPuzzling\Web\Doctrine\GeneratedRoundNameDoctrineType;
use SpeedPuzzling\Web\Events\CompetitionRoundsChanged;
use SpeedPuzzling\Web\Events\OfficialRoundResultsPublished;
use SpeedPuzzling\Web\Events\RoundStopwatchChanged;
use SpeedPuzzling\Web\Exceptions\RoundPuzzleFormatRefused;
use SpeedPuzzling\Web\Exceptions\RoundStopwatchRefused;
use SpeedPuzzling\Web\Value\DuplicateDateShift;
use SpeedPuzzling\Web\Value\GeneratedRoundName;
use SpeedPuzzling\Web\Value\RoundCategory;
use SpeedPuzzling\Web\Value\RoundPuzzleFormat;
use SpeedPuzzling\Web\Value\RoundDay;
use SpeedPuzzling\Web\Value\RoundPuzzleReveal;
use SpeedPuzzling\Web\Value\RoundStartWindow;
use SpeedPuzzling\Web\Value\RoundStopwatchRefusal;
use SpeedPuzzling\Web\Value\RoundStopwatchStatus;
use SpeedPuzzling\Web\Value\RoundTimezone;
use SpeedPuzzling\Web\Value\TableLabels;
use SpeedPuzzling\Web\Value\TimezoneIdentifier;
use SpeedPuzzling\Web\Value\WholeTeamPlaces;

#[Entity]
#[UniqueConstraint(name: 'competition_round_slug_unique', columns: ['competition_id', 'slug'])]
class CompetitionRound implements EntityWithEvents
{
    use HasEvents;

    public const int TEAM_SIZE_MIN = 2;
    public const int TEAM_SIZE_MAX = 20;

    // How the round's puzzles are solved (RoundPuzzleFormat, competition toolkit A2) - a new round is always `total`
    // (it has no puzzles to pick from yet); changed only through changePuzzleFormat(). The column default keeps a round
    // inserted by an older release (blue-green deploy) at today's behaviour.
    #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
    #[Column(length: 16, enumType: RoundPuzzleFormat::class, options: ['default' => 'total'])]
    public RoundPuzzleFormat $puzzleFormat = RoundPuzzleFormat::Total;

    // `pick` only: how many of the round's puzzles every entry solves (K, 1..N); null for `total`
    #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
    #[Column(type: Types::SMALLINT, nullable: true)]
    public null|int $puzzlesToSolve = null;

    // The names of the round's table numbers (table-labels-and-plates.md): item i names table number i + 1 - e.g.
    // ["A1-1", "A1-2", "A2-1", …] for a hall plan. Null = plain numbers (every round before SPWS). Only a display and
    // typing layer: entries keep their numbers. Changed only through changeTableLabels() (SetRoundTableLabels), read
    // through tableLabels() / Value\TableLabels.
    /** @var null|list<string> */
    #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
    #[Column(type: Types::JSON, nullable: true, options: ['jsonb' => true])]
    public null|array $tableLabels = null;

    // The moment the round's clock first started (competition toolkit P1F) - the stopwatch start, or the scheduled
    // moment. Unlike $stopwatchStartedAt (which a resume after a pause moves forward by the pause) it stays through
    // pause/resume and the scheduled start firing; cleared only by a reset (resetStopwatch(), a cancelled countdown).
    // Read through stopwatchOriginalStartAt(): null on rows from before the column = falls back to $stopwatchStartedAt.
    #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
    #[Column(type: Types::DATETIME_IMMUTABLE, nullable: true)]
    public null|DateTimeImmutable $stopwatchFirstStartedAt = null;

    // "Unboxed" (docs/features/competitions-management/world-series-rules.md §7): the box picture of the round's puzzles
    // is not shown on the event's pages, screens and phones until the round's results are first published - the name
    // follows the round's normal reveal. The moment is $resultsFirstPublishedAt (unpublishing never hides it again). The
    // one rule: RoundPuzzlesVisibleNow in PHP, RoundPuzzleReveal::sqlImageHidden() in SQL, SecretPuzzleHides for the
    // site-wide hide of a puzzle the round keeps hidden everywhere. Changed only through changeUnboxed().
    #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
    #[Column(options: ['default' => false])]
    public bool $unboxed = false;

    // The round's time limit was typed by a player recording an unfinished result while the round had none
    // (docs/features/competitions-management/unfinished-results-plan.md, "Typed time limit") - who and when. The limit is
    // the same for everyone in the round, so it is the round's; the organiser's round edit shows where it came from and
    // clears this once they saved the round themselves. Changed only through fillMinutesLimitFromResult() /
    // minutesLimitSetByOrganiser(); the player's account deletion sets it null (the limit stays).
    #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
    #[ManyToOne]
    #[JoinColumn(nullable: true, onDelete: 'SET NULL')]
    public null|Player $minutesLimitFilledBy = null;

    #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
    #[Column(type: Types::DATETIME_IMMUTABLE, nullable: true)]
    public null|DateTimeImmutable $minutesLimitFilledAt = null;

    /**
     * The round's own number of places where people choose their rounds (docs/features/competitions-management/
     * registration.md "Per round") - people, or pairs/teams where one person registers the whole one ($registersWholeTeams);
     * null = no limit besides the event's.
     */
    #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
    #[Column(nullable: true)]
    public null|int $registrationCapacity = null;

    /** The organiser fills the round themselves (a final) - never offered to whoever registers */
    #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
    #[Column(options: ['default' => false])]
    public bool $registrationLeftOut = false;

    /**
     * One person registers the whole pair or team, which takes all its places at once (docs/features/competitions-management/
     * registration.md "One person registers the whole pair or team"). Changed only while nobody has a place in the round or
     * waits for one (WholeTeamRounds) - so nobody's registration ever changes its meaning.
     */
    #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
    #[Column(options: ['default' => false])]
    public bool $registersWholeTeams = false;

    /**
     * What $name says when we made it ourselves (the event wizard) - players' pages then say it in the reader's language.
     * Read only through Services\RoundNames, which checks that $name is still that text. Null = somebody typed the name.
     */
    #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
    #[Column(type: GeneratedRoundNameDoctrineType::NAME, nullable: true, options: ['jsonb' => true])]
    public null|GeneratedRoundName $generatedName = null;

    public function __construct(
        #[Id]
        #[Immutable]
        #[Column(type: UuidType::NAME, unique: true)]
        public UuidInterface $id,
        #[ManyToOne]
        #[JoinColumn(nullable: false)]
        public Competition $competition,
        #[Column]
        public string $name,
        // null = nobody said (an event imported from an organizer's results sheet without a time limit) - shown nowhere
        #[Column(nullable: true)]
        public null|int $minutesLimit,
        #[Column(type: Types::DATETIME_IMMUTABLE)]
        public DateTimeImmutable $startsAt,
        /**
         * @var Collection<int, CompetitionRoundPuzzle>
         */
        #[OneToMany(targetEntity: CompetitionRoundPuzzle::class, mappedBy: 'round')]
        public Collection $roundPuzzles = new ArrayCollection(),
        #[Column(nullable: true)]
        public null|string $badgeBackgroundColor = null,
        #[Column(nullable: true)]
        public null|string $badgeTextColor = null,
        #[Column(enumType: RoundCategory::class, options: ['default' => 'solo'])]
        public RoundCategory $category = RoundCategory::Solo,
        // The round stopwatch - changed only through its methods below; read its status through stopwatchStatusAt()
        // (RoundStopwatchStatus): a scheduled start counts as running once its moment has passed. Whole seconds.
        #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
        #[Column(type: Types::DATETIME_IMMUTABLE, nullable: true)]
        public null|DateTimeImmutable $stopwatchStartedAt = null,
        // null | scheduled | running | stopped (RoundStopwatchStatus)
        #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
        #[Column(nullable: true)]
        public null|string $stopwatchStatus = null,
        #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
        #[Column(type: Types::DATETIME_IMMUTABLE, nullable: true)]
        public null|DateTimeImmutable $stopwatchStoppedAt = null,
        // Unique per competition, generated once on create and kept on rename, so shared result links survive
        #[Column(nullable: true)]
        public null|string $slug = null,
        // The organiser's own results page for this round, when they publish results per round
        #[Column(type: Types::TEXT, nullable: true)]
        public null|string $resultsLink = null,
        // The zone the organiser typed the start in, so it is edited and shown in that zone - see RoundTimezone
        #[Column(length: 64, nullable: true)]
        public null|string $timezone = null,
        // Official results (docs/features/competitions-management/official-results.md): public on the round page
        // while set - publishResults() / unpublishResults()
        #[Column(type: Types::DATETIME_IMMUTABLE, nullable: true)]
        public null|DateTimeImmutable $resultsPublishedAt = null,
        // The first publish - kept through unpublish/publish (the desk says whether players were told before)
        #[Column(type: Types::DATETIME_IMMUTABLE, nullable: true)]
        public null|DateTimeImmutable $resultsFirstPublishedAt = null,
        // The organiser said this round does not use table numbers - the seating step and its reminders are hidden
        #[Column(options: ['default' => false])]
        public bool $tableNumbersOff = false,
        // Minutes after the start when the round's secret puzzles with an automatic reveal come out (RoundPuzzleReveal),
        // 0..RoundPuzzleReveal::MAX_DELAY_MINUTES - changed only through changeRevealDelay(). The column default keeps a
        // round inserted by an older release (blue-green deploy) at the old fixed 10 minutes.
        #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
        #[Column(options: ['default' => RoundPuzzleReveal::DEFAULT_DELAY_MINUTES])]
        public int $revealDelayMinutes = RoundPuzzleReveal::DEFAULT_DELAY_MINUTES,
        // How many people a team of this round is expected to have (team rounds only - a pair always has 2, see
        // expectedTeamSize()). Only a hint for the organiser's tools: a team of another size is a warning, never refused
        // (docs/features/competitions-management/participants-spreadsheet.md D5). Changed only through changeTeamSize().
        #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
        #[Column(type: Types::SMALLINT, nullable: true)]
        public null|int $teamSize = null,
        // false = only the day is known (an event imported from an organizer's results sheet without a start time):
        // $startsAt is noon of that day in the round's zone, so it dates the round like any other, and pages show the
        // day without a time. A time typed in the web form or sent to the internal API makes it known.
        #[Column(options: ['default' => true])]
        public bool $startTimeKnown = true,
        // Minutes after the stopwatch start with "Reveal the puzzles" ticked when the round's secret puzzles with a
        // stopwatch reveal come out (RoundPuzzleReveal::stopwatchRevealAt()), 0..RoundPuzzleReveal::MAX_DELAY_MINUTES -
        // changed only through changeStopwatchRevealDelay(). 0 = at the start (every round of before - the column default
        // keeps a round inserted by an older release there too). Read at the start: a moment already written never moves.
        #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
        #[Column(options: ['default' => RoundPuzzleReveal::DEFAULT_STOPWATCH_DELAY_MINUTES])]
        public int $stopwatchRevealDelayMinutes = RoundPuzzleReveal::DEFAULT_STOPWATCH_DELAY_MINUTES,
        // false = the round is played on one of the 7 days from $startsAt, which day is not known yet (a league night at
        // a place where "the day changes" - RoundDay): $startsAt is the first of them at the place's time, pages say
        // "Week of …" and never that day, everything driven by the clock reads latestStartsAt()
        #[Column(options: ['default' => true])]
        public bool $dayKnown = true,
    ) {
        RoundPuzzleReveal::assertValidDelay($revealDelayMinutes);
        RoundPuzzleReveal::assertValidDelay($stopwatchRevealDelayMinutes);
        self::assertValidTeamSize($teamSize);

        // A new round changes the round days and categories of its competition - series picks of an edition may move
        // (docs/features/events-page/high-frequency-series.md)
        $this->recordThat(new CompetitionRoundsChanged($this->competition->id));
    }

    /**
     * Call right before removing it (DeleteCompetitionRoundHandler) - the times of its competition (and the series picks
     * of an edition's series) are reconciled after the flush.
     */
    public function recordRemoval(): void
    {
        $this->recordThat(new CompetitionRoundsChanged($this->competition->id));
    }

    /**
     * The number of people a pair/team of this round is expected to have: 2 for a pair round, the organiser's
     * setting for a team round (null = not set), null for a solo round.
     */
    public function expectedTeamSize(): null|int
    {
        return $this->category->expectedTeamSize($this->teamSize);
    }

    /**
     * Callers validate first (TEAM_SIZE_MIN..TEAM_SIZE_MAX or null) - this only guards the invariant.
     */
    public function changeTeamSize(null|int $teamSize): void
    {
        self::assertValidTeamSize($teamSize);
        $this->teamSize = $teamSize;
    }

    private static function assertValidTeamSize(null|int $teamSize): void
    {
        if ($teamSize !== null && ($teamSize < self::TEAM_SIZE_MIN || $teamSize > self::TEAM_SIZE_MAX)) {
            throw new \InvalidArgumentException(sprintf('A team size is %d to %d people.', self::TEAM_SIZE_MIN, self::TEAM_SIZE_MAX));
        }
    }

    /**
     * When a secret puzzle of this round with an automatic reveal is revealed - see RoundPuzzleReveal.
     */
    public function automaticRevealAt(): DateTimeImmutable
    {
        return RoundPuzzleReveal::automaticRevealAt($this->latestStartsAt(), $this->revealDelayMinutes);
    }

    /**
     * The start that clock-driven things read: the stored start, or the last day of its week while the day is not known
     * (RoundDay)
     */
    public function latestStartsAt(): DateTimeImmutable
    {
        return RoundDay::latestStart($this->startsAt, $this->dayKnown);
    }

    public function changeRegistrationPlaces(null|int $capacity, bool $leftOut): void
    {
        $this->registrationCapacity = $capacity;
        $this->registrationLeftOut = $leftOut;
    }

    /**
     * The caller sees to it that nobody is registered (WholeTeamRounds) and gives the number of places anew: it counts teams
     * now, or people again.
     */
    public function changeWholeTeams(bool $registersWholeTeams): void
    {
        if ($registersWholeTeams && $this->expectedTeamSize() === null) {
            throw new \InvalidArgumentException('Only a pair, or a team of a known size, is registered as a whole.');
        }

        $this->registersWholeTeams = $registersWholeTeams;
    }

    /**
     * Its pairs or teams lost their size, or the event is online now: people register for themselves, and the number of places
     * counts them again
     *
     * @param int $teamSize the size its places were counted in
     */
    public function stopRegisteringWholeTeams(int $teamSize): void
    {
        if ($this->registersWholeTeams) {
            $this->registersWholeTeams = false;
            $this->registrationCapacity = WholeTeamPlaces::inPeople($this->registrationCapacity, $teamSize);
        }
    }

    /** Whether somebody may still take or give back a place by themselves (RoundStartWindow) */
    public function isBeforeStartAt(DateTimeImmutable $now): bool
    {
        return RoundStartWindow::isAhead(
            $now,
            $this->startsAt,
            $this->startTimeKnown,
            $this->dayKnown,
            $this->displayTimezone(),
            $this->stopwatchStatus,
            $this->stopwatchStartedAt,
        );
    }

    public function takesRegistrationsAt(DateTimeImmutable $now): bool
    {
        return $this->registrationLeftOut === false && $this->isBeforeStartAt($now);
    }

    /**
     * Both its day and its time are set - else $startsAt holds a place in the calendar (noon, the first day of the week), not
     * a start anybody may be told
     */
    public function isStartKnown(): bool
    {
        return $this->startTimeKnown && $this->dayKnown;
    }

    /**
     * The automatic reveal of the round's secret puzzles moves with it. Only EditCompetitionRoundHandler calls it (after
     * its confirmation check and its pins of reveals that already happened) - re-sync the puzzles afterwards
     * (SecretPuzzleHides).
     */
    /**
     * A player recording an unfinished result typed the round's time limit while it had none (RoundTimeLimitFromResult
     * decides when) - never over a limit the round has.
     *
     * @return bool whether the round took it
     */
    public function fillMinutesLimitFromResult(int $minutesLimit, Player $player, DateTimeImmutable $at): bool
    {
        if ($this->minutesLimit !== null) {
            return false;
        }

        $this->minutesLimit = $minutesLimit;
        $this->minutesLimitFilledBy = $player;
        $this->minutesLimitFilledAt = $at;

        return true;
    }

    public function minutesLimitFilledFromResult(): bool
    {
        return $this->minutesLimitFilledAt !== null;
    }

    /**
     * The organiser saved the round's time limit themselves - it is theirs from now on, whatever a player typed before
     */
    public function minutesLimitSetByOrganiser(): void
    {
        $this->minutesLimitFilledBy = null;
        $this->minutesLimitFilledAt = null;
    }

    public function changeRevealDelay(int $minutes): void
    {
        RoundPuzzleReveal::assertValidDelay($minutes);
        $this->revealDelayMinutes = $minutes;
    }

    /**
     * The organiser's delay of the reveal at the stopwatch start (round form, wizard, internal API). Only the next start
     * with the tick reads it - a reveal moment already written (a countdown, a start within its delay) stays where it is,
     * so no re-sync is needed and nothing comes out earlier than the organiser confirmed.
     */
    public function changeStopwatchRevealDelay(int $minutes): void
    {
        RoundPuzzleReveal::assertValidDelay($minutes);
        $this->stopwatchRevealDelayMinutes = $minutes;
    }

    public function displayTimezone(): string
    {
        return RoundTimezone::resolve($this->timezone, $this->competition->locationCountryCode, $this->competition->series?->locationCountryCode);
    }

    /**
     * displayTimezone() names no place the event is known to be in (RoundTimezone::isAssumed()) - shown without a place
     * ("Central European Time"), ZonedDateTimeFormatter::timezoneName()
     */
    public function isTimezoneAssumed(): bool
    {
        return RoundTimezone::isAssumed($this->timezone, $this->competition->locationCountryCode, $this->competition->series?->locationCountryCode);
    }

    /**
     * No zone saved and no country to take one from - displayTimezone() is only the fallback (RoundTimezone), the round
     * form asks the organiser to check the start and pick the zone
     */
    public function isTimezoneNeverSaved(): bool
    {
        return TimezoneIdentifier::known($this->timezone) === null
            && RoundTimezone::isAssumed($this->timezone, $this->competition->locationCountryCode, $this->competition->series?->locationCountryCode);
    }

    /**
     * A round saved before rounds kept their zone keeps the zone it has always been read in (RoundTimezone::resolve(),
     * the zone the round form pre-selected when it was typed) - nothing it shows changes, the zone is only saved now.
     * An assumed zone stays named without a place (RoundTimezone::isAssumed() treats a saved fallback the same way).
     */
    public function saveDisplayedTimezone(): void
    {
        if (TimezoneIdentifier::known($this->timezone) !== null) {
            return;
        }

        $this->timezone = $this->displayTimezone();
    }

    public function assignSlug(string $slug): void
    {
        $this->slug = $slug;
    }

    /**
     * Moves the round to another one-time event or edition (MoveRoundToCompetition - the caller checks every refusal
     * and that the slug is free in the target). The round keeps the wall-clock zone it is shown in now (P22), and both
     * competitions' round results are reconciled after the flush (CompetitionRoundsChanged).
     */
    public function moveToCompetition(Competition $target, string $slug): void
    {
        $this->saveDisplayedTimezone();
        $this->recordThat(new CompetitionRoundsChanged($this->competition->id));

        $this->competition = $target;
        $this->slug = $slug;

        $this->recordThat(new CompetitionRoundsChanged($target->id));
    }

    /**
     * Shows the official results on the round page. Every publish records OfficialRoundResultsPublished: the players with
     * a finished result who were not told yet get a notification (each player once per round, ever - the notification
     * handler's marker decides, so a publish → unpublish → publish before the worker ran still tells everybody).
     * Publishing published results changes nothing.
     */
    public function publishResults(DateTimeImmutable $publishedAt): void
    {
        if ($this->resultsPublishedAt !== null) {
            return;
        }

        $this->resultsPublishedAt = $publishedAt;
        $this->resultsFirstPublishedAt ??= $publishedAt;
        $this->recordThat(new OfficialRoundResultsPublished($this->id));
    }

    public function unpublishResults(): void
    {
        $this->resultsPublishedAt = null;
    }

    public function areResultsPublished(): bool
    {
        return $this->resultsPublishedAt !== null;
    }

    /**
     * The organiser's "Unboxed" switch (ChangeRoundUnboxedHandler, under the round's lock) - re-sync the round's secret
     * puzzles afterwards (SecretPuzzleHides).
     */
    public function changeUnboxed(bool $unboxed): void
    {
        $this->unboxed = $unboxed;
    }

    /**
     * Whether the round's box pictures (all of them, or those of its unboxed puzzles) are still kept back because the round
     * or one of its puzzles is unboxed - until its results are first published (RoundPuzzleReveal::sqlImageHidden() is the
     * SQL twin). A published round never loads its puzzles here.
     */
    public function keepsPicturesUnboxed(): bool
    {
        return $this->resultsFirstPublishedAt === null && $this->hasUnboxedPuzzles();
    }

    /**
     * The round switch, or at least one of its puzzles unboxed on its own (spws-unboxed-per-puzzle.md)
     */
    public function hasUnboxedPuzzles(): bool
    {
        if ($this->unboxed) {
            return true;
        }

        foreach ($this->roundPuzzles as $roundPuzzle) {
            if ($roundPuzzle->unboxed) {
                return true;
            }
        }

        return false;
    }

    public function tableLabels(): null|TableLabels
    {
        return TableLabels::fromStored($this->tableLabels);
    }

    public function changeTableLabels(null|TableLabels $labels): void
    {
        $this->tableLabels = $labels?->labels;
    }

    public function changeTableNumbersUsage(bool $off): void
    {
        $this->tableNumbersOff = $off;
    }

    /**
     * The piece count of the round's puzzle when the round has exactly one - the most pieces an unfinished official
     * result can have placed is one less. Null for a round with no puzzle or several, and for a puzzle whose piece count
     * is not known (0 in the catalogue) - then any number of pieces placed is taken and nothing is counted as missing.
     */
    public function singlePuzzlePiecesCount(): null|int
    {
        if ($this->roundPuzzles->count() !== 1) {
            return null;
        }

        $roundPuzzle = $this->roundPuzzles->first();

        return $roundPuzzle === false || $roundPuzzle->puzzle->piecesCount < 1 ? null : $roundPuzzle->puzzle->piecesCount;
    }

    /**
     * K for a `pick` round (K = N is "solve all of them"), null for one result for the whole round.
     */
    public function puzzlesToSolveCount(): null|int
    {
        return $this->puzzleFormat === RoundPuzzleFormat::Pick ? $this->puzzlesToSolve : null;
    }

    /**
     * The guard every caller runs before anything changes: `pick` needs 1 ≤ K ≤ the round's puzzles.
     *
     * @throws RoundPuzzleFormatRefused
     */
    public static function assertPuzzleFormat(RoundPuzzleFormat $format, null|int $toSolve, int $puzzlesCount): void
    {
        if ($format === RoundPuzzleFormat::Pick && RoundPuzzleFormat::isValidPick($toSolve, $puzzlesCount) === false) {
            throw new RoundPuzzleFormatRefused(RoundPuzzleFormatRefused::TO_SOLVE_RANGE, $toSolve ?? 0, $puzzlesCount);
        }
    }

    /**
     * The organiser's choice (EditCompetitionRoundHandler, after its checks). `total` forgets K.
     *
     * @throws RoundPuzzleFormatRefused
     */
    public function changePuzzleFormat(RoundPuzzleFormat $format, null|int $toSolve): void
    {
        self::assertPuzzleFormat($format, $toSolve, $this->roundPuzzles->count());

        $this->puzzleFormat = $format;
        $this->puzzlesToSolve = $format === RoundPuzzleFormat::Pick ? $toSolve : null;
    }

    /**
     * Removing puzzles never leaves a `pick` round fewer puzzles than its entries pick - refused, the organiser lowers K
     * first (A-round-formats.md §2.5). Called before anything is removed.
     *
     * @throws RoundPuzzleFormatRefused
     */
    public function assertKeepsEnoughPuzzles(int $puzzlesCountAfter): void
    {
        $toSolve = $this->puzzlesToSolveCount();

        if ($toSolve !== null && $puzzlesCountAfter < $toSolve) {
            throw new RoundPuzzleFormatRefused(RoundPuzzleFormatRefused::TOO_FEW_PUZZLES, $toSolve, $puzzlesCountAfter);
        }
    }

    public function edit(
        string $name,
        null|int $minutesLimit,
        DateTimeImmutable $startsAt,
        string $timezone,
        null|string $badgeBackgroundColor,
        null|string $badgeTextColor,
        RoundCategory $category = RoundCategory::Solo,
        null|string $resultsLink = null,
        bool $startTimeKnown = true,
        // Null = as it is
        null|bool $dayKnown = null,
        // Set when we made $name ourselves
        null|GeneratedRoundName $generatedName = null,
    ): void {
        // The category decides which times belong to the round; its start and zone its local day, which the date
        // matching of series picks reads (docs/features/events-page/high-frequency-series.md)
        if (
            $category !== $this->category
            || $startsAt->getTimestamp() !== $this->startsAt->getTimestamp()
            || $timezone !== $this->timezone
            || ($dayKnown !== null && $dayKnown !== $this->dayKnown)
        ) {
            $this->recordThat(new CompetitionRoundsChanged($this->competition->id));
        }

        // The same name saved again stays ours
        if ($generatedName !== null || $name !== $this->name) {
            $this->nameGeneratedAs($generatedName);
        }

        $this->name = $name;
        $this->minutesLimit = $minutesLimit;
        $this->startsAt = $startsAt;
        $this->timezone = $timezone;
        $this->badgeBackgroundColor = $badgeBackgroundColor;
        $this->badgeTextColor = $badgeTextColor;
        $this->category = $category;
        $this->resultsLink = $resultsLink;
        $this->startTimeKnown = $startTimeKnown;
        $this->dayKnown = $dayKnown ?? $this->dayKnown;
    }

    public function nameGeneratedAs(null|GeneratedRoundName $generatedName): void
    {
        $this->generatedName = $generatedName;
    }

    /**
     * The event's first day moved and its rounds go with it (EditCompetition `moveRoundsWithDate`, EventDateShift): the
     * same wall-clock time the shift's days later in the round's own zone - like a copy's rounds (DuplicateCompetition)
     */
    public function moveStartBy(DuplicateDateShift $shift): void
    {
        $startsAt = $shift->apply($this->startsAt, $this->displayTimezone()) ?? $this->startsAt;

        if ($startsAt->getTimestamp() !== $this->startsAt->getTimestamp()) {
            // Its local day dates the round - series picks of an edition may move (high-frequency-series.md)
            $this->recordThat(new CompetitionRoundsChanged($this->competition->id));
        }

        $this->startsAt = $startsAt;
    }

    /**
     * What the stopwatch is doing at $now - a scheduled start counts as running once its moment has passed
     * (RoundStopwatchStatus, the one rule every reader follows).
     */
    public function stopwatchStatusAt(DateTimeImmutable $now): null|string
    {
        return RoundStopwatchStatus::at($this->stopwatchStatus, $this->stopwatchStartedAt, $now);
    }

    /**
     * When the round's clock first started - kept through pause/resume (startedAt moves forward by every pause), the
     * scheduled moment for a scheduled start; null for a clock that never started. A row stopped/started before the
     * column existed has no first start: the stored start answers (today's behaviour for those rounds).
     */
    public function stopwatchOriginalStartAt(): null|DateTimeImmutable
    {
        if ($this->stopwatchStartedAt === null) {
            return null;
        }

        return $this->stopwatchFirstStartedAt ?? $this->stopwatchStartedAt;
    }

    /**
     * "Start" - now, or resume a stopped stopwatch (in-person rounds: stopped = paused, startedAt moves forward by the
     * pause). A running stopwatch - a scheduled start whose moment passed included - is left as it is: a second "Start"
     * from another device or a stale page never restarts the clock. While a start is scheduled it is refused: starting
     * now would move the moment every device counts down to - the countdown is cancelled first.
     *
     * A round with online timing (`$onlineTiming` - the caller knows: OnlineRound) that ended is never resumed: its end is
     * the end every participant's taps were counted against, and they kept solving on the other side of the world
     * (docs/features/online-competitions/README.md §5.1) - refused, a Reset runs it again (a fresh run).
     *
     * $clickedAt: when the button was pressed (ClickMoment, never after $startedAt) - the clock starts at the whole second
     * nearest to it, never one still ahead (a running clock never starts in the future), and resumes from it. Without
     * it from $startedAt, the moment the server handles the start.
     *
     * @throws RoundStopwatchRefused
     */
    public function startStopwatch(DateTimeImmutable $startedAt, bool $onlineTiming = false, null|DateTimeImmutable $clickedAt = null): void
    {
        $startedAt = self::wholeSecond($startedAt);
        $status = $this->stopwatchStatusAt($startedAt);

        if ($status === RoundStopwatchStatus::RUNNING) {
            return;
        }

        if ($status === RoundStopwatchStatus::SCHEDULED) {
            throw new RoundStopwatchRefused(RoundStopwatchRefusal::StartScheduled);
        }

        if ($onlineTiming && $status === RoundStopwatchStatus::STOPPED) {
            throw new RoundStopwatchRefused(RoundStopwatchRefusal::EndedUseReset);
        }

        if (
            $this->stopwatchStatus === RoundStopwatchStatus::STOPPED
            && $this->stopwatchStartedAt !== null
            && $this->stopwatchStoppedAt !== null
        ) {
            // Resume: shift startedAt forward by the pause duration so that
            // elapsed = now - startedAt continues from the paused value. Both ends rounded the same way (down).
            $resumedAt = min($startedAt->getTimestamp(), $clickedAt?->getTimestamp() ?? $startedAt->getTimestamp());
            $pauseSeconds = max(0, $resumedAt - $this->stopwatchStoppedAt->getTimestamp());
            $this->stopwatchStartedAt = $this->stopwatchStartedAt->modify(
                sprintf('+%d seconds', $pauseSeconds),
            );
        } else {
            if ($clickedAt !== null) {
                $startedAt = min($startedAt, $startedAt->setTimestamp($clickedAt->modify('+500 milliseconds')->getTimestamp()));
            }

            $this->stopwatchStartedAt = $startedAt;
            $this->stopwatchFirstStartedAt = $startedAt;
        }
        $this->stopwatchStatus = RoundStopwatchStatus::RUNNING;
        $this->stopwatchStoppedAt = null;
        $this->recordThat(new RoundStopwatchChanged($this->id));
    }

    /**
     * A start at a moment ahead (online rounds: "Start in 10 s", "Start at 19:00:00") - a start in the future IS the
     * countdown: every device shows `startsAt - now` and runs from that moment, nothing is written then. On a whole
     * second, like the TIMESTAMP(0) column keeps it (callers align: ScheduleRoundStart). Only for a clock that never
     * ran, or to move a countdown - a running or stopped one is reset first (an ended round with online timing is told
     * so - EndedUseReset, as its Start is).
     *
     * @throws RoundStopwatchRefused
     */
    public function scheduleStopwatchStart(DateTimeImmutable $startsAt, DateTimeImmutable $now, bool $onlineTiming = false): void
    {
        if ((int) $startsAt->format('u') !== 0) {
            throw new \InvalidArgumentException('A scheduled start is on a whole second.');
        }

        // Stored as its UTC moment - Doctrine writes an object's own wall time, whatever zone it carries
        $startsAt = $startsAt->setTimezone(new \DateTimeZone('UTC'));

        if ($startsAt < $now) {
            throw new RoundStopwatchRefused(RoundStopwatchRefusal::StartInThePast);
        }

        $status = $this->stopwatchStatusAt($now);

        if ($onlineTiming && $status === RoundStopwatchStatus::STOPPED) {
            throw new RoundStopwatchRefused(RoundStopwatchRefusal::EndedUseReset);
        }

        if ($status !== null && $status !== RoundStopwatchStatus::SCHEDULED) {
            throw new RoundStopwatchRefused(RoundStopwatchRefusal::AlreadyStarted);
        }

        $this->stopwatchStartedAt = $startsAt;
        // Nothing is written when the moment comes - the scheduled moment IS the start (moved with the countdown)
        $this->stopwatchFirstStartedAt = $startsAt;
        $this->stopwatchStatus = RoundStopwatchStatus::SCHEDULED;
        $this->stopwatchStoppedAt = null;
        $this->recordThat(new RoundStopwatchChanged($this->id));
    }

    /**
     * Calls a countdown off - only before its moment: once the start has passed the round runs (stop or reset it then).
     * Nothing scheduled = nothing to do (a second tap, a stale page).
     *
     * @throws RoundStopwatchRefused
     */
    public function cancelScheduledStart(DateTimeImmutable $now): void
    {
        if ($this->stopwatchStatus === null) {
            return;
        }

        if ($this->stopwatchStatusAt($now) !== RoundStopwatchStatus::SCHEDULED) {
            throw new RoundStopwatchRefused(RoundStopwatchRefusal::TooLateToCancel);
        }

        $this->resetStopwatch();
    }

    /**
     * "Stop" - ends the round for online rounds, pauses it in person (Start resumes). A stopwatch that is not running
     * stays as it is: a second "Stop" never moves the end, a clock that never ran gets no end. A countdown stopped before
     * its moment never ran - it is called off.
     */
    public function stopStopwatch(DateTimeImmutable $stoppedAt): void
    {
        $this->stop($stoppedAt, self::wholeSecond($stoppedAt));
    }

    /**
     * "End now" of an online round (StopRoundStopwatchHandler) - stopStopwatch(), but the end is stored rounded UP to the
     * next whole second: the column keeps whole seconds, and an end stored before the click (39.926 → 39) would turn a
     * Finished tap in that last fraction of a second into a tap after the end. The end is never before the click and at
     * most a second after it. In person a Stop is a pause and keeps rounding down - rounded up, every pause would add up
     * to a second to the clock.
     */
    public function endStopwatch(DateTimeImmutable $endedAt): void
    {
        $this->stop($endedAt, self::wholeSecondUp($endedAt));
    }

    private function stop(DateTimeImmutable $moment, DateTimeImmutable $storedEnd): void
    {
        $status = $this->stopwatchStatusAt($moment);

        if ($status === RoundStopwatchStatus::SCHEDULED) {
            $this->resetStopwatch();

            return;
        }

        if ($status !== RoundStopwatchStatus::RUNNING) {
            return;
        }

        $this->stopwatchStatus = RoundStopwatchStatus::STOPPED;
        $this->stopwatchStoppedAt = $storedEnd;
        $this->recordThat(new RoundStopwatchChanged($this->id));
    }

    public function resetStopwatch(): void
    {
        $this->stopwatchStartedAt = null;
        $this->stopwatchFirstStartedAt = null;
        $this->stopwatchStatus = null;
        $this->stopwatchStoppedAt = null;
        $this->recordThat(new RoundStopwatchChanged($this->id));
    }

    /**
     * The stopwatch columns are TIMESTAMP(0): the moment as stored, so the entity reads the same before and after a
     * flush (the live updates and the state endpoint read it back from the database).
     */
    private static function wholeSecond(DateTimeImmutable $moment): DateTimeImmutable
    {
        return $moment->setTimestamp($moment->getTimestamp());
    }

    /**
     * The moment on the next whole second - itself when it is one already
     */
    private static function wholeSecondUp(DateTimeImmutable $moment): DateTimeImmutable
    {
        $seconds = $moment->getTimestamp();

        return $moment->setTimestamp((int) $moment->format('u') > 0 ? $seconds + 1 : $seconds);
    }
}
