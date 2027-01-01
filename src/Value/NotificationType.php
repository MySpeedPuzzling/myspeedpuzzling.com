<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

enum NotificationType: string
{
    case SubscribedPlayerAddedTime = 'SubscribedPlayerAddedTime';

    // The same time for everybody else in the pair/team, following or not: news about them, nothing else says it was added
    // (docs/features/notifications.md "Two lists"). Until 2026-12-28 they got SubscribedPlayerAddedTime
    case TimeAddedWithYou = 'TimeAddedWithYou';

    // A pair/team time the player is part of was edited by another group member
    case GroupSolvingTimeEdited = 'GroupSolvingTimeEdited';

    // Lending notifications
    case PuzzleLentToYou = 'PuzzleLentToYou';
    case PuzzleBorrowedFromYou = 'PuzzleBorrowedFromYou';
    case PuzzleReturnedToYou = 'PuzzleReturnedToYou';
    case PuzzleTakenBack = 'PuzzleTakenBack';
    case PuzzlePassedToYou = 'PuzzlePassedToYou';
    case PuzzlePassedFromYou = 'PuzzlePassedFromYou';
    case YourPuzzleWasPassed = 'YourPuzzleWasPassed';

    // Puzzle report notifications
    case PuzzleChangeRequestApproved = 'PuzzleChangeRequestApproved';
    // Approved, and the proposed picture became the box picture, not the main one (docs/features/puzzle-pictures.md)
    case PuzzleChangeRequestPictureIsBox = 'PuzzleChangeRequestPictureIsBox';
    case PuzzleChangeRequestRejected = 'PuzzleChangeRequestRejected';
    // The puzzle has everything it proposed already - another suggestion, an edit or a merge (OutdatedPuzzleRequests);
    // in-app only, nobody judged it
    case PuzzleChangeRequestAlreadyApplied = 'PuzzleChangeRequestAlreadyApplied';
    case PuzzleMergeRequestApproved = 'PuzzleMergeRequestApproved';
    case PuzzleMergeRequestRejected = 'PuzzleMergeRequestRejected';
    // A suggested change of a box (docs/features/multi-box/README.md "part 8")
    case PuzzleBoxChangeApproved = 'PuzzleBoxChangeApproved';
    case PuzzleBoxChangeDeclined = 'PuzzleBoxChangeDeclined';
    // The box has all of it already, or was undone - in-app only, nobody judged it
    case PuzzleBoxChangeClosed = 'PuzzleBoxChangeClosed';
    // "Same box" (docs/features/multi-box/README.md "What whoever suggested it hears"), target = the card
    case PuzzleBoxSuggestionConfirmed = 'PuzzleBoxSuggestionConfirmed';
    case PuzzleBoxSuggestionSeparate = 'PuzzleBoxSuggestionSeparate';
    case PuzzleBoxSuggestionSamePuzzle = 'PuzzleBoxSuggestionSamePuzzle';
    // Fewer than two puzzles left on the card - in-app only, nobody judged it
    case PuzzleBoxSuggestionClosed = 'PuzzleBoxSuggestionClosed';

    // Transaction rating notifications
    case RateYourTransaction = 'RateYourTransaction';

    // Conversation notifications
    case NewConversationRequest = 'NewConversationRequest';

    // Community moderator role (no target entity - the notification is the whole message)
    case ModeratorRoleGranted = 'ModeratorRoleGranted';
    case ModeratorRoleRevoked = 'ModeratorRoleRevoked';
    // An admin invited the player - the notification leads to the moderator guide, where they accept or decline
    case ModeratorInvitationReceived = 'ModeratorInvitationReceived';

    // A pair/team the player belongs to was named or renamed by another member
    case PuzzlingTeamRenamed = 'PuzzlingTeamRenamed';
    // Another player put the player on many of their results at once - one per pair/team, whatever the number of results
    // (docs/features/my-data.md "Many at once: who solved them")
    case ResultsSharedWithYou = 'ResultsSharedWithYou';

    // "This guest of mine is you" - asked, and agreed to (GuestLinkRequest)
    case GuestLinkRequested = 'GuestLinkRequested';
    case GuestLinkAccepted = 'GuestLinkAccepted';
    // "That guest was me" - the player asks the member who saved the results, and the member agreed
    // (docs/features/pairs-and-teams/guest-claims.md)
    case GuestClaimRequested = 'GuestClaimRequested';
    case GuestClaimAccepted = 'GuestClaimAccepted';

    // A round's official results were published for the first time and the player has a finished result in it
    case OfficialResultPublished = 'OfficialResultPublished';

    // "Your time-lapse is ready" (docs/features/online-competitions/venue.md §5): the player's time-lapse video of an
    // online round was made; target = the round (the newest video of the player's in it)
    case OnlineTimelapseReady = 'OnlineTimelapseReady';

    // A host answered the unofficial result the player sent from an online venue (docs/features/online-competitions/
    // venue-parts.md §5 "Steps of the absent one"); target = the round
    case UnofficialResultAccepted = 'UnofficialResultAccepted';
    case UnofficialResultRefused = 'UnofficialResultRefused';

    // Somebody sent a solve of a round recorded in advance (docs/features/online-competitions/venue-parts.md §7): to each
    // organiser of the event, one while unread per round, in-app only (no push), naming nobody - no actor. Target = the round
    case AdvanceRecordingSent = 'AdvanceRecordingSent';

    // Somebody asked at a round's private address to solve it in advance (same place, the same rules): a host answers
    case AdvanceSolveAsked = 'AdvanceSolveAsked';

    // "I'd like to puzzle with you" on the player's partner finder listing (PartnerRequest), actor = the sender
    case PartnerRequest = 'PartnerRequest';

    // The actor closed their listing as found and named the player as who they teamed up with - so the player can close
    // theirs too (the player had an open listing at the event); target = the actor's listing
    case PartnerTeamedUp = 'PartnerTeamedUp';

    // The actor named the player as a member of their group in their partner finder listing; target = that listing
    case PartnerGroupMember = 'PartnerGroupMember';

    // "Could I borrow these?" (docs/features/wishlist-availability.md): asked of the player (actor = who asks), answered
    // for the player (actor = the owner), or the player's request ran out unanswered (actor = the owner); target = the request
    case BorrowRequested = 'BorrowRequested';
    case BorrowRequestAnswered = 'BorrowRequestAnswered';
    case BorrowRequestExpired = 'BorrowRequestExpired';

    // "Could I have these?" (docs/features/marketplace/12-listing-requests.md): asked of the seller (actor = the buyer),
    // answered for the buyer (actor = the seller), the buyer's waiting listings ran out unanswered, or listings the buyer
    // asked for were sold to somebody else or left the list (actor = the seller); target = the request
    case ListingRequested = 'ListingRequested';
    case ListingRequestAnswered = 'ListingRequestAnswered';
    case ListingRequestExpired = 'ListingRequestExpired';
    case ListingRequestUnavailable = 'ListingRequestUnavailable';

    // An imported event result (docs/features/event-results-import/README.md "Claiming a spot"): the actor claimed a spot
    // of a result the player has claimed too; the actor's claim of the player's spot was taken back by another claimer, the
    // organizer's team or an admin (actor = who, never shown). Target = the result
    case EventResultClaimed = 'EventResultClaimed';
    case EventResultClaimRemoved = 'EventResultClaimRemoved';

    // An "Add" of the player's spreadsheet import is done (docs/features/data-import/adding.md "Telling the player"):
    // one per batch, never per row. Target = the batch (its counts and its import)
    case ImportRowsAdded = 'ImportRowsAdded';

    // An admin took back what an import of the player had added (the emergency Undo): told once, with the reason.
    // Target = the Undo (its counts, its reason and its import)
    case ImportRowsTakenBack = 'ImportRowsTakenBack';

    // Somebody's spreadsheet import put results on the player's profile - the player is a registered partner on
    // them (docs/features/data-import/people.md "What the partner is told"): ONE per importing player and day
    // whatever the number of results and of "Add"s, no e-mail. Target = the first batch of the day, actor = the
    // importer; the count is the day's (`data_import_daily_count.notification_id`)
    case ImportResultsAddedWithYou = 'ImportResultsAddedWithYou';

    // The daily look found catalogue puzzles for some of the player's unlisted puzzles
    // (docs/features/data-import/unlisted-puzzles.md "When the catalogue grows"): one per run whatever their number,
    // no target - the player confirms each on their own Unlisted puzzles page
    case UnlistedPuzzlesFound = 'UnlistedPuzzlesFound';

    // Participant linking (docs/features/competitions-management/participant-linking.md §9.2), in-app only. Requested: to
    // each organiser of the event (the COMPETITION_EDIT team, admins excluded) - one while unread per event. Approved /
    // Declined: to the claimant (a superseded request reads as Declined, R10 - no reason, no who). Target = the request
    case ParticipantLinkRequested = 'ParticipantLinkRequested';
    case ParticipantLinkApproved = 'ParticipantLinkApproved';
    case ParticipantLinkDeclined = 'ParticipantLinkDeclined';

    // The organiser's sheet or import linked the player to a participant of a publicly visible event (D8) - with "Not me"
    // (§6.6). Target = the participant
    case ParticipantListedYou = 'ParticipantListedYou';

    // Somebody who joined an online round through the event's join link picked the reader as their partner
    // (docs/features/online-competitions/join-link.md D5) - a request the reader accepts or declines. Actor = the joiner,
    // target = the member's participant row (the invite is found by it and the reader)
    case CompetitionJoinInvited = 'CompetitionJoinInvited';

    // Somebody gave their place in the reader's pair or team back (docs/features/competitions-management/registration.md
    // "Somebody leaves a pair or team"). Target = the leaver's participant, and the round when it is a single one; actor =
    // the leaver's player, if they have an account - never named across a block, either way. In-app only (no push)
    case TeammateLeft = 'TeammateLeft';

    // The organiser gave the reader a spot from the waitlist (docs/features/competitions-management/registration.md "A spot
    // from the waitlist"), beside the e-mail. Target = their participant, and the round when it is a single one; no actor
    case SpotGiven = 'SpotGiven';

    // Somebody with a place at an event named the reader as their teammate in its own questions (registration.md "Named as a teammate").
    // Target = their participant, and the round when it is a single one; actor = their player. Gone from the list across a block,
    // either way. In-app only (no push), one per event and asker ever
    case NamedAsTeammate = 'NamedAsTeammate';

    // Whoever registered the reader's whole pair or team cancelled it, or left it to the reader (registration.md "One person
    // registers the whole pair or team"). Target = that person's participant and the round; actor = their player, if they have
    // an account - never named across a block, either way. In-app only (no push)
    case WholeTeamCancelled = 'WholeTeamCancelled';
    case WholeTeamHandedOver = 'WholeTeamHandedOver';

    // Reminders of the reader's own round and event (docs/features/event-reminders.md), written by a job every five
    // minutes. Target = their participant, and the round (of EventTomorrow their first one, if any); no actor
    case RoundStartsSoon = 'RoundStartsSoon';
    case EventTomorrow = 'EventTomorrow';

    // The time, the place or their table changed at an event the reader is going to (docs/features/event-changed.md): one row
    // per person and event, reopened by the next change (Notification::happenedAgain()). Target = their participant; what
    // changed stands on EventAsTold, what it is now is read when the line is shown; no actor
    case EventChanged = 'EventChanged';

    // Offers of puzzles on the reader's wishlist (docs/features/quiet-notices.md): one line a day at most, about the
    // ToldWishlistOffer rows pointing at it, as they are now - without a word once none of them is there. No actor
    case WishlistOffers = 'WishlistOffers';

    // "Your December is ready" (docs/features/quiet-notices.md): which month says when it was told (MonthRecapCalendar::monthToldAt()).
    // No target and no actor. Gone with the card, once the month was hidden or shared
    case MonthReady = 'MonthReady';

    // "A year ago today you finished ..." (docs/features/quiet-notices.md). Target = the reader's own result, shown while it is still a
    // nice memory of theirs (YearAgoRules); no actor
    case YearAgo = 'YearAgo';

    // The reader's stopwatch has been running for twelve hours (docs/features/stopwatch.md "Still running"), once per
    // stopwatch. Target = the stopwatch; no actor
    case StopwatchStillRunning = 'StopwatchStillRunning';

    // "Eva wants to puzzle with you" (docs/features/stopwatch.md "The invitation"), once per person and stopwatch. Target = the
    // stopwatch, actor = its owner. There for as long as the page it opens
    case StopwatchTogether = 'StopwatchTogether';

    // Players added photos to the Community tab of an event the reader organises (docs/features/galleries.md §4.8, Q 9):
    // one while unread per organiser and event, in-app only (no push), naming no uploader - no actor. Target = the event
    case EventCommunityPhotosAdded = 'EventCommunityPhotosAdded';

    // 👏 and ♡ on the reader's result (docs/features/home-feed/phase-3-reactions-share.md "ResultReactions"): ONE row per
    // reader and result ever, reopened by a new reaction (Notification::happenedAgain()); no actor - the text is built
    // from the counts when it is read. Target = the result
    case ResultReactions = 'ResultReactions';

    // A public player finished a puzzle faster than the reader's best on it (phase 2's overtake rule, sent an hour after
    // the finish and checked again then - "FasterThanYou"). Actor = the finisher, target = the finisher's result
    case FasterThanYou = 'FasterThanYou';

    // Other players' comments on the reader's result (docs/features/home-feed/phase-4-comments.md "ResultComments"): ONE
    // row per reader and result ever, reopened by every new comment (no damper - each is new content); no actor - the
    // text is built when it is read (who the reader may name, the newest comment). Target = the result
    case ResultComments = 'ResultComments';

    // Replies in a sub-thread the reader is part of - their comment, or a reply under the same comment ("ResultCommentReplies").
    // One row per reader and result, reopened per reply, no actor. Target = the result
    case ResultCommentReplies = 'ResultCommentReplies';

    // Puzzle Q&A (docs/features/home-feed/phase-5-puzzle-qa.md "Notifications"), no actor - the text is built when read.
    // Asked: the reader solved the puzzle and was routed the question ("You solved X. Can you help Kate?"), one per
    // reader and question, never reopened. Target = the question
    case PuzzleQuestionAsked = 'PuzzleQuestionAsked';

    // Answers to the reader's question: one row per question, reopened by every answer. Target = the question
    case PuzzleQuestionAnswered = 'PuzzleQuestionAnswered';

    // The asker marked the reader's answer "This helped": one per answer, never reopened, in-app only. Target = the answer
    case PuzzleAnswerHelpful = 'PuzzleAnswerHelpful';

    // Hidden results (docs/features/hidden-results.md), no actor. Shown: the owner's hidden result is shown now (D5) -
    // target = the released result. NeedsAttention: its release was refused (a first try taken meanwhile, a link or
    // co-puzzler no longer possible) - target = the waiting row, so the row goes once it is fixed, shown or deleted
    case HiddenResultShown = 'HiddenResultShown';
    case HiddenResultNeedsAttention = 'HiddenResultNeedsAttention';

    /**
     * A moderator decided something the player suggested. Many are often decided in a row, so their pushes come together
     * (PushCatalogueDecisions).
     */
    public function isCatalogueDecision(): bool
    {
        return $this->isCatalogueApproval() || in_array($this, [
            self::PuzzleChangeRequestRejected,
            self::PuzzleMergeRequestRejected,
            self::PuzzleBoxChangeDeclined,
            self::PuzzleBoxSuggestionSeparate,
            self::PuzzleBoxSuggestionSamePuzzle,
        ], true);
    }

    public function isCatalogueApproval(): bool
    {
        return in_array($this, [
            self::PuzzleChangeRequestApproved,
            self::PuzzleChangeRequestPictureIsBox,
            self::PuzzleMergeRequestApproved,
            self::PuzzleBoxChangeApproved,
            self::PuzzleBoxSuggestionConfirmed,
        ], true);
    }
}
