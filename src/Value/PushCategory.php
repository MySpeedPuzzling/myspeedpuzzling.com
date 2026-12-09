<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

/**
 * What a push is about - one switch per category on the app's Push notifications page, one Android notification channel
 * each (docs/features/mobile-apps/push-notifications.md). The shells know the same names: a new case needs a channel in
 * the Android app (PushChannels.kt) - an unknown one falls back to the default channel.
 */
enum PushCategory: string
{
    case Messages = 'messages';
    case Marketplace = 'marketplace';
    case Together = 'together';
    case Events = 'events';
    case Catalogue = 'catalogue';
    // "A puzzler you follow added a time" - 99.7 % of all notifications, so off until the player turns it on
    case Followed = 'followed';
    // 👏 and ♡ on the player's results (docs/features/home-feed/phase-3-reactions-share.md) - listed only while
    // FEED_REACTIONS is visible
    case Reactions = 'reactions';
    // "Someone was faster than you" - off until the player turns it on (D-faster-push: never buzz a phone about being
    // slower by default; the bell row is on for everybody)
    case Faster = 'faster';

    public function enabledByDefault(): bool
    {
        return $this !== self::Followed && $this !== self::Faster;
    }

    /**
     * Shown on the Push notifications page only with the feature on for the viewer (ReactionsFeature) - a hidden
     * category keeps its stored value when the page is saved
     */
    public function isReactionsCategory(): bool
    {
        return $this === self::Reactions || $this === self::Faster;
    }

    /**
     * The app tab a tap opens the page in.
     */
    public function tab(): string
    {
        return match ($this) {
            self::Messages, self::Marketplace, self::Together, self::Followed => 'community',
            self::Events, self::Reactions, self::Faster => 'home',
            self::Catalogue => 'puzzles',
        };
    }

    /**
     * Exhaustive on purpose: a new notification type does not compile past phpstan until it is given a category.
     */
    public static function ofNotificationType(NotificationType $type): self
    {
        return match ($type) {
            NotificationType::NewConversationRequest => self::Messages,

            NotificationType::PuzzleLentToYou,
            NotificationType::PuzzleBorrowedFromYou,
            NotificationType::PuzzleReturnedToYou,
            NotificationType::PuzzleTakenBack,
            NotificationType::PuzzlePassedToYou,
            NotificationType::PuzzlePassedFromYou,
            NotificationType::YourPuzzleWasPassed,
            NotificationType::RateYourTransaction,
            NotificationType::BorrowRequested,
            NotificationType::BorrowRequestAnswered,
            NotificationType::BorrowRequestExpired,
            NotificationType::ListingRequested,
            NotificationType::ListingRequestAnswered,
            NotificationType::ListingRequestExpired,
            NotificationType::ListingRequestUnavailable => self::Marketplace,

            NotificationType::GroupSolvingTimeEdited,
            NotificationType::PuzzlingTeamRenamed,
            NotificationType::GuestLinkRequested,
            NotificationType::GuestLinkAccepted,
            NotificationType::PartnerRequest,
            NotificationType::PartnerTeamedUp,
            NotificationType::PartnerGroupMember,
            NotificationType::ImportResultsAddedWithYou => self::Together,

            NotificationType::OfficialResultPublished,
            NotificationType::EventResultClaimed,
            NotificationType::EventResultClaimRemoved,
            NotificationType::ImportRowsAdded,
            NotificationType::ImportRowsTakenBack,
            NotificationType::UnlistedPuzzlesFound,
            NotificationType::ParticipantLinkRequested,
            NotificationType::ParticipantLinkApproved,
            NotificationType::ParticipantLinkDeclined,
            NotificationType::ParticipantListedYou,
            // In-app only - PushComposer composes no push for it (docs/features/galleries.md §4.8)
            NotificationType::EventCommunityPhotosAdded => self::Events,

            NotificationType::PuzzleChangeRequestApproved,
            NotificationType::PuzzleChangeRequestRejected,
            NotificationType::PuzzleMergeRequestApproved,
            NotificationType::PuzzleMergeRequestRejected,
            NotificationType::ModeratorRoleGranted,
            NotificationType::ModeratorRoleRevoked,
            NotificationType::ModeratorInvitationReceived => self::Catalogue,

            NotificationType::SubscribedPlayerAddedTime => self::Followed,

            NotificationType::ResultReactions => self::Reactions,
            NotificationType::FasterThanYou => self::Faster,
        };
    }
}
