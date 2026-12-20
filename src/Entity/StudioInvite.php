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
use SpeedPuzzling\Web\Value\StudioInviteStatus;
use SpeedPuzzling\Web\Value\StudioPlace;

/**
 * An invitation to the studio of an online round (docs/features/online-competitions/README.md §5.12 "The studio flow",
 * contract phase-1b.md §4): the host asks a finisher to come on air (InviteToStudio), the participant joins or declines
 * (AnswerStudioInvite), the host thanks them (EndStudioGuest) - or the guest leaves the studio ("Leave the studio",
 * LeaveStudio).
 *
 * - One open invitation per participant and round: `invited` (not expired yet) or `joined`.
 * - Unanswered for EXPIRES_AFTER_SECONDS it is expired - checked on read (statusAt()); the stored status says
 *   `expired` only once something wrote it (a new invitation of the participant, an end).
 * - `onAirFrom` is when the guest got their key to the studio (RecordStudioGuestPresence), `onAirTo` when they left or were thanked.
 *
 * - A guest whose pages are all gone is ended too (EndLostStudioGuests), with `connectionLostAt`.
 * - `place` = Stage: an invitation to the event day's stage (AskToStage, AnswerStageInvite, EndStageGuest) - the
 *   same rules, but the guest stays in the hall. The studio's readers never see one (StudioInviteRepository).
 *
 * Changed only through join(), decline(), end(), connectionLost(), expire() and cameOnAir().
 */
#[Entity]
class StudioInvite
{
    public const int EXPIRES_AFTER_SECONDS = 120;

    #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
    #[Column(length: 16, enumType: StudioInviteStatus::class)]
    public StudioInviteStatus $status = StudioInviteStatus::Invited;

    // When the participant joined or declined
    #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
    #[Column(type: Types::DATETIME_IMMUTABLE, nullable: true)]
    public null|DateTimeImmutable $answeredAt = null;

    #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
    #[Column(type: Types::DATETIME_IMMUTABLE, nullable: true)]
    public null|DateTimeImmutable $onAirFrom = null;

    #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
    #[Column(type: Types::DATETIME_IMMUTABLE, nullable: true)]
    public null|DateTimeImmutable $onAirTo = null;

    // Ended because the guest was gone: when a page of theirs was there last - null for every other end
    #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
    #[Column(type: Types::DATETIME_IMMUTABLE, nullable: true)]
    public null|DateTimeImmutable $connectionLostAt = null;

    public function __construct(
        #[Id]
        #[Immutable]
        #[Column(type: UuidType::NAME, unique: true)]
        public UuidInterface $id,
        #[Immutable]
        #[ManyToOne]
        #[JoinColumn(nullable: false, onDelete: 'CASCADE')]
        public CompetitionRound $round,
        #[Immutable]
        #[ManyToOne]
        #[JoinColumn(nullable: false, onDelete: 'CASCADE')]
        public CompetitionParticipant $participant,
        #[Immutable]
        #[ManyToOne]
        #[JoinColumn(nullable: true, onDelete: 'SET NULL')]
        public null|Player $invitedBy,
        #[Immutable]
        #[Column(type: Types::DATETIME_IMMUTABLE)]
        public DateTimeImmutable $invitedAt,
        // The studio of the round, or the event day's stage (venue-parts.md §3 "People on the stage") - the round of a
        // stage invitation is the one the guest's personal link was on that day
        #[Immutable]
        #[Column(length: 8, enumType: StudioPlace::class, options: ['default' => 'studio'])]
        public StudioPlace $place = StudioPlace::Studio,
    ) {
    }

    // A stage guest's lounge camera when they joined: false = the stage turned it on, so leaving turns it off again;
    // true = their own choice before, left alone; null = not a stage guest (yet)
    #[Immutable]
    #[Column(nullable: true)]
    public null|bool $loungeCameraBefore = null;

    /**
     * Joining the stage: remember whether their lounge camera was already their own choice (StageGuestLeaves)
     */
    public function joinedWithLoungeCamera(bool $shownBefore): void
    {
        if ($this->loungeCameraBefore === null) {
            $this->loungeCameraBefore = $shownBefore;
        }
    }

    public function expiresAt(): DateTimeImmutable
    {
        return $this->invitedAt->modify('+' . self::EXPIRES_AFTER_SECONDS . ' seconds');
    }

    /**
     * The status as it is at $now: an invitation nobody answered in time is expired, whatever is stored
     */
    public function statusAt(DateTimeImmutable $now): StudioInviteStatus
    {
        if ($this->status === StudioInviteStatus::Invited && $now >= $this->expiresAt()) {
            return StudioInviteStatus::Expired;
        }

        return $this->status;
    }

    /**
     * Waiting for the participant's answer, or on air - the participant can not be invited again meanwhile
     */
    public function isOpenAt(DateTimeImmutable $now): bool
    {
        $status = $this->statusAt($now);

        return $status === StudioInviteStatus::Invited || $status === StudioInviteStatus::Joined;
    }

    /**
     * The participant comes on air - the studio token is theirs from now on (only from `invited`, AnswerStudioInvite
     * checks the expiry)
     */
    public function join(DateTimeImmutable $at): void
    {
        if ($this->status === StudioInviteStatus::Invited) {
            $this->status = StudioInviteStatus::Joined;
            $this->answeredAt = $at;
        }
    }

    public function decline(DateTimeImmutable $at): void
    {
        if ($this->status === StudioInviteStatus::Invited) {
            $this->status = StudioInviteStatus::Declined;
            $this->answeredAt = $at;
        }
    }

    /**
     * The host's "Thank you", or the guest left the studio: off air. An invitation not answered yet is withdrawn
     * (ended, never on air).
     */
    public function end(DateTimeImmutable $at): void
    {
        if ($this->status === StudioInviteStatus::Joined) {
            $this->status = StudioInviteStatus::Ended;
            $this->onAirTo = $at;
        } elseif ($this->status === StudioInviteStatus::Invited) {
            $this->status = StudioInviteStatus::Ended;
        }
    }

    /**
     * The guest is gone - no page of theirs since $lastSeenAt (StudioGuestPresence): off air since then, and back only with
     * a new invitation
     */
    public function connectionLost(DateTimeImmutable $lastSeenAt): void
    {
        if ($this->status === StudioInviteStatus::Joined) {
            $this->status = StudioInviteStatus::Ended;
            $this->connectionLostAt = $lastSeenAt;
            $this->onAirTo = $this->onAirFrom !== null && $this->onAirFrom > $lastSeenAt ? $this->onAirFrom : $lastSeenAt;
        }
    }

    /**
     * Written once something comes across an invitation that ran out unanswered (statusAt())
     */
    public function expire(): void
    {
        if ($this->status === StudioInviteStatus::Invited) {
            $this->status = StudioInviteStatus::Expired;
        }
    }

    /**
     * The guest joins the studio - the first time counts (a phone asks for a new key when it reconnects)
     */
    public function cameOnAir(DateTimeImmutable $at): void
    {
        if ($this->status === StudioInviteStatus::Joined && $this->onAirFrom === null) {
            $this->onAirFrom = $at;
        }
    }
}
