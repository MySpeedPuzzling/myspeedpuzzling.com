<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

/**
 * What a push is about - one switch per category on the app's Push notifications page, one Android notification channel
 * each (docs/features/mobile-apps/push-notifications.md). The shells know the same names: a new case needs a channel in
 * the Android app (PushNotifications.kt, pinned by AndroidPushChannelsTest) or one it borrows - androidChannel().
 */
enum PushCategory: string
{
    case Messages = 'messages';
    case Marketplace = 'marketplace';
    case Together = 'together';
    // Somebody saved a pair or team result with the player in it (docs/features/mobile-apps/push-notifications.md "A result added
    // with you"): its own switch, on by default - the followed puzzlers' times it came from are off
    case AddedWithYou = 'added_with_you';
    case Events = 'events';
    // A spot from the waitlist: its own switch, so that nobody misses it for having switched the other event news off
    // (docs/features/competitions-management/registration.md "A spot from the waitlist")
    case Waitlist = 'waitlist';
    // Reminders of the player's own round and event (docs/features/event-reminders.md); EventTomorrow also says that
    // something changed there (docs/features/event-changed.md)
    case RoundSoon = 'round_soon';
    case EventTomorrow = 'event_tomorrow';
    // The player's stopwatch passed twelve hours (docs/features/stopwatch.md "Still running")
    case StopwatchRunning = 'stopwatch_running';
    case Catalogue = 'catalogue';
    // "A puzzler you follow added a time" - 99.7 % of all notifications, so off until the player turns it on
    case Followed = 'followed';
    // An offer of a puzzle on the player's wishlist (docs/features/quiet-notices.md)
    case WishlistOffers = 'wishlist_offers';
    // "Your December is ready" (docs/features/quiet-notices.md)
    case MonthReady = 'month_ready';
    // "A year ago today you finished ..." (docs/features/quiet-notices.md)
    case YearAgo = 'year_ago';
    // 👏 on the player's results (docs/features/home-feed/phase-3-reactions-share.md) - listed only while applause is
    // shown to the player (not opted out)
    case Reactions = 'reactions';
    // "Someone was faster than you" - off until the player turns it on (D-faster-push: never buzz a phone about being
    // slower by default; the bell row is on for everybody)
    case Faster = 'faster';
    // Comments on the player's results and replies to their comments (docs/features/home-feed/phase-4-comments.md) -
    // listed only while comments are shown to the player (not opted out)
    case Comments = 'comments';
    // Puzzle questions routed to the player and answers to their own (docs/features/home-feed/phase-5-puzzle-qa.md) -
    // listed only while puzzle Q&A is visible (FEED_QA); on by default (asks are capped at 2 a week)
    case Questions = 'questions';

    public function enabledByDefault(): bool
    {
        return !in_array($this, [self::Followed, self::Faster, self::WishlistOffers, self::MonthReady, self::YearAgo], true);
    }

    /**
     * On for a player whose stored switches these are. "Puzzling together" said "results others add with you" before that had a
     * switch of its own: whoever switched it off has the new one off too, until they touch it
     *
     * @param array<mixed> $stored PushCategory value => on; one missing here was never touched
     */
    public function isOnIn(array $stored): bool
    {
        $own = $stored[$this->value] ?? null;

        if (is_bool($own)) {
            return $own;
        }

        if ($this === self::AddedWithYou && ($stored[self::Together->value] ?? null) === false) {
            return false;
        }

        return $this->enabledByDefault();
    }

    /**
     * Shown on the Push notifications page only while its feature is shown to the viewer - a hidden category keeps its
     * stored value when the page is saved: "reactions" while applause is shown (not opted out), "comments" while
     * comments are shown (docs/features/home-feed/phase-4-comments.md), "questions" while puzzle Q&A is visible
     */
    public function shownFor(bool $reactionsShown, bool $commentsShown, bool $puzzleQaVisible = false): bool
    {
        return match ($this) {
            self::Reactions => $reactionsShown,
            self::Comments => $commentsShown,
            self::Questions => $puzzleQaVisible,
            default => true,
        };
    }

    /**
     * The app tab a tap opens the page in.
     */
    public function tab(): string
    {
        return match ($this) {
            self::Messages, self::Marketplace, self::WishlistOffers, self::Together, self::AddedWithYou, self::Followed => 'community',
            self::Events, self::Waitlist, self::RoundSoon, self::EventTomorrow, self::StopwatchRunning, self::Reactions, self::Faster, self::Comments, self::Questions, self::MonthReady, self::YearAgo => 'home',
            self::Catalogue => 'puzzles',
        };
    }

    /**
     * The channel of the Android app it arrives in. A kind the apps in use have no channel for borrows a known one: an
     * unknown channel falls into the app's default, `messages` - loud, and silenced only together with chat.
     */
    public function androidChannel(): string
    {
        return match ($this) {
            self::Waitlist, self::RoundSoon, self::EventTomorrow, self::StopwatchRunning, self::MonthReady, self::YearAgo => self::Events->value,
            self::WishlistOffers => self::Marketplace->value,
            self::AddedWithYou => self::Together->value,
            default => $this->value,
        };
    }

    /**
     * How long it is worth delivering to a phone that was off or without a signal
     */
    public function maxAgeSeconds(): int
    {
        return match ($this) {
            // The round has started by then
            self::RoundSoon => 900,
            self::EventTomorrow => 6 * 3600,
            // ... and never later than ten in the evening by the reader's clock (DeliverPushHandler)
            self::WishlistOffers, self::MonthReady, self::YearAgo => 6 * 3600,
            default => 3600,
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
            NotificationType::ResultsSharedWithYou,
            NotificationType::GuestLinkRequested,
            NotificationType::GuestLinkAccepted,
            NotificationType::GuestClaimRequested,
            NotificationType::GuestClaimAccepted,
            NotificationType::PartnerRequest,
            NotificationType::PartnerTeamedUp,
            NotificationType::PartnerGroupMember,
            NotificationType::StopwatchTogether,
            NotificationType::ImportResultsAddedWithYou => self::Together,

            NotificationType::OfficialResultPublished,
            NotificationType::OnlineTimelapseReady,
            NotificationType::UnofficialResultAccepted,
            NotificationType::UnofficialResultRefused,
            NotificationType::EventResultClaimed,
            NotificationType::EventResultClaimRemoved,
            NotificationType::ImportRowsAdded,
            NotificationType::ImportRowsTakenBack,
            // Hidden results (docs/features/hidden-results.md): the player's own result is shown / needs a look - the same
            // home as "rows of your import were added"
            NotificationType::HiddenResultShown,
            NotificationType::HiddenResultNeedsAttention,
            NotificationType::UnlistedPuzzlesFound,
            NotificationType::ParticipantLinkRequested,
            NotificationType::ParticipantLinkApproved,
            NotificationType::ParticipantLinkDeclined,
            NotificationType::ParticipantListedYou,
            NotificationType::CompetitionJoinInvited,
            // In-app only - PushComposer composes no push for these (docs/features/galleries.md §4.8, venue-parts.md §7)
            NotificationType::AdvanceRecordingSent,
            NotificationType::AdvanceSolveAsked,
            NotificationType::TeammateLeft,
            NotificationType::NamedAsTeammate,
            NotificationType::WholeTeamCancelled,
            NotificationType::WholeTeamHandedOver,
            NotificationType::EventCommunityPhotosAdded => self::Events,

            NotificationType::SpotGiven => self::Waitlist,
            NotificationType::RoundStartsSoon => self::RoundSoon,
            NotificationType::EventTomorrow,
            NotificationType::EventChanged => self::EventTomorrow,
            NotificationType::StopwatchStillRunning => self::StopwatchRunning,
            NotificationType::WishlistOffers => self::WishlistOffers,
            NotificationType::MonthReady => self::MonthReady,
            NotificationType::YearAgo => self::YearAgo,

            NotificationType::PuzzleChangeRequestApproved,
            NotificationType::PuzzleChangeRequestPictureIsBox,
            NotificationType::PuzzleChangeRequestRejected,
            NotificationType::PuzzleChangeRequestAlreadyApplied,
            NotificationType::PuzzleMergeRequestApproved,
            NotificationType::PuzzleMergeRequestRejected,
            NotificationType::PuzzleBoxChangeApproved,
            NotificationType::PuzzleBoxChangeDeclined,
            NotificationType::PuzzleBoxSuggestionConfirmed,
            NotificationType::PuzzleBoxSuggestionSeparate,
            NotificationType::PuzzleBoxSuggestionSamePuzzle,
            // In-app only - PushComposer composes no push for these two
            NotificationType::PuzzleBoxChangeClosed,
            NotificationType::PuzzleBoxSuggestionClosed,
            NotificationType::ModeratorRoleGranted,
            NotificationType::ModeratorRoleRevoked,
            NotificationType::ModeratorInvitationReceived => self::Catalogue,

            NotificationType::TimeAddedWithYou => self::AddedWithYou,
            NotificationType::SubscribedPlayerAddedTime => self::Followed,

            NotificationType::ResultReactions => self::Reactions,
            NotificationType::FasterThanYou => self::Faster,

            NotificationType::ResultComments,
            NotificationType::ResultCommentReplies => self::Comments,

            NotificationType::PuzzleQuestionAsked,
            NotificationType::PuzzleQuestionAnswered,
            // In-app only - PushComposer composes no push for it
            NotificationType::PuzzleAnswerHelpful => self::Questions,
        };
    }
}
