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
use SpeedPuzzling\Web\Value\StopwatchKind;
use SpeedPuzzling\Web\Value\StopwatchStatus;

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
     * May this player use it: see it, name it, say which puzzle it is. The read side's same question: GetStopwatch::byId()
     * with a player's id
     */
    public function isUsedBy(Player $player): bool
    {
        return $this->isOwnedBy($player);
    }

    /**
     * Is it this player's own: only the owner starts, stops, continues and deletes it. Ask this one when in doubt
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

        $this->laps[] = Lap::start($now);
        $this->status = StopwatchStatus::Running;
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

            // The phone may run a little ahead of the server (request delays), never more
            $latestEnd = $now->modify(sprintf('+%d milliseconds', self::SHOWN_TIME_TOLERANCE_MILLISECONDS));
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
     * May somebody else join it now. One that has started cannot be joined yet: their own clock would have to begin with it
     */
    public function canBeJoined(): bool
    {
        return $this->kind === StopwatchKind::Each && $this->status === StopwatchStatus::NotStarted;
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
        $this->countdownSeconds = $old->countdownSeconds;
    }

    /**
     * How many laps it has - a Stop or Continue names the lap it was tapped on, so one sent twice changes nothing twice
     */
    public function lapCount(): int
    {
        return count($this->laps);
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
