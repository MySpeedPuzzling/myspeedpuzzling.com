<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Entity;

use DateTimeImmutable;
use DateTimeZone;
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
use SpeedPuzzling\Web\Value\DuplicateDateShift;
use SpeedPuzzling\Web\Value\OnlineAdvanceAccess;
use SpeedPuzzling\Web\Value\OnlineCallsWhilePuzzling;
use SpeedPuzzling\Web\Value\OnlineCameraMode;
use SpeedPuzzling\Web\Value\OnlineConfirmation;
use SpeedPuzzling\Web\Value\OnlineDetectionMode;
use SpeedPuzzling\Web\Value\OnlineJoinCloses;
use SpeedPuzzling\Web\Value\OnlineMissingPieceRule;
use SpeedPuzzling\Web\Value\OnlineToken;
use SpeedPuzzling\Web\Value\OnlineUnfinishedMeasure;
use SpeedPuzzling\Web\Value\RoundClock;

/**
 * A round that uses online timing (docs/features/online-competitions/README.md): participants compete at home on
 * their phones through personal links, the round's stopwatch is the one clock (RoundClock). One row per such round, its
 * settings; a round without a row is untouched by everything online. Changed only through changeSettings(),
 * changeTimingMode(), changeJoining(), changePublishing(), changeUnofficialDays(), changeExtraTime(), changeYoutubeUrl() and
 * changeReferenceImage(), changeCallsWhilePuzzling().
 *
 * A new column decides what a duplicated event does with it: copyTo() and the list in DuplicatedOnlineRoundTest.
 */
#[Entity]
class OnlineRound
{
    // A new round of an organisation with a venue takes unofficial results for this long (EnableOnlineRoundHandler)
    public const int VENUE_UNOFFICIAL_DAYS = 14;
    public const int MAX_UNOFFICIAL_DAYS = 90;
    // Extra time: "up to N min after the limit" (docs/features/online-competitions/extra-time.md)
    public const int MAX_EXTRA_MINUTES = 60;

    /**
     * The join link offers this round (docs/features/online-competitions/join-link.md §2, §3.4) - and until when (D6)
     */
    #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
    #[Column(options: ['default' => false])]
    public bool $joinOpen = false;

    #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
    #[Column(length: 16, enumType: OnlineJoinCloses::class, options: ['default' => 'at_start'])]
    public OnlineJoinCloses $joinCloses = OnlineJoinCloses::AtStart;

    /**
     * Camera on the puzzle or the simple timer (join-link.md D3, §3.1) - every round enabled before 2026-12-09 keeps
     * `required`, the database default
     */
    #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
    #[Column(length: 16, enumType: OnlineCameraMode::class, options: ['default' => 'required'])]
    public OnlineCameraMode $cameraMode = OnlineCameraMode::Required;

    /**
     * The organiser's review or automatic confirmation of a Finished tap (join-link.md D4, §3.2)
     */
    #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
    #[Column(length: 16, enumType: OnlineConfirmation::class, options: ['default' => 'review'])]
    public OnlineConfirmation $confirmation = OnlineConfirmation::Review;

    /**
     * The round publishes its official results by itself at the end (docs/features/online-competitions/venue-parts.md §2
     * "Publishing", Jan 2026-12-17): once nothing waits for a host, at the latest PublishOnlineRoundWhenDone::GIVE_UP_MS
     * after the end - never in review mode (publishesItselfNow()). On for rounds set up while the organisation has a
     * venue; every older round keeps the database default
     */
    #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
    #[Column(options: ['default' => false])]
    public bool $publishesItself = false;

    /**
     * "Ask puzzlers to tap I'm ready" (docs/features/online-competitions/ready-step.md, Jan 2026-12-21): on = the Get ready
     * checklist with its "I'm ready" before the lobby, as every round had it - informative only, a page that never tapped
     * it gets ready by itself at the countdown; off = the puzzler goes from the welcome straight to the lobby and the page
     * says it is ready by itself. Every older round keeps the database default
     */
    #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
    #[Column(options: ['default' => true])]
    public bool $asksReady = true;

    /**
     * For how many days after the round's end somebody who did not take part live may send a time, an unofficial result
     * beside the ranking (docs/features/online-competitions/venue-parts.md §5 "Rules") - 0 = not offered: every older
     * round keeps the database default, nothing opens by a deploy; a round set up while the organisation has a venue
     * gets VENUE_UNOFFICIAL_DAYS (Jan, 2026-12-18)
     */
    #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
    #[Column(type: Types::SMALLINT, options: ['default' => 0])]
    public int $unofficialDays = 0;

    /**
     * Extra time (docs/features/online-competitions/extra-time.md, Jan 2026-12-23): who is not done at the time limit may
     * keep going for up to this many minutes after it - a finish then counts with its full time and is marked "Extra
     * time". Null = off, every round's default: nothing of the round changes. Fixed from the round's start like the
     * camera mode (extraTimeLockedAt()). The round's clock reads it (RoundClock::ofOnlineRound()).
     */
    #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
    #[Column(type: Types::SMALLINT, nullable: true)]
    public null|int $extraMinutes = null;

    /**
     * "Can be solved offline" (docs/features/online-competitions/venue-parts.md §7): who may solve the round before the
     * event, from which day (the event's day, in its time zone; null = from now on), the private address and how many may
     * start (null = no limit) - off for every round until its hosts turn it on
     */
    #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
    #[Column(length: 16, enumType: OnlineAdvanceAccess::class, options: ['default' => 'off'])]
    public OnlineAdvanceAccess $advanceAccess = OnlineAdvanceAccess::Off;

    #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
    #[Column(type: Types::DATE_IMMUTABLE, nullable: true)]
    public null|DateTimeImmutable $advanceFrom = null;

    #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
    #[Column(length: 32, unique: true, nullable: true)]
    public null|string $advanceToken = null;

    #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
    #[Column(type: Types::SMALLINT, nullable: true)]
    public null|int $advanceLimit = null;

    /**
     * "Also after the round": for so many days after its end, counted by the event's days (AdvanceWindow) - 0 = no, every
     * round's default
     */
    #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
    #[Column(type: Types::SMALLINT, options: ['default' => 0])]
    public int $advanceAfterDays = 0;

    /**
     * The hosts allowed it once - never taken back: whoever recorded a run meanwhile stays out of the live round although
     * the choice is off again. A round that never used it is asked nothing about runs, with no statement of its live pages.
     */
    #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
    #[Column(options: ['default' => false])]
    public bool $advanceEverAllowed = false;

    /**
     * The other participants' cameras while people puzzle (docs/features/online-competitions/call-while-puzzling.md) - every
     * older round keeps the database default: nobody. Only changeCallsWhilePuzzling() sets it
     */
    #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
    #[Column(length: 16, enumType: OnlineCallsWhilePuzzling::class, options: ['default' => 'nobody'])]
    public OnlineCallsWhilePuzzling $callsWhilePuzzling = OnlineCallsWhilePuzzling::Nobody;

    /**
     * Since when it is on without a break, null = nobody: who agreed to be shown before that moment is asked again. A Reset
     * of the round leaves it
     */
    #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
    #[Column(type: Types::DATETIME_IMMUTABLE, nullable: true)]
    public null|DateTimeImmutable $callsWhilePuzzlingSince = null;

    public function __construct(
        #[Id]
        #[Immutable]
        #[Column(type: UuidType::NAME, unique: true)]
        public UuidInterface $id,
        #[Immutable]
        #[OneToOne]
        #[JoinColumn(nullable: false, onDelete: 'CASCADE')]
        public CompetitionRound $round,
        #[Immutable]
        #[Column(type: Types::DATETIME_IMMUTABLE)]
        public DateTimeImmutable $enabledAt,
        #[Immutable]
        #[ManyToOne]
        #[JoinColumn(nullable: true, onDelete: 'SET NULL')]
        public null|Player $enabledBy,
        #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
        #[Column(length: 16, enumType: OnlineDetectionMode::class)]
        public OnlineDetectionMode $detectionMode = OnlineDetectionMode::Off,
        // Participants' puzzle cameras go to the media server (Phase 1B)
        #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
        #[Column]
        public bool $videoEnabled = false,
        #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
        #[Column]
        public bool $participantsSeeEachOther = false,
        // The host's studio with invited finishers (Phase 1B)
        #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
        #[Column]
        public bool $studioEnabled = false,
        // The puzzle cameras recorded to object storage
        #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
        #[Column]
        public bool $recordingEnabled = false,
        #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
        #[Column(length: 16, enumType: OnlineUnfinishedMeasure::class)]
        public OnlineUnfinishedMeasure $unfinishedMeasure = OnlineUnfinishedMeasure::PiecesLeft,
        #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
        #[Column(length: 32, enumType: OnlineMissingPieceRule::class)]
        public OnlineMissingPieceRule $missingPieceRule = OnlineMissingPieceRule::CompleteRequired,
        // The organiser's own YouTube stream of the studio (docs/features/online-competitions/obs-youtube.md) - the
        // watch page offers it when the studio is full (Phase 1B)
        #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
        #[Column(length: 255, nullable: true)]
        public null|string $youtubeUrl = null,
        // The organiser's reference image of the motif for the completeness check (docs/features/online-competitions/
        // README.md §5.8): its object key in the primary store (OnlineReferenceImages) - null: the round puzzle's
        // catalogue image is the reference
        #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
        #[Column(length: 255, nullable: true)]
        public null|string $referenceImage = null,
    ) {
    }

    /**
     * The same settings for the round of a duplicated event (DuplicateCompetition; every column's decision:
     * docs/features/online-competitions/venue-parts.md "As built: season"). Nothing that belongs to the one event comes
     * along: the rounds offered by its join link, its private address (a new one is made), its YouTube stream, the picture
     * of its puzzle's motif. The first day of solving in advance moves with the event.
     */
    public function copyTo(UuidInterface $id, CompetitionRound $round, DateTimeImmutable $now, null|Player $by, DuplicateDateShift $shift): self
    {
        $copy = new self(
            id: $id,
            round: $round,
            enabledAt: $now,
            enabledBy: $by,
        );
        $copy->changeTimingMode($this->cameraMode, $this->confirmation);
        // Not offered by a join link: the copy has none of its own yet (EnableOnlineJoin)
        $copy->takeSettingsOf($this, $shift, $now);

        return $copy;
    }

    /**
     * Every setting of another round but how people take part (the camera mode) and whether the join link offers it: those
     * stay this round's. What only a camera round has (live video, finish detection…) and how the taps become results come
     * from a round with the same camera mode - another one says nothing about them.
     */
    public function takeSettingsOf(self $other, DuplicateDateShift $shift, DateTimeImmutable $now): void
    {
        $camera = $other->cameraMode === $this->cameraMode ? $other : $this;
        $this->changeSettings(
            detectionMode: $camera->detectionMode,
            videoEnabled: $camera->videoEnabled,
            participantsSeeEachOther: $camera->participantsSeeEachOther,
            studioEnabled: $camera->studioEnabled,
            recordingEnabled: $camera->recordingEnabled,
            unfinishedMeasure: $other->unfinishedMeasure,
            missingPieceRule: $other->missingPieceRule,
            confirmation: $camera->confirmation,
        );
        $this->changeCallsWhilePuzzling($camera->callsWhilePuzzling, $now);
        $this->changeJoining($this->joinOpen, $other->joinCloses);
        $this->changePublishing($other->publishesItself);
        $this->changeReadyStep($other->asksReady);
        $this->changeUnofficialDays($other->unofficialDays);
        $this->changeExtraTime($other->extraMinutes);
        $this->changeAdvanceSolving($other->advanceAccess, $shift->apply($other->advanceFrom), $other->advanceLimit, $other->advanceAfterDays);
    }

    /**
     * Who may solve the round in advance (venue-parts.md §7) - a run that has started goes on whatever this becomes. The
     * private address is made the first time it is asked for, and stays while the choice moves there and back.
     */
    public function changeAdvanceSolving(OnlineAdvanceAccess $access, null|DateTimeImmutable $from, null|int $limit, int $afterDays): void
    {
        $this->advanceAccess = $access;
        $this->advanceEverAllowed = $this->advanceEverAllowed || $access !== OnlineAdvanceAccess::Off;
        $this->advanceFrom = $from;
        $this->advanceLimit = $access->mayBeLimited() ? $limit : null;
        $this->advanceAfterDays = max(0, $afterDays);

        if ($access === OnlineAdvanceAccess::Link) {
            $this->advanceToken ??= OnlineToken::generate();
        }
    }

    /**
     * The event moved and its rounds with it (EventDateShift): the first day for solving in advance stays as many days
     * before the round. A day that has come stays - people were told it is open.
     */
    public function moveAdvanceFromBy(DuplicateDateShift $shift, DateTimeImmutable $now): void
    {
        $today = $now->setTimezone(new DateTimeZone($this->round->displayTimezone()))->format('Y-m-d');

        if ($this->advanceFrom !== null && $this->advanceFrom->format('Y-m-d') > $today) {
            $this->advanceFrom = $shift->apply($this->advanceFrom);
        }
    }

    /**
     * A new private address - the one before opens nothing any more
     */
    public function renewAdvanceAddress(): void
    {
        $this->advanceToken = OnlineToken::generate();
    }

    /**
     * A new reference image (its object key), or none (null) - answers the key it replaced, whose object the caller
     * deletes after the commit (DeleteOnlineReferenceImage)
     */
    public function changeReferenceImage(null|string $objectKey): null|string
    {
        $previous = $this->referenceImage;
        $this->referenceImage = $objectKey;

        return $previous === $objectKey ? null : $previous;
    }

    /**
     * The studio's YouTube stream - null or empty: none. Only a YouTube address over https is ever linked
     * (OnlineWatchController::youtubeLink()).
     */
    public function changeYoutubeUrl(null|string $youtubeUrl): void
    {
        $youtubeUrl = trim($youtubeUrl ?? '');

        $this->youtubeUrl = $youtubeUrl === '' ? null : $youtubeUrl;
    }

    /**
     * Finish detection is fixed from the round's start until a Reset (docs/features/online-competitions/README.md §5.7):
     * once a start is set - scheduled, counting down, running or over - the phones decided what they do with raised
     * hands, the review reads them by the same rule. Only a round waiting for its start (never started, or Reset) may
     * change it. The one rule - the settings form (the field disabled) and UpdateOnlineRoundSettingsHandler (a refusal).
     */
    public function detectionModeLockedAt(DateTimeImmutable $now): bool
    {
        return RoundClock::fromRound($this->round, $now)->isWaiting() === false;
    }

    /**
     * How participants take part and how their taps become results (join-link.md §3.1, §3.2) - kept apart from
     * changeSettings(), whose callers stay as they are
     */
    public function changeTimingMode(OnlineCameraMode $cameraMode, OnlineConfirmation $confirmation): void
    {
        $this->changeSettings(
            detectionMode: $this->detectionMode,
            videoEnabled: $this->videoEnabled,
            participantsSeeEachOther: $this->participantsSeeEachOther,
            studioEnabled: $this->studioEnabled,
            recordingEnabled: $this->recordingEnabled,
            unfinishedMeasure: $this->unfinishedMeasure,
            missingPieceRule: $this->missingPieceRule,
            cameraMode: $cameraMode,
            confirmation: $confirmation,
        );
    }

    /**
     * Whether the join link offers this round and until when (join-link.md §3.4, D6)
     */
    public function changeJoining(bool $joinOpen, OnlineJoinCloses $joinCloses): void
    {
        $this->joinOpen = $joinOpen;
        $this->joinCloses = $joinCloses;
    }

    /**
     * The camera mode is fixed by the same rule as finish detection (join-link.md §3.1): from the round's start until a
     * Reset the phones decided whether they film - only a round waiting for its start may switch it.
     */
    public function cameraModeLockedAt(DateTimeImmutable $now): bool
    {
        return $this->detectionModeLockedAt($now);
    }

    /**
     * Every setting at once - call it with named arguments (UpdateOnlineRoundSettings). The camera mode and the
     * confirmation are optional (null = kept as they are - the callers from before the join link pass neither).
     *
     * The simple timer (camera mode `none`, join-link.md §3.1) has no camera: finish detection is forced `off`, live
     * video, participants seeing each other, the studio and the recording are forced off - whatever was asked. The one
     * place of that rule: the settings form hides those fields, the internal API and the wizard go through here.
     */
    public function changeSettings(
        OnlineDetectionMode $detectionMode,
        bool $videoEnabled,
        bool $participantsSeeEachOther,
        bool $studioEnabled,
        bool $recordingEnabled,
        OnlineUnfinishedMeasure $unfinishedMeasure,
        OnlineMissingPieceRule $missingPieceRule,
        null|OnlineCameraMode $cameraMode = null,
        null|OnlineConfirmation $confirmation = null,
    ): void {
        $this->cameraMode = $cameraMode ?? $this->cameraMode;
        $this->confirmation = $confirmation ?? $this->confirmation;
        $withCamera = $this->cameraMode === OnlineCameraMode::Required;

        $this->detectionMode = $withCamera ? $detectionMode : OnlineDetectionMode::Off;
        $this->videoEnabled = $withCamera && $videoEnabled;
        $this->participantsSeeEachOther = $withCamera && $participantsSeeEachOther;
        $this->studioEnabled = $withCamera && $studioEnabled;
        $this->recordingEnabled = $withCamera && $recordingEnabled;
        $this->unfinishedMeasure = $unfinishedMeasure;
        $this->missingPieceRule = $missingPieceRule;

        if ($this->participantsMeetInVideo() === false) {
            $this->callsWhilePuzzling = OnlineCallsWhilePuzzling::Nobody;
            $this->callsWhilePuzzlingSince = null;
        }
    }

    /**
     * The other participants' cameras while people puzzle. Only where they see each other at all: with the camera, live video
     * and "Participants see each other" - else it stays nobody. Turned on, `callsWhilePuzzlingSince` is the moment; going
     * from one of the two values to the other leaves it (the same people are shown, nobody is asked again).
     */
    public function changeCallsWhilePuzzling(OnlineCallsWhilePuzzling $calls, DateTimeImmutable $now): void
    {
        $this->callsWhilePuzzling = $this->participantsMeetInVideo() ? $calls->asShown() : OnlineCallsWhilePuzzling::Nobody;
        $this->callsWhilePuzzlingSince = $this->callsWhilePuzzling === OnlineCallsWhilePuzzling::Nobody
            ? null
            // Whole seconds, as the column keeps it: participants answer for this very moment
            : $this->callsWhilePuzzlingSince ?? $now->setMicrosecond(0);
    }

    /**
     * Each participant is asked before the start: from then until a Reset it only goes down - to nobody at any time
     */
    public function mayChangeCallsWhilePuzzlingTo(OnlineCallsWhilePuzzling $calls, DateTimeImmutable $now): bool
    {
        return $calls->isMoreThan($this->callsWhilePuzzling) === false || $this->cameraModeLockedAt($now) === false;
    }

    private function participantsMeetInVideo(): bool
    {
        return $this->videoEnabled && $this->participantsSeeEachOther;
    }

    public function usesCamera(): bool
    {
        return $this->cameraMode === OnlineCameraMode::Required;
    }

    /**
     * Whether the round's people have a place in the day's video hall (venue-parts.md §3 "As built: A4"): the puzzle cameras
     * stream (`videoEnabled`), or the round is a simple timer - no puzzle camera, but the Stage and the Lounge with a talking
     * camera. Both only where live video is available at all (LiveVideoSettings, the callers). `videoEnabled` keeps its own
     * meaning: the hosts' camera console, the Puzzle wall and finish detection still read it, so nothing films a puzzle.
     */
    public function hasHall(): bool
    {
        return $this->videoEnabled || $this->cameraMode === OnlineCameraMode::None;
    }

    /**
     * Whether the hosts can go live for the round's people (venue-parts.md §3 "As built: hosts are heard in every round"):
     * in every online round, whatever its cameras do - a camera on the puzzle for the proof photos, or Live video off,
     * says something about the puzzlers' cameras and nothing about the hosts. Where live video is available at all
     * (LiveVideoSettings, the callers). Not hasHall(): that one also opens the Lounge's microphone and camera
     */
    public function hostsCanBeHeard(): bool
    {
        return true;
    }

    /**
     * Whether the round's people are in the hall to hear and see the hosts and for nothing else: Live video is off and the
     * camera is for the photos, so their key sends nothing at all (LiveVideoRole::Viewer, LiveVideoKeys::participant())
     */
    public function puzzlersOnlyListen(): bool
    {
        return $this->hostsCanBeHeard() && $this->hasHall() === false;
    }

    public function confirmsAutomatically(): bool
    {
        return $this->confirmation === OnlineConfirmation::Automatic;
    }

    /**
     * Whether the round publishes its results by itself at the end (venue-parts.md §2 "Publishing")
     */
    public function changePublishing(bool $publishesItself): void
    {
        $this->publishesItself = $publishesItself;
    }

    /**
     * Whether the puzzlers are asked to tap "I'm ready" (ready-step.md) - phones read it from the state's `round.settings`
     */
    public function changeReadyStep(bool $asksReady): void
    {
        $this->asksReady = $asksReady;
    }

    /**
     * The days for sending in an unofficial result after the round's end (venue-parts.md §5) - 0 = off
     */
    public function changeUnofficialDays(int $days): void
    {
        $this->unofficialDays = max(0, min(self::MAX_UNOFFICIAL_DAYS, $days));
    }

    /**
     * Extra time after the limit (extra-time.md): null or 0 = off, else 1..MAX_EXTRA_MINUTES - the caller checks the lock
     * (extraTimeLockedAt()) and the range before
     */
    public function changeExtraTime(null|int $minutes): void
    {
        if ($minutes !== null && $minutes !== 0 && ($minutes < 1 || $minutes > self::MAX_EXTRA_MINUTES)) {
            throw new \InvalidArgumentException(sprintf('Extra time is off or 1-%d minutes.', self::MAX_EXTRA_MINUTES));
        }

        $this->extraMinutes = $minutes === 0 ? null : $minutes;
    }

    /**
     * Extra time is fixed by the camera mode's rule: from the round's start until a Reset the phones know whether time's up
     * ends the round for them
     */
    public function extraTimeLockedAt(DateTimeImmutable $now): bool
    {
        return $this->detectionModeLockedAt($now);
    }

    /**
     * The switch counts only while the results are recorded automatically - a round in review mode is never published by
     * itself, whatever the switch says
     */
    public function publishesItselfNow(): bool
    {
        return $this->publishesItself && $this->confirmsAutomatically();
    }
}
