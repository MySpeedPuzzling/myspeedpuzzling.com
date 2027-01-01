<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Entity;

use DateTimeImmutable;
use Doctrine\ORM\Mapping\Column;
use Doctrine\ORM\Mapping\Entity;
use Doctrine\ORM\Mapping\Id;
use Doctrine\ORM\Mapping\JoinColumn;
use Doctrine\ORM\Mapping\ManyToOne;
use JetBrains\PhpStorm\Immutable;
use Ramsey\Uuid\Doctrine\UuidType;
use Ramsey\Uuid\UuidInterface;
use SpeedPuzzling\Web\Events\NotificationCreated;
use SpeedPuzzling\Web\Value\NotificationType;

#[Entity]
class Notification implements EntityWithEvents
{
    use HasEvents;

    #[Column(nullable: true)]
    public null|DateTimeImmutable $readAt = null;

    public function __construct(
        #[Id]
        #[Immutable]
        #[Column(type: UuidType::NAME, unique: true)]
        public UuidInterface $id,
        #[ManyToOne]
        #[JoinColumn(nullable: false)]
        #[Immutable]
        public Player $player,
        #[Column]
        #[Immutable]
        public NotificationType $type,
        #[Column]
        public DateTimeImmutable $notifiedAt,
        #[ManyToOne]
        #[JoinColumn(onDelete: 'CASCADE')]
        #[Immutable]
        public null|PuzzleSolvingTime $targetSolvingTime = null,
        #[ManyToOne]
        #[JoinColumn(onDelete: 'SET NULL')]
        #[Immutable]
        public null|LentPuzzleTransfer $targetTransfer = null,
        #[ManyToOne]
        #[JoinColumn(onDelete: 'CASCADE')]
        #[Immutable]
        public null|PuzzleChangeRequest $targetChangeRequest = null,
        #[ManyToOne]
        #[JoinColumn(onDelete: 'CASCADE')]
        #[Immutable]
        public null|PuzzleMergeRequest $targetMergeRequest = null,
        #[ManyToOne]
        #[JoinColumn(onDelete: 'CASCADE')]
        #[Immutable]
        public null|SoldSwappedItem $targetSoldSwappedItem = null,
        #[ManyToOne]
        #[JoinColumn(onDelete: 'CASCADE')]
        #[Immutable]
        public null|Conversation $targetConversation = null,
        // Who caused the notification, when that is not derivable from the target
        // (a group time is edited by any of its members, not necessarily by who tracked it)
        #[ManyToOne]
        #[JoinColumn(onDelete: 'CASCADE')]
        #[Immutable]
        public null|Player $actorPlayer = null,
        #[ManyToOne]
        #[JoinColumn(onDelete: 'CASCADE')]
        #[Immutable]
        public null|PuzzlingTeam $targetPuzzlingTeam = null,
        #[ManyToOne]
        #[JoinColumn(onDelete: 'CASCADE')]
        #[Immutable]
        public null|GuestLinkRequest $targetGuestLinkRequest = null,
        // OfficialResultPublished: the round whose official results the player is in; TeammateLeft, SpotGiven, NamedAsTeammate: the round, if only one; reminders: the round
        #[ManyToOne]
        #[JoinColumn(onDelete: 'CASCADE')]
        #[Immutable]
        public null|CompetitionRound $targetCompetitionRound = null,
        // PartnerRequest: the "I'd like to puzzle with you" request on the player's listing
        #[ManyToOne]
        #[JoinColumn(onDelete: 'CASCADE')]
        #[Immutable]
        public null|PartnerRequest $targetPartnerRequest = null,
        // PartnerTeamedUp / PartnerGroupMember: the actor's partner finder listing (which event, where to look)
        #[ManyToOne]
        #[JoinColumn(onDelete: 'CASCADE')]
        #[Immutable]
        public null|PartnerListing $targetPartnerListing = null,
        // BorrowRequested / BorrowRequestAnswered / BorrowRequestExpired: the "ask to borrow" it is about
        #[ManyToOne]
        #[JoinColumn(onDelete: 'CASCADE')]
        #[Immutable]
        public null|BorrowRequest $targetBorrowRequest = null,
        // ListingRequested / ListingRequestAnswered / ListingRequestExpired / ListingRequestUnavailable: the "could I have
        // these?" request it is about (docs/features/marketplace/12-listing-requests.md)
        #[ManyToOne]
        #[JoinColumn(onDelete: 'CASCADE')]
        #[Immutable]
        public null|ListingRequest $targetListingRequest = null,
        // ImportRowsAdded: the "Add" of a spreadsheet import that is done (docs/features/data-import/adding.md)
        #[ManyToOne]
        #[JoinColumn(onDelete: 'CASCADE')]
        #[Immutable]
        public null|DataImportBatch $targetDataImportBatch = null,
        // ImportRowsTakenBack: the admin's Undo of what a spreadsheet import added
        #[ManyToOne]
        #[JoinColumn(onDelete: 'CASCADE')]
        #[Immutable]
        public null|DataImportUndo $targetDataImportUndo = null,
        // ParticipantLinkRequested / ParticipantLinkApproved / ParticipantLinkDeclined: the link request it is about
        // (docs/features/competitions-management/participant-linking.md §9.2)
        #[ManyToOne]
        #[JoinColumn(onDelete: 'CASCADE')]
        #[Immutable]
        public null|ParticipantLinkRequest $targetParticipantLinkRequest = null,
        // ParticipantListedYou: the participant the organiser linked the player to; TeammateLeft: who left the pair or team; SpotGiven, reminders, EventChanged: the reader's own; NamedAsTeammate: who named the player
        #[ManyToOne]
        #[JoinColumn(onDelete: 'CASCADE')]
        #[Immutable]
        public null|CompetitionParticipant $targetCompetitionParticipant = null,
        // EventCommunityPhotosAdded: the event players added Community photos to (docs/features/galleries.md §4.8) - no
        // actor: the organiser is never told who uploaded
        #[ManyToOne]
        #[JoinColumn(onDelete: 'CASCADE')]
        #[Immutable]
        public null|Competition $targetCompetition = null,
        // PuzzleQuestionAsked / PuzzleQuestionAnswered: the question; PuzzleAnswerHelpful: the answer
        // (docs/features/home-feed/phase-5-puzzle-qa.md "Notifications") - no actor, the text is built when it is read
        #[ManyToOne]
        #[JoinColumn(onDelete: 'CASCADE')]
        #[Immutable]
        public null|PuzzleQaEntry $targetPuzzleQaEntry = null,
        // HiddenResultNeedsAttention: the owner's hidden result whose release was refused (docs/features/hidden-results.md)
        // - gone with the row once it is fixed, shown or deleted
        #[ManyToOne]
        #[JoinColumn(onDelete: 'CASCADE')]
        #[Immutable]
        public null|HiddenResult $targetHiddenResult = null,
        // The suggested change of a box it is about (docs/features/multi-box/README.md "part 8")
        #[ManyToOne]
        #[JoinColumn(onDelete: 'CASCADE')]
        #[Immutable]
        public null|PuzzleBoxChangeRequest $targetBoxChangeRequest = null,
        // The answer to a "Same box" suggestion (docs/features/multi-box/README.md "What whoever suggested it hears")
        #[ManyToOne]
        #[JoinColumn(onDelete: 'CASCADE')]
        #[Immutable]
        public null|PuzzleBoxSuggestion $targetBoxSuggestion = null,
        // StopwatchStillRunning: the reader's own stopwatch (docs/features/stopwatch.md "Still running"). StopwatchTogether: the one
        // the reader is invited to, somebody else's
        #[ManyToOne]
        #[JoinColumn(onDelete: 'CASCADE')]
        #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
        public null|Stopwatch $targetStopwatch = null,
    ) {
        // The phone's push (docs/features/mobile-apps/push-notifications.md) - after the flush, asynchronously
        $this->recordThat(new NotificationCreated($this->id, $this->player->id, $this->type));
    }

    /**
     * Read by the player outside the bell - a result's thread came into view (docs/features/home-feed/phase-4-comments.md
     * "Unread mark"); a row read before keeps its first read time
     */
    public function readBy(DateTimeImmutable $now): void
    {
        $this->readAt ??= $now;
    }

    /**
     * "Back to 0:00" goes on with a new stopwatch: the invitation is to that one now. Nothing new happened, so no push and no change
     * of whether it was read
     */
    public function goesOnWith(Stopwatch $stopwatch): void
    {
        $this->targetStopwatch = $stopwatch;
    }

    /**
     * The same thing happened again (ResultReactions: one row per receiver and result, ever - docs/features/home-feed/
     * phase-3-reactions-share.md "Notifications"): the row moves to the top of the bell and is unread again, and it may
     * push again (NotificationCreated - the push has its own limits)
     */
    public function happenedAgain(DateTimeImmutable $now): void
    {
        $this->notifiedAt = $now;
        $this->readAt = null;
        $this->recordThat(new NotificationCreated($this->id, $this->player->id, $this->type));
    }
}
