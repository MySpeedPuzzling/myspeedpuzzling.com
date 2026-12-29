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
use SpeedPuzzling\Web\Value\OnlineAdvanceReleaseProblem;
use SpeedPuzzling\Web\Value\OnlineAdvanceRunStatus;
use SpeedPuzzling\Web\Value\OnlineUnfinishedMeasure;
use SpeedPuzzling\Web\Value\RoundEntryResult;

/**
 * One try at solving a round in advance (docs/features/online-competitions/venue-parts.md §7): the code shown beside the
 * closed box, the server's clock, the person's sending, the host's decision, and the moment it became an official
 * result. **It is no result until `releasedAt`** - no page but the hosts' own and the person's own reads this table
 * (OnlineEntryMediaReadersTest).
 *
 * Its pictures are OnlineEntryMedia of the person's online entry with `advanceRun` set, its events OnlineAdvanceEvent. A
 * pair/team has one run per entry, on the entry's holder, like a live round.
 *
 * Changed only through its methods.
 */
#[Entity]
class OnlineAdvanceRun
{
    // "10 s countdown" - the box is opened on camera at the end of it
    public const int COUNTDOWN_SECONDS = 10;
    // A round without a time limit: a run left without Done ends then
    public const int NO_LIMIT_MINUTES = 12 * 60;
    // The code proves the day: one shown longer ago is made anew before the start
    public const int CODE_VALID_SECONDS = 30 * 60;
    public const int NOTE_MAX_LENGTH = 500;
    public const int REASON_MAX_LENGTH = 500;

    #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
    #[Column(length: 16, enumType: OnlineAdvanceRunStatus::class)]
    public OnlineAdvanceRunStatus $status = OnlineAdvanceRunStatus::Prepared;

    // The server's start (epoch ms, after the countdown) - also the run's key on its time-lapse pictures
    #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
    #[Column(type: Types::BIGINT, nullable: true)]
    public null|int $startedAtMs = null;

    // When it ends without a Done: the round's time limit as it was at the start
    #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
    #[Column(type: Types::BIGINT, nullable: true)]
    public null|int $endsAtMs = null;

    // The device whose page started it (the camera)
    #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
    #[Column(length: 64, nullable: true)]
    public null|string $deviceId = null;

    #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
    #[Column(type: Types::DATETIME_IMMUTABLE, nullable: true)]
    public null|DateTimeImmutable $sentAt = null;

    // What was sent: the finish's moment, or the pieces at the end of the time as the person counted them
    #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
    #[Column(type: Types::BIGINT, nullable: true)]
    public null|int $finishedAtMs = null;

    #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
    #[Column(nullable: true)]
    public null|int $reportedPieces = null;

    #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
    #[Column(length: 16, nullable: true, enumType: OnlineUnfinishedMeasure::class)]
    public null|OnlineUnfinishedMeasure $reportedMeasure = null;

    #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
    #[Column(length: self::NOTE_MAX_LENGTH, nullable: true)]
    public null|string $note = null;

    // "Was this your first try?" - their own answer, never assumed. Kept here until the result is official, so that nothing
    // of it stands on the round's entry before (AdvanceRunRelease)
    #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
    #[Column(nullable: true)]
    public null|bool $firstTry = null;

    #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
    #[ManyToOne]
    #[JoinColumn(nullable: true, onDelete: 'SET NULL')]
    public null|Player $decidedBy = null;

    #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
    #[Column(type: Types::DATETIME_IMMUTABLE, nullable: true)]
    public null|DateTimeImmutable $decidedAt = null;

    // Said to the person when it was refused
    #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
    #[Column(length: self::REASON_MAX_LENGTH, nullable: true)]
    public null|string $reason = null;

    // The accepted result: exactly one of them
    #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
    #[Column(nullable: true)]
    public null|int $acceptedSeconds = null;

    #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
    #[Column(nullable: true)]
    public null|int $acceptedPiecesPlaced = null;

    // The host accepted another result than the one sent: a value they typed, not the person's own
    #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
    #[Column(options: ['default' => false])]
    public bool $acceptedCorrected = false;

    // A host gave another try after this one. As long as nobody has begun it this one may still be finished, sent and
    // accepted (a phone that had no network comes back) - accepting it closes the other try
    #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
    #[Column(type: Types::DATETIME_IMMUTABLE, nullable: true)]
    public null|DateTimeImmutable $anotherTryAt = null;

    #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
    #[ManyToOne]
    #[JoinColumn(nullable: true, onDelete: 'SET NULL')]
    public null|Player $anotherTryBy = null;

    // When it became an official result
    #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
    #[Column(type: Types::DATETIME_IMMUTABLE, nullable: true)]
    public null|DateTimeImmutable $releasedAt = null;

    #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
    #[Column(length: 16, nullable: true, enumType: OnlineAdvanceReleaseProblem::class)]
    public null|OnlineAdvanceReleaseProblem $releaseProblem = null;

    public function __construct(
        #[Id]
        #[Immutable]
        #[Column(type: UuidType::NAME, unique: true)]
        public UuidInterface $id,
        #[Immutable]
        #[ManyToOne]
        #[JoinColumn(nullable: false, onDelete: 'CASCADE')]
        public OnlineEntry $onlineEntry,
        // Whose personal link it was prepared on - a member's of a pair/team
        #[Immutable]
        #[ManyToOne]
        #[JoinColumn(nullable: true, onDelete: 'SET NULL')]
        public null|CompetitionParticipant $startedBy,
        // Written on a paper beside the closed box - new for each run
        #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
        #[Column(length: 8)]
        public string $code,
        #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
        #[Column(type: Types::DATETIME_IMMUTABLE)]
        public DateTimeImmutable $codeMadeAt,
        #[Immutable]
        #[Column(type: Types::DATETIME_IMMUTABLE)]
        public DateTimeImmutable $createdAt,
    ) {
    }

    public function isCodeValid(DateTimeImmutable $now): bool
    {
        return $this->codeMadeAt > $now->modify(sprintf('-%d seconds', self::CODE_VALID_SECONDS));
    }

    /**
     * A new code for a box that was not photographed in time - the pictures with the one before prove nothing any more
     */
    public function renewCode(string $code, DateTimeImmutable $now): void
    {
        $this->expect($this->status === OnlineAdvanceRunStatus::Prepared);
        $this->code = $code;
        $this->codeMadeAt = $now;
    }

    public function start(int $startedAtMs, null|int $minutesLimit, null|string $deviceId): void
    {
        $this->expect($this->status === OnlineAdvanceRunStatus::Prepared);
        $this->status = OnlineAdvanceRunStatus::Running;
        $this->startedAtMs = $startedAtMs;
        $this->endsAtMs = $startedAtMs + ($minutesLimit ?? self::NO_LIMIT_MINUTES) * 60_000;
        $this->deviceId = $deviceId;
    }

    public function startedAt(): null|DateTimeImmutable
    {
        return $this->startedAtMs === null ? null : new DateTimeImmutable('@' . intdiv($this->startedAtMs, 1000));
    }

    /**
     * Its time is over - with a Done or without (the run was left)
     */
    public function hasRunOut(int $nowMs): bool
    {
        return $this->endsAtMs !== null && $nowMs >= $this->endsAtMs;
    }

    /**
     * The clock runs: started, not sent, the time not over
     */
    public function isOnTheClock(int $nowMs): bool
    {
        return $this->status === OnlineAdvanceRunStatus::Running && $this->hasRunOut($nowMs) === false;
    }

    /**
     * Exactly one of `$finishedAtMs` and `$pieces` (with the measure they were counted in)
     */
    public function send(null|int $finishedAtMs, null|int $pieces, null|OnlineUnfinishedMeasure $measure, null|string $note, DateTimeImmutable $now): void
    {
        $this->expect($this->status === OnlineAdvanceRunStatus::Running && ($finishedAtMs === null) !== ($pieces === null) && ($pieces === null) === ($measure === null));
        $this->status = OnlineAdvanceRunStatus::Sent;
        $this->sentAt = $now;
        $this->finishedAtMs = $finishedAtMs;
        $this->reportedPieces = $pieces;
        $this->reportedMeasure = $measure;
        $this->note = $note;
    }

    public function answerFirstTry(bool $firstTry): void
    {
        $this->expect(in_array($this->status, [OnlineAdvanceRunStatus::Sent, OnlineAdvanceRunStatus::Accepted], true));
        $this->firstTry = $firstTry;
    }

    /**
     * Seconds of the solve as sent - whole seconds, rounded down as the live round's
     */
    public function sentSeconds(): null|int
    {
        return $this->finishedAtMs === null || $this->startedAtMs === null ? null : intdiv($this->finishedAtMs - $this->startedAtMs, 1000);
    }

    /**
     * A host accepted it: held until the round is over
     *
     * @param bool $corrected not what was sent
     */
    public function accept(null|int $seconds, null|int $piecesPlaced, bool $corrected, Player $by, DateTimeImmutable $now): void
    {
        $this->expect($this->mayBeDecided() && ($seconds === null) !== ($piecesPlaced === null));
        $this->status = OnlineAdvanceRunStatus::Accepted;
        $this->acceptedSeconds = $seconds;
        $this->acceptedPiecesPlaced = $piecesPlaced;
        $this->acceptedCorrected = $corrected;
        // One result: the other try a host gave before this recording arrived is closed
        $this->anotherTryAt = null;
        $this->anotherTryBy = null;
        $this->reason = null;
        $this->releaseProblem = null;
        $this->decidedBy = $by;
        $this->decidedAt = $now;
    }

    public function refuse(string $reason, Player $by, DateTimeImmutable $now): void
    {
        $this->expect($this->mayBeDecided());
        $this->status = OnlineAdvanceRunStatus::Refused;
        $this->acceptedSeconds = null;
        $this->acceptedPiecesPlaced = null;
        $this->acceptedCorrected = false;
        $this->reason = $reason;
        $this->releaseProblem = null;
        $this->decidedBy = $by;
        $this->decidedAt = $now;
    }

    /**
     * Whoever is filmed (the holder of the entry, the member of a pair/team it was started by) withdrew the consent to
     * online photos: the recording goes, and nobody can check it any more - never accepted from then on. A result accepted
     * before stands, as a live round's does.
     */
    public function isConsentWithdrawn(): bool
    {
        return $this->onlineEntry->entry->participant->hasWithdrawnOnlineMediaConsent() || $this->startedBy?->hasWithdrawnOnlineMediaConsent() === true;
    }

    /**
     * Sent and not released - a decision may be changed until the result is official (then it is corrected like any
     * official result, on the results desk)
     */
    public function mayBeDecided(): bool
    {
        return $this->releasedAt === null
            && in_array($this->status, [OnlineAdvanceRunStatus::Sent, OnlineAdvanceRunStatus::Accepted, OnlineAdvanceRunStatus::Refused], true);
    }

    /**
     * The recording does not count and the person may solve the round live - the handler allows it only for a run without
     * a Done (DropAdvanceRunHandler reads the taps), never for one that counts
     */
    public function drop(Player $by, DateTimeImmutable $now): void
    {
        $this->expect($this->finishedAtMs === null && $this->releasedAt === null && $this->status !== OnlineAdvanceRunStatus::Accepted);
        $this->status = OnlineAdvanceRunStatus::Dropped;
        $this->decidedBy = $by;
        $this->decidedAt = $now;
    }

    /**
     * A host gives another try after this one - a run started and neither accepted nor waiting for a decision
     */
    public function giveAnotherTry(Player $by, DateTimeImmutable $now): void
    {
        $this->expect($this->mayBeFollowedByAnother());
        $this->anotherTryAt = $now;
        $this->anotherTryBy = $by;
    }

    /**
     * Sent, although a host had given another try before it arrived - they say whether it counts
     */
    public function wasSentAfterAnotherTry(): bool
    {
        return $this->status === OnlineAdvanceRunStatus::Sent && $this->anotherTryAt !== null;
    }

    public function mayBeFollowedByAnother(): bool
    {
        return $this->startedAtMs !== null && in_array($this->status, [OnlineAdvanceRunStatus::Running, OnlineAdvanceRunStatus::Refused, OnlineAdvanceRunStatus::Dropped], true);
    }

    /**
     * The person solved (or began to solve) the round with it: no live run beside it
     */
    public function keepsOutOfTheLiveRound(): bool
    {
        return $this->startedAtMs !== null && $this->status !== OnlineAdvanceRunStatus::Dropped;
    }

    /**
     * The account behind it was deleted: their words go, and a run of their own that is no official result yet never
     * becomes one - `$own` false for a pair's/team's, which is the others' too
     */
    public function forgetDeletedAccount(bool $own, DateTimeImmutable $now): void
    {
        $this->note = null;
        $this->reason = null;

        if ($own && $this->releasedAt === null && $this->status !== OnlineAdvanceRunStatus::Dropped) {
            $this->status = OnlineAdvanceRunStatus::Dropped;
            $this->decidedBy = null;
            $this->decidedAt = $now;
        }
    }

    public function isHeld(): bool
    {
        return $this->status === OnlineAdvanceRunStatus::Accepted && $this->releasedAt === null;
    }

    /**
     * What the host accepted - the official result its release writes
     */
    public function acceptedResult(): RoundEntryResult
    {
        return $this->acceptedSeconds !== null
            ? RoundEntryResult::finished($this->acceptedSeconds)
            : RoundEntryResult::unfinished($this->acceptedPiecesPlaced ?? 0);
    }

    public function release(DateTimeImmutable $now): void
    {
        $this->expect($this->isHeld());
        $this->releasedAt = $now;
        $this->releaseProblem = null;
    }

    public function releaseFailed(OnlineAdvanceReleaseProblem $problem): void
    {
        $this->expect($this->isHeld());
        $this->releaseProblem = $problem;
    }

    /**
     * The handlers check first and answer with a refusal - getting here otherwise is a bug
     */
    private function expect(bool $condition): void
    {
        if ($condition === false) {
            throw new \LogicException(sprintf('Not possible for a run in advance that is %s.', $this->status->value));
        }
    }
}
