<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Entity;

use DateTimeImmutable;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping\Column;
use Doctrine\ORM\Mapping\Entity;
use Doctrine\ORM\Mapping\Id;
use Doctrine\ORM\Mapping\JoinColumn;
use Doctrine\ORM\Mapping\ManyToOne;
use JetBrains\PhpStorm\Immutable;
use Ramsey\Uuid\Doctrine\UuidType;
use Ramsey\Uuid\UuidInterface;
use SpeedPuzzling\Web\Attribute\HasDeleteDomainEvent;
use SpeedPuzzling\Web\Doctrine\LapsArrayDoctrineType;
use SpeedPuzzling\Web\Events\StopwatchChanged;
use SpeedPuzzling\Web\Events\StopwatchDeleted;
use SpeedPuzzling\Web\Exceptions\StopwatchAlreadyFinished;
use SpeedPuzzling\Web\Exceptions\StopwatchAlreadyStarted;
use SpeedPuzzling\Web\Exceptions\StopwatchCouldNotBeFinished;
use SpeedPuzzling\Web\Exceptions\StopwatchCouldNotBePaused;
use SpeedPuzzling\Web\Exceptions\StopwatchCouldNotBeResumed;
use SpeedPuzzling\Web\Value\Lap;
use SpeedPuzzling\Web\Value\SharedStopwatchClock;
use SpeedPuzzling\Web\Value\StopwatchKind;
use SpeedPuzzling\Web\Value\StopwatchStatus;
use SpeedPuzzling\Web\Value\StopwatchTap;
use SpeedPuzzling\Web\Value\StopwatchTapOutcome;

#[Entity]
#[HasDeleteDomainEvent(StopwatchDeleted::class)]
class Stopwatch implements EntityWithEvents
{
    use HasEvents;

    public const int SHOWN_TIME_TOLERANCE_MILLISECONDS = 10_000;

    /**
     * @var array<Lap>
     */
    #[Column(type: LapsArrayDoctrineType::NAME)]
    #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
    public array $laps = [];

    #[Column(enumType: StopwatchStatus::class)]
    #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
    public StopwatchStatus $status = StopwatchStatus::NotStarted;

    #[Column(nullable: true)]
    public null|string $name = null;

    #[Column(length: 16, enumType: StopwatchKind::class, options: ['default' => StopwatchKind::Own->value])]
    #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
    public StopwatchKind $kind = StopwatchKind::Own;

    /**
     * How long after the tap on Start the clock begins, so that every phone can count down to the same moment
     */
    #[Column(type: Types::SMALLINT, options: ['default' => 0])]
    #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
    public int $countdownSeconds = 0;

    /**
     * What the code for joining is made from, together with the app's secret: showing it again shows the same one. The code
     * itself is never kept, only its SHA-256
     */
    #[Column(length: 32, nullable: true)]
    #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
    public null|string $joinNonce = null;

    #[Column(length: 64, unique: true, nullable: true)]
    #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
    public null|string $joinTokenHash = null;

    #[Column(type: Types::DATETIME_IMMUTABLE, nullable: true)]
    #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
    public null|DateTimeImmutable $joinTokenExpiresAt = null;

    /**
     * One clock on several phones (StopwatchKind::Together): the last tap that counted. The next one has to name it. All of it is
     * empty on a stopwatch nobody joined
     */
    #[Column(type: UuidType::NAME, nullable: true)]
    #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
    public null|UuidInterface $tapId = null;

    /**
     * The tap before the last one: two people who stop, or start, at the same moment both tapped on this one
     */
    #[Column(type: UuidType::NAME, nullable: true)]
    #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
    public null|UuidInterface $tapBefore = null;

    #[ManyToOne]
    #[JoinColumn(onDelete: 'SET NULL')]
    #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
    public null|Player $tappedBy = null;

    /**
     * The moment of the last tap. In milliseconds, because our dates keep whole seconds
     */
    #[Column(type: Types::BIGINT, nullable: true)]
    #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
    public null|int $tappedAtMs = null;

    /**
     * How long after it the server heard of the last tap: a Stop from a phone without a signal comes late, and the others are asked
     */
    #[Column(nullable: true)]
    #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
    public null|int $tapLateMs = null;

    /**
     * The result somebody saved from it. No relation: it may be a hidden one first, and it may be deleted later
     */
    #[Column(type: UuidType::NAME, nullable: true)]
    #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
    public null|UuidInterface $savedTimeId = null;

    #[ManyToOne]
    #[JoinColumn(onDelete: 'SET NULL')]
    #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
    public null|Player $savedBy = null;

    public function __construct(
        #[Id]
        #[Immutable]
        #[Column(type: UuidType::NAME, unique: true)]
        public UuidInterface $id,
        #[ManyToOne]
        #[JoinColumn(nullable: false)]
        #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
        public Player $player,
        #[ManyToOne]
        // The measured time stays when its puzzle is deleted
        #[JoinColumn(onDelete: 'SET NULL')]
        #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
        public null|Puzzle $puzzle,
    ) {
    }

    /**
     * Is it this player's own: ask this one when in doubt. With one clock on several phones who joined may do nearly everything too
     * (StopwatchUsers)
     */
    public function isOwnedBy(Player $player): bool
    {
        return $this->player->id->equals($player->id);
    }

    public function start(DateTimeImmutable $now): void
    {
        if ($this->status !== StopwatchStatus::NotStarted) {
            throw new StopwatchAlreadyStarted();
        }

        // Not only a new one: a stopwatch may stand there for a while before its first Start
        $this->recordThat(new StopwatchChanged($this->id));

        $this->laps[] = Lap::start($this->countdownSeconds > 0 ? $now->modify(sprintf('+%d seconds', $this->countdownSeconds)) : $now);
        $this->status = StopwatchStatus::Running;
    }

    /**
     * Somebody's own clock in a stopwatch where everybody has one: an ordinary stopwatch of theirs, only its start is the common
     * one. Without the owner's name for it, which is a free text
     *
     * @param null|int $stoppedAfterMilliseconds the owner's phone had stopped them already
     */
    public static function withTheStartOf(self $shared, UuidInterface $id, Player $player, null|Puzzle $puzzle, null|int $stoppedAfterMilliseconds): self
    {
        $start = $shared->startedAt() ?? throw new \LogicException('A stopwatch that never started has no start to share');
        $lap = Lap::start($start);

        $own = new self($id, $player, $puzzle);
        $own->countdownSeconds = $shared->countdownSeconds;
        $own->laps = [$stoppedAfterMilliseconds === null ? $lap : $lap->finish($start->modify(sprintf('+%d milliseconds', $stoppedAfterMilliseconds)))];
        $own->status = $stoppedAfterMilliseconds === null ? StopwatchStatus::Running : StopwatchStatus::Paused;
        $own->recordThat(new StopwatchChanged($own->id));

        return $own;
    }

    public function startedAt(): null|DateTimeImmutable
    {
        return $this->laps === [] ? null : $this->laps[array_key_first($this->laps)]->start;
    }

    /**
     * More than 0 while it counts down to its start
     */
    public function beginsInMilliseconds(DateTimeImmutable $now): int
    {
        $begins = $this->status === StopwatchStatus::Running ? $this->getLastLap()?->start : null;

        return $begins === null ? 0 : max(0, (int) $begins->format('Uv') - (int) $now->format('Uv'));
    }

    /**
     * @throws StopwatchCouldNotBeResumed
     */
    public function resume(DateTimeImmutable $now): void
    {
        if ($this->status !== StopwatchStatus::Paused) {
            throw new StopwatchCouldNotBeResumed();
        }

        // A lap never starts before the previous one ended (a resume tapped "ago" by the phone cannot overlap it)
        $previousEnd = $this->getLastLap()?->end;
        if ($previousEnd !== null && $now < $previousEnd) {
            $now = $previousEnd;
        }

        $this->laps[] = Lap::start($now);
        $this->status = StopwatchStatus::Running;
        $this->recordThat(new StopwatchChanged($this->id));
    }

    /**
     * The phone counts the time the player sees, from tap to tap; the server only learns about a tap when its request
     * arrives (later, or much later from the offline queue). So the shown total decides where the lap ends - the saved
     * time is then exactly what the stopwatch showed. Without it (an older page) the lap ends now.
     */
    public function pause(DateTimeImmutable $now, null|int $shownTotalMilliseconds = null): void
    {
        $lap = $this->getLastLap();
        $lastKey = array_key_last($this->laps);

        if ($this->status !== StopwatchStatus::Running || $lap === null || $lastKey === null) {
            throw new StopwatchCouldNotBePaused();
        }

        $end = $now;

        if ($shownTotalMilliseconds !== null) {
            $lapMilliseconds = max(0, $shownTotalMilliseconds - $this->finishedLapsMilliseconds());
            $end = $lap->start->modify(sprintf('+%d milliseconds', $lapMilliseconds));

            $latestEnd = self::latestMomentShown($now);
            if ($end > $latestEnd) {
                $end = $latestEnd;
            }
        }

        if ($end < $lap->start) {
            $end = $lap->start;
        }

        $this->laps[$lastKey] = $lap->finish($end);
        $this->status = StopwatchStatus::Paused;
        $this->recordThat(new StopwatchChanged($this->id));
    }

    /**
     * @throws StopwatchCouldNotBeFinished
     * @throws StopwatchAlreadyFinished
     */
    public function finish(Puzzle $puzzle): void
    {
        if ($this->status === StopwatchStatus::Finished) {
            throw new StopwatchAlreadyFinished();
        }

        if ($this->status !== StopwatchStatus::Paused) {
            throw new StopwatchCouldNotBeFinished();
        }

        $this->status = StopwatchStatus::Finished;
        $this->puzzle = $puzzle;
        $this->recordThat(new StopwatchChanged($this->id));
    }

    /**
     * Which puzzle this is, picked or changed any time before the time is saved (null = none yet) - Finish takes it into
     * the add form. A finished stopwatch keeps the puzzle its result was saved for.
     *
     * @throws StopwatchAlreadyFinished
     */
    public function assignPuzzle(null|Puzzle $puzzle): void
    {
        if ($this->status === StopwatchStatus::Finished) {
            throw new StopwatchAlreadyFinished();
        }

        $this->puzzle = $puzzle;
        $this->recordThat(new StopwatchChanged($this->id));
    }

    public function rename(null|string $name): void
    {
        $this->name = $name;
        $this->recordThat(new StopwatchChanged($this->id));
    }

    /**
     * Is there anybody whose own phone follows it. A list of names alone changes nothing
     */
    public function isShared(): bool
    {
        return $this->kind !== StopwatchKind::Own;
    }

    /**
     * Did it start together with others? The owner's of everybody's own pace, and each of their clocks. Any other one is not worth
     * a question about other people: a tap on it costs what it always did
     */
    public function hasCommonStart(): bool
    {
        return $this->kind === StopwatchKind::Each || ($this->kind === StopwatchKind::Own && $this->countdownSeconds > 0);
    }

    /**
     * What the people have to do with the clock, chosen before the first Start and never after it
     *
     * @throws StopwatchAlreadyStarted
     */
    public function isPlayedAs(StopwatchKind $kind): void
    {
        if ($this->status !== StopwatchStatus::NotStarted) {
            throw new StopwatchAlreadyStarted();
        }

        $this->kind = $kind;
        $this->countdownSeconds = $kind->countdownSeconds();
        $this->closeJoining();
    }

    /**
     * Somebody joined: from here on it is one clock on several phones, and stays that. Of one that has started the owner made the last
     * tap. No StopwatchChanged: the time is the same, and who joined tells the others
     */
    public function becomesTogether(): void
    {
        if ($this->kind !== StopwatchKind::Own) {
            return;
        }

        $this->kind = StopwatchKind::Together;

        if ($this->laps !== []) {
            $this->tappedBy = $this->player;
            $this->tappedAtMs = $this->sharedClock()->lastMomentMs();
        }
    }

    public function sharedClock(): SharedStopwatchClock
    {
        return new SharedStopwatchClock(
            $this->status,
            array_values(array_map(static fn (Lap $lap): array => [(int) $lap->start->format('Uv'), $lap->end === null ? null : (int) $lap->end->format('Uv')], $this->laps)),
            $this->tapId,
            $this->tapBefore,
        );
    }

    /**
     * Start, Stop or Continue on a clock several phones share. One that does not count changes nothing
     */
    public function tap(StopwatchTap $tap, Player $by, DateTimeImmutable $now): StopwatchTapOutcome
    {
        if ($this->kind !== StopwatchKind::Together) {
            throw new \LogicException('Only a clock several phones share is tapped on like this');
        }

        $clock = $this->sharedClock();
        $outcome = $clock->hear($tap, (int) $now->format('Uv'));

        if ($outcome->hasChangedTheClock() === false) {
            return $outcome;
        }

        $this->laps = array_map(static fn (array $lap): Lap => new Lap(self::moment($lap[0]), $lap[1] === null ? null : self::moment($lap[1])), $clock->laps);
        $this->status = $clock->status;
        $this->tappedAtMs = $clock->lastMomentMs();

        if ($outcome === StopwatchTapOutcome::Counted) {
            $this->tapBefore = $clock->tapBefore;
            $this->tapId = $clock->tapId;
            $this->tappedBy = $by;
            $this->tapLateMs = max(0, (int) $now->format('Uv') - $tap->atMs);
        }

        $this->recordThat(new StopwatchChanged($this->id));

        return $outcome;
    }

    /**
     * Somebody saved the result of a clock several phones share. Somebody else may have gone on while the form was open: the time in the
     * form is the one that counts, so it stops here. The puzzle stays as it was, the result may be hidden and its puzzle a secret
     *
     * @throws StopwatchCouldNotBeFinished
     */
    public function finishTogether(Player $by, UuidInterface $timeId, DateTimeImmutable $now): void
    {
        if ($this->status === StopwatchStatus::Finished) {
            return;
        }

        if ($this->status === StopwatchStatus::NotStarted) {
            throw new StopwatchCouldNotBeFinished();
        }

        if ($this->status === StopwatchStatus::Running) {
            $this->pause($now);
        }

        $this->status = StopwatchStatus::Finished;
        $this->savedTimeId = $timeId;
        $this->savedBy = $by;
        $this->closeJoining();
        $this->recordThat(new StopwatchChanged($this->id));
    }

    /**
     * May somebody else join it now. Whether its owner has that at all: StopwatchSameClock::mayBeJoined()
     */
    public function canBeJoined(DateTimeImmutable $now): bool
    {
        // One's own clock out of a common start is one person's time, beside the others'
        if ($this->kind === StopwatchKind::Own && $this->hasCommonStart()) {
            return false;
        }

        return $this->kind->canBeJoined($this->status, $this->startedAt(), $now);
    }

    /**
     * May the owner add somebody or take somebody out. Once a result is saved its people are the result's - but where everybody
     * has their own time the others go on without the owner
     */
    public function takesPeople(DateTimeImmutable $now): bool
    {
        return $this->status !== StopwatchStatus::Finished || $this->canBeJoined($now);
    }

    /**
     * What a phone says it showed, never longer than it can have been since the start
     */
    public function shownMilliseconds(int $milliseconds, DateTimeImmutable $now): int
    {
        $start = $this->startedAt();
        $longest = $start === null ? 0 : (int) self::latestMomentShown($now)->format('Uv') - (int) $start->format('Uv');

        return max(0, min($milliseconds, $longest));
    }

    /**
     * No StopwatchChanged here and in closeJoining(): that is for the card on the lock screen, which shows the time and no code
     */
    public function openJoining(string $nonce, string $tokenHash, DateTimeImmutable $until): void
    {
        $this->joinNonce = $nonce;
        $this->joinTokenHash = $tokenHash;
        $this->joinTokenExpiresAt = $until;
    }

    /**
     * The code shown so far lets nobody in any more, the next one is another
     */
    public function closeJoining(): void
    {
        $this->joinNonce = null;
        $this->joinTokenHash = null;
        $this->joinTokenExpiresAt = null;
    }

    public function isOpenedBy(string $tokenHash, DateTimeImmutable $now): bool
    {
        return $this->joinTokenHash !== null
            && hash_equals($this->joinTokenHash, $tokenHash)
            && $this->joinTokenExpiresAt > $now;
    }

    /**
     * "Back to 0:00" goes on with a new stopwatch of the same kind. Its code is a new one
     */
    public function takesAfter(self $old): void
    {
        $this->name = $old->name;
        $this->kind = $old->kind;
        // One's own clock out of a common start is an ordinary one from here on
        $this->countdownSeconds = $old->isShared() ? $old->countdownSeconds : 0;
    }

    /**
     * How many laps it has - a Stop or Continue names the lap it was tapped on, so one sent twice changes nothing twice
     */
    public function lapCount(): int
    {
        return count($this->laps);
    }

    private static function moment(int $milliseconds): DateTimeImmutable
    {
        $moment = DateTimeImmutable::createFromFormat('U.v', sprintf('%d.%03d', intdiv($milliseconds, 1000), $milliseconds % 1000));
        assert($moment !== false);

        return $moment;
    }

    /**
     * The phone may run a little ahead of the server (request delays), never more
     */
    private static function latestMomentShown(DateTimeImmutable $now): DateTimeImmutable
    {
        return $now->modify(sprintf('+%d milliseconds', self::SHOWN_TIME_TOLERANCE_MILLISECONDS));
    }

    private function finishedLapsMilliseconds(): int
    {
        $milliseconds = 0;

        foreach ($this->laps as $lap) {
            $milliseconds += $lap->durationMilliseconds() ?? 0;
        }

        return $milliseconds;
    }

    private function getLastLap(): null|Lap
    {
        if (count($this->laps) === 0) {
            return null;
        }

        return $this->laps[array_key_last($this->laps)];
    }
}
