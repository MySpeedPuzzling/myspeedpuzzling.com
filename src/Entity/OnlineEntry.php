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
use Doctrine\ORM\Mapping\OneToOne;
use JetBrains\PhpStorm\Immutable;
use Ramsey\Uuid\Doctrine\UuidType;
use Ramsey\Uuid\UuidInterface;
use SpeedPuzzling\Web\Value\OnlineConfirmedSource;
use SpeedPuzzling\Web\Value\OnlineResultPhotoAnswers;
use SpeedPuzzling\Web\Value\OnlineResultPhotoChoice;
use SpeedPuzzling\Web\Value\OnlineReviewStatus;
use SpeedPuzzling\Web\Value\OnlineUnfinishedMeasure;

/**
 * A participant's online state in one round (docs/features/online-competitions/README.md §5.6, §5.9), created on the
 * first contact of their phone: the device that holds the round, its readiness and clock quality, what the participant
 * reported at time-up, and the review - the confirmed finish moment (epoch ms), where it came from, who confirmed it.
 * The events and the evidence hang off it (OnlineEntryEvent, OnlineEntryMedia).
 *
 * The participant's phone changes the device, readiness, clock and reported fields (RecordOnlineEntryEvents), the review
 * the rest (ConfirmOnlineResult) - through the public properties, confirm() and addFlag(); a Reset of the round clears
 * what belonged to the run that was (startFreshRun()). The reported pieces are always the current run's.
 */
#[Entity]
class OnlineEntry
{
    // The device that holds the round - the latest one that opened the camera takes over
    #[Column(length: 64, nullable: true)]
    public null|string $activeDeviceId = null;

    #[Column(type: Types::DATETIME_IMMUTABLE, nullable: true)]
    public null|DateTimeImmutable $readyAt = null;

    // The device's server-clock offset and the round trip of the sample it came from (README §5.2)
    #[Column(type: Types::FLOAT, nullable: true)]
    public null|float $clockOffsetMs = null;

    #[Column(type: Types::FLOAT, nullable: true)]
    public null|float $clockRttMs = null;

    // The official finish moment in epoch milliseconds, once confirmed - null while pending or when unfinished
    #[Column(type: Types::BIGINT, nullable: true)]
    public null|int $confirmedMomentMs = null;

    #[Column(length: 16, nullable: true, enumType: OnlineConfirmedSource::class)]
    public null|OnlineConfirmedSource $confirmedSource = null;

    // What the participant reported at time-up when unfinished - pieces left or placed, the round's measure
    #[Column(length: 16, nullable: true, enumType: OnlineUnfinishedMeasure::class)]
    public null|OnlineUnfinishedMeasure $reportedMeasure = null;

    #[Column(nullable: true)]
    public null|int $reportedPieces = null;

    #[Column(length: 16, enumType: OnlineReviewStatus::class)]
    public OnlineReviewStatus $reviewStatus = OnlineReviewStatus::Pending;

    // Who decided - with $autoConfirmedAt set: who removed the result that was recorded automatically
    #[ManyToOne]
    #[JoinColumn(nullable: true, onDelete: 'SET NULL')]
    public null|Player $reviewedBy = null;

    #[Column(type: Types::DATETIME_IMMUTABLE, nullable: true)]
    public null|DateTimeImmutable $reviewedAt = null;

    // When the confirmation was made by itself (docs/features/online-competitions/join-link.md D4, §3.2) - the review
    // shows "recorded automatically"; null = confirmed by a reviewer, or not confirmed
    #[Column(type: Types::DATETIME_IMMUTABLE, nullable: true)]
    public null|DateTimeImmutable $autoConfirmedAt = null;

    /**
     * What the review should look at ("arrived late", "camera lost", ...) - each flag once, see addFlag()
     *
     * @var list<string>
     */
    #[Column(type: Types::JSONB, options: ['default' => '[]'])]
    public array $flags = [];

    // The result's way to the profile (docs/features/online-competitions/venue-parts.md §1 "The photo", "First try"),
    // answered in the window after Done and applied by AddOnlineResultToProfileHandler: the finish photo it takes (the
    // still OnlineResultPhotoPick found - remembered so the window and the add show the same one), whether the player
    // kept it, whether others see it (null = the player's own default for new photos) and who decided that - read only
    // through photoAnswersOf(); their answer to "Was it your first time with this puzzle?" - null = not answered: never
    // preselected, the result has no first-try mark until then
    #[ManyToOne]
    #[JoinColumn(nullable: true, onDelete: 'SET NULL')]
    public null|OnlineEntryMedia $resultPhotoMedia = null;

    #[Column(length: 8, nullable: true, enumType: OnlineResultPhotoChoice::class)]
    private null|OnlineResultPhotoChoice $resultPhotoChoice = null;

    #[Column(nullable: true)]
    private null|bool $resultPhotoPublic = null;

    #[ManyToOne]
    #[JoinColumn(nullable: true, onDelete: 'SET NULL')]
    private null|CompetitionParticipant $resultPhotoDecidedBy = null;

    #[Column(nullable: true)]
    public null|bool $resultFirstTry = null;

    public function __construct(
        #[Id]
        #[Immutable]
        #[Column(type: UuidType::NAME, unique: true)]
        public UuidInterface $id,
        // The participant in the round (a solo round's entry)
        #[Immutable]
        #[OneToOne]
        #[JoinColumn(nullable: false, onDelete: 'CASCADE')]
        public CompetitionParticipantRound $entry,
        #[Immutable]
        #[Column(type: Types::DATETIME_IMMUTABLE)]
        public DateTimeImmutable $firstSeenAt,
    ) {
    }

    /**
     * The reviewer's decision: the finish moment (null = unfinished, the pieces go to the official result) and where it
     * came from. Confirming again overwrites the previous decision.
     */
    public function confirm(null|int $momentMs, OnlineConfirmedSource $source, Player $reviewer, DateTimeImmutable $reviewedAt): void
    {
        $this->confirmedMomentMs = $momentMs;
        $this->confirmedSource = $source;
        $this->reviewStatus = OnlineReviewStatus::Confirmed;
        $this->reviewedBy = $reviewer;
        $this->reviewedAt = $reviewedAt;
        // A person decided - no longer recorded automatically
        $this->autoConfirmedAt = null;
    }

    /**
     * The automatic confirmation of a round whose taps are recorded by themselves (join-link.md D4, §3.2): the same
     * decision without a reviewer - the review shows it as "recorded automatically" until a person confirms another one
     * (confirm()).
     */
    public function confirmAutomatically(null|int $momentMs, OnlineConfirmedSource $source, DateTimeImmutable $confirmedAt): void
    {
        $this->confirmedMomentMs = $momentMs;
        $this->confirmedSource = $source;
        $this->reviewStatus = OnlineReviewStatus::Confirmed;
        $this->reviewedBy = null;
        $this->reviewedAt = $confirmedAt;
        $this->autoConfirmedAt = $confirmedAt;
    }

    /**
     * The puzzler took back the finish the automatic confirmation recorded ("Keep puzzling", or an undo that arrived
     * late): nothing is decided any more (OnlineAutoConfirmation - the official result is cleared in the same step). Or a
     * host took back the result they had entered over it (OnlineHostResultTakenBack).
     */
    public function withdrawAutomaticConfirmation(): void
    {
        if ($this->autoConfirmedAt === null) {
            throw new \LogicException('Only a confirmation made by itself is taken back.');
        }

        $this->confirmedMomentMs = null;
        $this->confirmedSource = null;
        $this->reviewStatus = OnlineReviewStatus::Pending;
        $this->reviewedBy = null;
        $this->reviewedAt = null;
        $this->autoConfirmedAt = null;
    }

    /**
     * A host removed the result recorded automatically (OnlineHostResultTakenBack): their word about this finish, so it is
     * never recorded by itself again in this run - whatever they type over the empty entry and take back later.
     */
    public function automaticResultRemoved(Player $by, DateTimeImmutable $at): void
    {
        if ($this->autoConfirmedAt === null) {
            throw new \LogicException('Only a result recorded automatically is removed as one.');
        }

        $this->reviewedBy = $by;
        $this->reviewedAt = $at;
    }

    public function isAutomaticResultRemoved(): bool
    {
        return $this->autoConfirmedAt !== null && $this->reviewedBy !== null;
    }

    /**
     * A Reset of the round starts a fresh run (ResetRoundStopwatchHandler): what belongs to the run that was - the
     * pieces reported at its time-up and the review's decision - is cleared. The device holding the entry, its
     * readiness and clock stay (the participant set up once), and the events stay stored: the review reads them as an
     * earlier run's.
     */
    public function startFreshRun(): void
    {
        $this->reportedMeasure = null;
        $this->reportedPieces = null;
        $this->confirmedMomentMs = null;
        $this->confirmedSource = null;
        $this->reviewStatus = OnlineReviewStatus::Pending;
        $this->reviewedBy = null;
        $this->reviewedAt = null;
        $this->autoConfirmedAt = null;
    }

    /**
     * The photo kept or taken off ("Remove") by the one whose profile the result goes to
     */
    public function chooseResultPhoto(OnlineResultPhotoChoice $choice, CompetitionParticipant $by): void
    {
        $this->photoIsDecidedBy($by);
        $this->resultPhotoChoice = $choice;
    }

    public function showResultPhotoToOthers(bool $public, CompetitionParticipant $by): void
    {
        $this->photoIsDecidedBy($by);
        $this->resultPhotoPublic = $public;
    }

    /**
     * What this person decided about the photo on their profile. The entry is a pair's or team's one: what a teammate
     * answered before the result went to this person's profile instead (the switch turned off, an account unlinked) is
     * never theirs. Nobody known (an answer from before that was stored) = a solo entry's own person.
     */
    public function photoAnswersOf(CompetitionParticipant $participant): OnlineResultPhotoAnswers
    {
        $decidedBy = $this->resultPhotoDecidedBy ?? ($this->entry->team === null ? $this->entry->participant : null);

        return $decidedBy?->id->equals($participant->id) === true
            ? new OnlineResultPhotoAnswers($this->resultPhotoChoice, $this->resultPhotoPublic)
            : new OnlineResultPhotoAnswers();
    }

    /**
     * Another one than before: nothing of the other one's answers stays
     */
    private function photoIsDecidedBy(CompetitionParticipant $by): void
    {
        $answers = $this->photoAnswersOf($by);
        $this->resultPhotoChoice = $answers->choice;
        $this->resultPhotoPublic = $answers->public;
        $this->resultPhotoDecidedBy = $by;
    }

    public function answerFirstTry(bool $firstTry): void
    {
        $this->resultFirstTry = $firstTry;
    }

    public function addFlag(string $flag): void
    {
        if (in_array($flag, $this->flags, true) === false) {
            $this->flags[] = $flag;
        }
    }
}
