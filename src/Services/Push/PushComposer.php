<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\Push;

use SpeedPuzzling\Web\Results\BoxSuggestionNews;
use SpeedPuzzling\Web\Results\NotificationFoldPeople;
use SpeedPuzzling\Web\Results\PlayerNotification;
use SpeedPuzzling\Web\Services\PartnerFinder\PartnerFinderUrls;
use SpeedPuzzling\Web\Services\PuzzlingTimeFormatter;
use SpeedPuzzling\Web\Services\EventChangeWords;
use SpeedPuzzling\Web\Services\EventReminderWords;
use SpeedPuzzling\Web\Services\RoundNames;
use SpeedPuzzling\Web\Services\MonthRecap\MonthRecapFacts;
use SpeedPuzzling\Web\Value\MonthRecapCalendar;
use SpeedPuzzling\Web\Value\NotificationType;
use SpeedPuzzling\Web\Value\PlayerDisplayName;
use SpeedPuzzling\Web\Value\PushCategory;
use SpeedPuzzling\Web\Value\PushMessage;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Translation\LocaleSwitcher;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * The text and tap target of a push - what the notification's bell row says (templates/notifications/_event.html.twig:
 * the same translation keys, plain names instead of links) and the page its row links to, in the reader's language
 * (docs/features/mobile-apps/push-notifications.md).
 *
 * Runs in the async worker, without a viewer: a private player comes back from the read model without a name and is
 * called "a puzzler" here, whoever reads it. A chat message's sender is named like the conversation page names them
 * (the chat never masks a private player): their name, else their code "#LXTXPK" - the site's display of a player
 * without a name.
 */
final readonly class PushComposer
{
    private const string APPLAUSE_SLOT = 'reactions';

    public const array LOCALES = ['en', 'cs', 'de', 'es', 'fr', 'ja'];

    // What fits a lock screen; the page has the rest
    private const int BODY_MAX_LENGTH = 180;

    public function __construct(
        private TranslatorInterface $translator,
        private UrlGeneratorInterface $urlGenerator,
        private LocaleSwitcher $localeSwitcher,
        private PartnerFinderUrls $partnerFinderUrls,
        private PuzzlingTimeFormatter $puzzlingTimeFormatter,
        private RoundNames $roundNames,
        private EventReminderWords $eventReminderWords,
        private EventChangeWords $eventChangeWords,
    ) {
    }

    public function forNotification(PlayerNotification $notification, string $notificationId, null|string $locale): null|PushMessage
    {
        $type = $notification->notificationType;

        // "New community photos at …" stays in the app's list: no push in v1 (docs/features/galleries.md §4.8, Q 9) -
        // every Notification records NotificationCreated, and no composition is how a type says "no push"
        // "<Kate> found your answer helpful" too - a thank-you is no reason to buzz a phone (phase-5-puzzle-qa.md)
        // A suggestion closed because the puzzle has it already too - nobody judged it (puzzle-approvals.md "Outdated requests")
        // ... and one about a box that has it, or that is gone (multi-box/README.md "part 8")
        // Somebody who left the reader's pair or team, or named them as a teammate: a line in the bell is enough (registration.md)
        // A recording to check too: a secret of the hosts stays off a lock screen (venue-parts.md §7)
        if ($type === null || $type === NotificationType::EventCommunityPhotosAdded || $type === NotificationType::AdvanceRecordingSent || $type === NotificationType::AdvanceSolveAsked || $type === NotificationType::PuzzleAnswerHelpful || $type === NotificationType::PuzzleChangeRequestAlreadyApplied || $type === NotificationType::PuzzleBoxChangeClosed || $type === NotificationType::PuzzleBoxSuggestionClosed || $type === NotificationType::TeammateLeft || $type === NotificationType::NamedAsTeammate || $type === NotificationType::WholeTeamCancelled || $type === NotificationType::WholeTeamHandedOver) {
            return null;
        }

        return $this->localeSwitcher->runWithLocale(
            self::locale($locale),
            fn (): PushMessage => $this->compose($type, $notification, $notificationId),
        );
    }

    public function forChatMessage(string $conversationId, null|string $senderName, null|string $senderCode, string $content, null|string $locale): PushMessage
    {
        return $this->localeSwitcher->runWithLocale(self::locale($locale), fn (): PushMessage => new PushMessage(
            category: PushCategory::Messages,
            title: $this->nameOrCode($senderName, $senderCode),
            body: self::shorten($content),
            path: $this->path('conversation_detail', ['conversationId' => $conversationId]),
            threadId: 'conversation-' . $conversationId,
        ));
    }

    /**
     * $playerName and $playerCode are both null for a private player - "a puzzler"
     */
    public function forFollowedTime(null|string $playerName, null|string $playerCode, string $puzzleName, null|string $locale): PushMessage
    {
        return $this->localeSwitcher->runWithLocale(self::locale($locale), fn (): PushMessage => new PushMessage(
            category: PushCategory::Followed,
            title: $this->trans('native_app.push.title.followed'),
            body: self::shorten($this->trans('native_app.push.followed_time', ['%player%' => $this->nameOrCode($playerName, $playerCode), '%puzzle%' => $puzzleName])),
            path: $this->path('notifications_followed_times'),
            // One slot on the lock screen for all of them - a busy evening of followed players is one push, replaced
            threadId: 'followed-times',
        ));
    }

    /**
     * Several suggestions of the player decided one after another
     */
    public function forCatalogueDecisions(int $count, bool $allApproved, null|string $locale): PushMessage
    {
        return $this->localeSwitcher->runWithLocale(self::locale($locale), fn (): PushMessage => new PushMessage(
            category: PushCategory::Catalogue,
            title: $this->trans('native_app.push.title.catalogue'),
            body: $this->trans($allApproved ? 'native_app.push.suggestions_approved' : 'native_app.push.suggestions_decided', ['%count%' => $count]),
            path: $this->path('notifications'),
            threadId: 'catalogue-decisions',
        ));
    }

    /**
     * Several finishes applauded: the words of the bell's one row (notifications/_fold_about.html.twig), plain
     */
    public function forApplause(NotificationFoldPeople $people, int $finishes, null|string $locale): PushMessage
    {
        return $this->localeSwitcher->runWithLocale(self::locale($locale), function () use ($people, $finishes): PushMessage {
            $names = array_column($people->named, 'name');
            $words = match (count($names)) {
                0 => 'anonymous',
                1 => 'one',
                default => 'two',
            };
            $others = $people->others();

            return new PushMessage(
                category: PushCategory::Reactions,
                title: $this->trans('native_app.push.title.reactions'),
                body: self::shorten($this->trans('notifications.fold.applause.' . $words . ($names !== [] && $others > 0 ? '_and_others' : ''), [
                    '%count%' => $names === [] ? $people->count : $others,
                    '%name%' => $names[0] ?? '',
                    '%other%' => $names[1] ?? '',
                    '%finishes%' => $this->trans('notifications.fold.applause.finishes', ['%count%' => $finishes]),
                ])),
                path: $this->path('notifications'),
                threadId: self::APPLAUSE_SLOT,
            );
        });
    }

    private function compose(NotificationType $type, PlayerNotification $n, string $notificationId): PushMessage
    {
        $actor = $n->targetPlayerIsPrivate ? $this->someone() : ($n->targetPlayerName ?? $this->someone());
        $notifications = $this->path('notifications');

        [$body, $path] = match ($type) {
            NotificationType::SubscribedPlayerAddedTime => [
                $this->trans('native_app.push.followed_time', ['%player%' => $actor, '%puzzle%' => $n->puzzleName ?? '']),
                $this->path('notifications_followed_times'),
            ],
            // The bell row's words; a puzzle still secret has no name there and no link
            NotificationType::TimeAddedWithYou => [
                $n->puzzleIsSecret
                    ? $this->trans('notifications.time_added_with_you_secret', ['%name%' => $actor])
                    : $this->trans('notifications.time_added_with_you', ['%name%' => $actor, '%puzzle%' => $n->puzzleName ?? '']),
                $n->resultTimeId !== null && $n->puzzleIsSecret === false ? $this->path('puzzle_result_detail', ['timeId' => $n->resultTimeId]) : $notifications,
            ],
            NotificationType::GroupSolvingTimeEdited => [
                $actor . ' ' . $this->trans('notifications.group_time_edited') . ' ' . ($n->puzzleName ?? ''),
                $n->puzzleId !== null ? $this->path('puzzle_detail', ['puzzleId' => $n->puzzleId]) : $notifications,
            ],
            NotificationType::PuzzleLentToYou,
            NotificationType::PuzzleBorrowedFromYou,
            NotificationType::PuzzleReturnedToYou,
            NotificationType::PuzzleTakenBack,
            NotificationType::PuzzlePassedToYou,
            NotificationType::PuzzlePassedFromYou,
            NotificationType::YourPuzzleWasPassed => [
                $this->lendingText($type, $n) . ' - ' . trim(($n->lendingManufacturerName ?? '') . ' ' . ($n->lendingPuzzleName ?? '')),
                $n->lendingPuzzleId !== null ? $this->path('puzzle_detail', ['puzzleId' => $n->lendingPuzzleId]) : $notifications,
            ],
            NotificationType::PuzzleChangeRequestApproved,
            NotificationType::PuzzleChangeRequestPictureIsBox,
            NotificationType::PuzzleChangeRequestRejected => [
                $this->trans(match (true) {
                    $type === NotificationType::PuzzleChangeRequestApproved => 'notifications.puzzle_report.change_approved',
                    $type === NotificationType::PuzzleChangeRequestPictureIsBox => 'notifications.puzzle_report.change_picture_is_box',
                    $n->lostToAnotherSuggestion() => 'notifications.puzzle_report.change_lost_to_another',
                    default => 'notifications.puzzle_report.change_rejected',
                })
                    . ' - ' . ($n->changeRequestPuzzleName ?? ''),
                $n->changeRequestPuzzleId !== null ? $this->path('puzzle_detail', ['puzzleId' => $n->changeRequestPuzzleId]) : $notifications,
            ],
            // Never pushed (forNotification() answers null first) - the text the list shows, should that ever change
            NotificationType::PuzzleChangeRequestAlreadyApplied => [
                $this->trans('notifications.puzzle_report.change_already_applied') . ' - ' . ($n->changeRequestPuzzleName ?? ''),
                $n->changeRequestPuzzleId !== null ? $this->path('puzzle_detail', ['puzzleId' => $n->changeRequestPuzzleId]) : $notifications,
            ],
            NotificationType::PuzzleMergeRequestApproved,
            NotificationType::PuzzleMergeRequestRejected => [
                $this->trans($type === NotificationType::PuzzleMergeRequestApproved ? 'notifications.puzzle_report.merge_approved' : 'notifications.puzzle_report.merge_rejected')
                    . ' - ' . ($n->mergeRequestPuzzleName ?? ''),
                $n->mergeRequestPuzzleId !== null ? $this->path('puzzle_detail', ['puzzleId' => $n->mergeRequestPuzzleId]) : $notifications,
            ],
            NotificationType::PuzzleBoxChangeApproved,
            NotificationType::PuzzleBoxChangeDeclined,
            NotificationType::PuzzleBoxChangeClosed => [
                $this->trans('notifications.puzzle_box_change.' . ($n->boxChange?->outcome($type) ?? 'approved')) . ' - ' . ($n->boxChange->name ?? ''),
                $n->boxChange?->boxId !== null ? $this->path('puzzle_box', ['boxId' => $n->boxChange->boxId]) : $notifications,
            ],
            NotificationType::PuzzleBoxSuggestionConfirmed,
            NotificationType::PuzzleBoxSuggestionSeparate,
            NotificationType::PuzzleBoxSuggestionSamePuzzle,
            NotificationType::PuzzleBoxSuggestionClosed => [
                $this->boxSuggestionText($n->boxSuggestion, $type),
                match (true) {
                    $n->boxSuggestion?->boxId !== null => $this->path('puzzle_box', ['boxId' => $n->boxSuggestion->boxId]),
                    $n->boxSuggestion?->puzzleId !== null => $this->path('puzzle_detail', ['puzzleId' => $n->boxSuggestion->puzzleId]),
                    default => $notifications,
                },
            ],
            NotificationType::RateYourTransaction => [
                $this->trans('native_app.push.rate_transaction', [
                    '%player%' => $n->ratingOtherPlayerName ?? $this->someone(),
                    '%puzzle%' => $n->ratingPuzzleName ?? '',
                ]),
                $n->soldSwappedItemId !== null ? $this->path('rate_transaction', ['soldSwappedItemId' => $n->soldSwappedItemId]) : $notifications,
            ],
            NotificationType::NewConversationRequest => [
                $n->conversationIsMarketplace === true && $n->conversationPuzzleName !== null
                    ? $this->trans('notifications.conversation_request.marketplace', ['%player%' => $n->conversationInitiatorName ?? $this->someone(), '%puzzle%' => $n->conversationPuzzleName])
                    : $this->trans('notifications.conversation_request.general', ['%player%' => $n->conversationInitiatorName ?? $this->someone()]),
                $n->conversationId !== null ? $this->path('conversation_detail', ['conversationId' => $n->conversationId]) : $notifications,
            ],
            NotificationType::ModeratorRoleGranted => [$this->trans('notifications.moderator_role.granted'), $notifications],
            NotificationType::ModeratorRoleRevoked => [$this->trans('notifications.moderator_role.revoked'), $notifications],
            NotificationType::ModeratorInvitationReceived => [$this->trans('notifications.moderator_role.invited'), $this->path('moderator_guide')],
            NotificationType::PuzzlingTeamRenamed => [
                $n->teamName !== null
                    ? $this->trans('notifications.puzzling_team.renamed', ['%player%' => $actor, '%name%' => $n->teamName])
                    : $this->trans('notifications.puzzling_team.name_removed', ['%player%' => $actor]),
                $n->teamId !== null ? $this->path('puzzling_team_detail', ['teamId' => $n->teamId]) : $notifications,
            ],
            NotificationType::ResultsSharedWithYou => [
                $this->trans('notifications.puzzling_team.results_shared', ['%player%' => $actor]),
                $n->teamId !== null ? $this->path('puzzling_team_detail', ['teamId' => $n->teamId]) : $notifications,
            ],
            NotificationType::GuestLinkRequested => [
                $this->trans('notifications.guest_link.requested', ['%player%' => $actor, '%guest%' => $n->guestLinkGuestName ?? '']),
                $n->guestLinkRequestId !== null ? $this->path('pairs_and_teams_guest_link', ['requestId' => $n->guestLinkRequestId]) : $notifications,
            ],
            NotificationType::GuestLinkAccepted => [
                $this->trans('notifications.guest_link.accepted', ['%player%' => $actor, '%guest%' => $n->guestLinkGuestName ?? '']),
                $this->path('pairs_and_teams'),
            ],
            NotificationType::GuestClaimRequested => [
                $this->trans('notifications.guest_claim.requested', ['%player%' => $actor, '%guest%' => $n->guestLinkGuestName ?? '']),
                $n->guestLinkRequestId !== null ? $this->path('pairs_and_teams_guest_link', ['requestId' => $n->guestLinkRequestId]) : $notifications,
            ],
            NotificationType::GuestClaimAccepted => [
                $this->trans('notifications.guest_claim.accepted', ['%player%' => $actor, '%guest%' => $n->guestLinkGuestName ?? '']),
                $this->path('pairs_and_teams'),
            ],
            NotificationType::OfficialResultPublished => [
                $this->trans('official_results.notification.published', ['%round%' => $this->roundNames->shown($n->roundName ?? '', $n->roundGeneratedName), '%competition%' => $n->roundCompetitionName ?? '']),
                $this->officialResultsPath($n) ?? $notifications,
            ],
            NotificationType::OnlineTimelapseReady => [
                $this->trans('online_timelapse.notification.ready', ['%round%' => $this->roundNames->shown($n->roundName ?? '', $n->roundGeneratedName), '%competition%' => $n->roundCompetitionName ?? '']),
                $n->roundId !== null ? $this->path('online_timelapse_of_round', ['roundId' => $n->roundId]) : $notifications,
            ],
            NotificationType::UnofficialResultAccepted,
            NotificationType::UnofficialResultRefused => [
                $this->trans('unofficial_results.notification.' . ($type === NotificationType::UnofficialResultAccepted ? 'accepted' : 'refused'), ['%round%' => $this->roundNames->shown($n->roundName ?? '', $n->roundGeneratedName), '%competition%' => $n->roundCompetitionName ?? '']),
                $n->roundId !== null ? $this->path('unofficial_result_of_round', ['roundId' => $n->roundId]) : $notifications,
            ],
            NotificationType::PartnerRequest => [
                $this->trans('partner_finder.notification.text_' . ($n->partnerRequestKind->value ?? 'pair'), ['%player%' => $actor, '%event%' => $n->partnerCompetitionName ?? '']),
                $this->partnerFinderUrls->forSlugs($n->partnerCompetitionSlug, $n->partnerSeriesSlug) ?? $notifications,
            ],
            NotificationType::PartnerTeamedUp,
            NotificationType::PartnerGroupMember => [
                $this->trans('partner_finder.notification.text_' . ($type === NotificationType::PartnerTeamedUp ? 'teamed_up' : 'group_member'), ['%player%' => $actor, '%event%' => $n->partnerCompetitionName ?? '']),
                $this->partnerFinderUrls->forSlugs($n->partnerCompetitionSlug, $n->partnerSeriesSlug) ?? $notifications,
            ],
            NotificationType::BorrowRequested,
            NotificationType::BorrowRequestAnswered,
            NotificationType::BorrowRequestExpired => [
                match ($type) {
                    // An organization's ask (organization-collections.md O13): its team reads which organization was asked
                    NotificationType::BorrowRequested => $n->borrowOrganizationName !== null
                        ? $this->trans('borrow_request.notification.requested_club', ['%player%' => $actor, '%count%' => $n->borrowItemsTotal, '%organization%' => $n->borrowOrganizationName])
                        : $this->trans('borrow_request.notification.requested', ['%player%' => $actor, '%count%' => $n->borrowItemsTotal]),
                    NotificationType::BorrowRequestAnswered => $this->trans('borrow_request.notification.answered', ['%player%' => $actor, '%count%' => $n->borrowItemsYes, '%total%' => $n->borrowItemsTotal]),
                    default => $this->trans('borrow_request.notification.expired', ['%player%' => $actor, '%count%' => $n->borrowItemsTotal]),
                },
                $n->borrowRequestId !== null ? $this->path('borrow_request_detail', ['requestId' => $n->borrowRequestId]) : $notifications,
            ],
            NotificationType::ListingRequested,
            NotificationType::ListingRequestAnswered,
            NotificationType::ListingRequestExpired,
            NotificationType::ListingRequestUnavailable => [
                match ($type) {
                    NotificationType::ListingRequested => $this->trans('listing_request.notification.requested', ['%player%' => $actor, '%count%' => $n->listingItemsTotal]),
                    NotificationType::ListingRequestAnswered => $this->trans('listing_request.notification.answered', ['%player%' => $actor, '%count%' => $n->listingItemsYes, '%total%' => $n->listingItemsTotal]),
                    NotificationType::ListingRequestUnavailable => $this->trans('listing_request.notification.unavailable', ['%player%' => $actor, '%count%' => $n->listingItemsYes]),
                    default => $this->trans('listing_request.notification.expired', ['%player%' => $actor, '%count%' => $n->listingItemsTotal]),
                },
                $n->listingRequestId !== null ? $this->path('listing_request_detail', ['requestId' => $n->listingRequestId]) : $notifications,
            ],
            NotificationType::EventResultClaimed => [
                $this->trans('event_result_claim.notification.claimed', ['%player%' => $actor, '%team%' => $n->teamName ?? '', '%event%' => $n->roundCompetitionName ?? '']),
                $n->puzzleId !== null ? $this->path('puzzle_detail', ['puzzleId' => $n->puzzleId]) : $notifications,
            ],
            NotificationType::EventResultClaimRemoved => [
                $n->teamName === null
                    ? $this->trans('event_result_solo.claim_removed', ['%event%' => $n->roundCompetitionName ?? ''])
                    : $this->trans('event_result_claim.notification.claim_removed', ['%team%' => $n->teamName, '%event%' => $n->roundCompetitionName ?? '']),
                $n->puzzleId !== null ? $this->path('puzzle_detail', ['puzzleId' => $n->puzzleId]) : $notifications,
            ],
            NotificationType::ImportRowsAdded => [
                $this->trans('data_import.notification.done', ['%file%' => $n->importFileName ?? ''])
                    . ' ' . $this->trans('data_import.notification.added', ['%count%' => $n->importRowsAdded]),
                $n->importId !== null ? $this->path('data_import_detail', ['importId' => $n->importId]) : $notifications,
            ],
            NotificationType::ImportRowsTakenBack => [
                $this->trans('data_import.notification.taken_back', ['%count%' => $n->importResultsTakenBack, '%file%' => $n->importFileName ?? '']),
                $n->importId !== null ? $this->path('data_import_detail', ['importId' => $n->importId]) : $notifications,
            ],
            NotificationType::ImportResultsAddedWithYou => [
                $this->trans('data_import.notification.with_you', ['%player%' => $actor, '%count%' => max(1, $n->importRowsAdded)]),
                $this->path('pairs_and_teams'),
            ],
            NotificationType::UnlistedPuzzlesFound => [$this->trans('unlisted_puzzles.notification.found'), $this->path('unlisted_puzzles')],
            NotificationType::ParticipantLinkRequested,
            NotificationType::ParticipantLinkApproved,
            NotificationType::ParticipantLinkDeclined,
            NotificationType::ParticipantListedYou => [
                $this->trans(match ($type) {
                    NotificationType::ParticipantLinkRequested => 'participant_linking.notification.requested',
                    NotificationType::ParticipantLinkApproved => 'participant_linking.notification.approved',
                    NotificationType::ParticipantLinkDeclined => 'participant_linking.notification.declined',
                    default => 'participant_linking.notification.listed_you',
                }, ['%event%' => $n->participantLinkCompetitionName ?? '', '%name%' => $n->participantLinkParticipantName ?? '']),
                $type === NotificationType::ParticipantLinkRequested && $n->participantLinkCompetitionId !== null
                    ? $this->path('participants_sheet', ['competitionId' => $n->participantLinkCompetitionId, 'tab' => 'people', 'filter' => 'asks'])
                    : $this->eventPath($n->participantLinkCompetitionSlug, $n->participantLinkSeriesSlug),
            ],
            NotificationType::CompetitionJoinInvited => [
                $this->trans('online_join.notification.invited_push', ['%name%' => $actor, '%event%' => $n->participantLinkCompetitionName ?? '']),
                $n->participantLinkParticipantId !== null ? $this->path('competition_join_invite', ['participantId' => $n->participantLinkParticipantId]) : $notifications,
            ],
            NotificationType::ResultReactions => [
                $this->reactionsText($n),
                $n->resultTimeId !== null ? $this->path('puzzle_result_detail', ['timeId' => $n->resultTimeId]) : $notifications,
            ],
            NotificationType::FasterThanYou => [
                $n->fasterYourSeconds !== null && $n->time !== null && $n->fasterYourSeconds > $n->time
                    ? $this->trans('native_app.push.faster_body', ['%name%' => $actor, '%time%' => $this->puzzlingTimeFormatter->shortTime($n->time), '%yours%' => $this->puzzlingTimeFormatter->shortTime($n->fasterYourSeconds)])
                    : $this->trans('native_app.push.faster_body_no_best', ['%name%' => $actor, '%time%' => $this->puzzlingTimeFormatter->shortTime($n->time ?? 0)]),
                $n->resultTimeId !== null ? $this->path('puzzle_result_detail', ['timeId' => $n->resultTimeId]) : $notifications,
            ],
            NotificationType::ResultComments,
            NotificationType::ResultCommentReplies => [
                // Titled by the puzzle; the body quotes the newest comment ("Anna: Beautiful colours…"), else the bell's words
                $n->commentText !== null ? $this->commentQuote($n) : $this->commentsText($n),
                $n->resultTimeId !== null
                    ? $this->path('puzzle_result_detail', $type === NotificationType::ResultCommentReplies && $n->commentNewestId !== null
                        ? ['timeId' => $n->resultTimeId, 'comment' => $n->commentNewestId]
                        : ['timeId' => $n->resultTimeId, 'focus' => 'comments'])
                    : $notifications,
            ],
            // Puzzle Q&A (docs/features/home-feed/phase-5-puzzle-qa.md "Notifications"): titled by the puzzle; the bell's
            // words + the question's start (asked) or the newest answer with its own author (answered); opens the question
            NotificationType::PuzzleQuestionAsked,
            NotificationType::PuzzleQuestionAnswered,
            NotificationType::PuzzleAnswerHelpful => [
                $this->puzzleQaText($type, $n),
                $n->qaQuestionId !== null && $n->puzzleId !== null
                    ? $this->path('puzzle_qa_question', ['puzzleId' => $n->puzzleId, 'questionId' => $n->qaQuestionId])
                    : $notifications,
            ],
            NotificationType::HiddenResultShown => [
                $this->trans('hidden_results.notification.shown', ['%puzzle%' => $n->puzzleName ?? '']),
                $n->resultTimeId !== null ? $this->path('puzzle_result_detail', ['timeId' => $n->resultTimeId]) : $notifications,
            ],
            NotificationType::HiddenResultNeedsAttention => [
                $this->trans('hidden_results.notification.needs_attention', ['%puzzle%' => $n->puzzleName ?? '']),
                $this->path('my_profile', ['_fragment' => 'hidden-results']),
            ],
            // Never pushed (forNotification() answers null first) - the text the list shows, should that ever change
            NotificationType::AdvanceRecordingSent => [
                $this->trans('online_advance.notification.sent', ['%round%' => $this->roundNames->shown($n->roundName ?? '', $n->roundGeneratedName), '%competition%' => $n->roundCompetitionName ?? '']),
                $n->roundId !== null ? $this->path('online_advance_runs', ['roundId' => $n->roundId]) : $notifications,
            ],
            NotificationType::AdvanceSolveAsked => [
                $this->trans('online_advance.notification.asked', ['%round%' => $this->roundNames->shown($n->roundName ?? '', $n->roundGeneratedName), '%competition%' => $n->roundCompetitionName ?? '']),
                $n->roundId !== null ? $this->path('online_advance_runs', ['roundId' => $n->roundId]) : $notifications,
            ],
            NotificationType::SpotGiven => [
                $this->trans('round_registration.spot_given.' . ($n->roundName === null ? 'event' : 'round'), [
                    '%event%' => $n->participantLinkCompetitionName ?? '',
                    '%round%' => $n->roundName === null ? '' : $this->roundNames->shown($n->roundName, $n->roundGeneratedName),
                ]),
                $this->eventPath($n->participantLinkCompetitionSlug, $n->participantLinkSeriesSlug),
            ],
            NotificationType::RoundStartsSoon,
            NotificationType::EventTomorrow => [
                $this->eventReminderWords->of($n),
                $this->eventPath($n->participantLinkCompetitionSlug, $n->participantLinkSeriesSlug),
            ],
            NotificationType::EventChanged => [
                $this->eventChangeWords->of($n),
                $this->eventPath($n->participantLinkCompetitionSlug, $n->participantLinkSeriesSlug),
            ],
            NotificationType::StopwatchStillRunning => [
                $this->trans('stopwatch.still_running.' . ($n->stopwatch?->name === null ? 'unnamed' : 'named'), ['%name%' => $n->stopwatch->name ?? '']),
                $n->stopwatch !== null ? $this->path('stopwatch', ['stopwatchId' => $n->stopwatch->id]) : $notifications,
            ],
            // On a locked screen: who and which puzzle, nothing else of it
            NotificationType::StopwatchTogether => [
                $this->trans('stopwatch_people.invitation.' . ($n->stopwatchInvitation?->puzzleName === null ? 'asks' : 'asks_puzzle'), [
                    '%name%' => $n->stopwatchInvitation->ownerName ?? '',
                    '%puzzle%' => $n->stopwatchInvitation->puzzleName ?? '',
                ]),
                $n->stopwatchInvitation !== null ? $this->path('stopwatch', ['stopwatchId' => $n->stopwatchInvitation->stopwatchId]) : $notifications,
            ],
            NotificationType::WishlistOffers => [
                $this->trans('quiet_notice.wishlist_offers.line.' . ($n->wishlistOffers?->words() ?? 'several'), ['%puzzle%' => $n->wishlistOffers->name ?? '', '%count%' => $n->wishlistOffers->count ?? 0]),
                match ($n->wishlistOffers?->count) {
                    null => $notifications,
                    1 => $this->path('marketplace_puzzle', ['puzzleId' => $n->wishlistOffers->puzzleId]),
                    default => $this->path('marketplace', ['onMyWishlist' => 1]),
                },
            ],
            NotificationType::MonthReady => (function () use ($n): array {
                $month = MonthRecapCalendar::monthToldAt($n->notifiedAt);

                return [
                    $this->trans('month_recap.card.title', ['%month%' => MonthRecapFacts::monthName($month, $this->translator->getLocale())]),
                    $this->path('month_recap', ['month' => $month->format('Y-m')]),
                ];
            })(),
            NotificationType::YearAgo => [
                $this->trans('quiet_notice.year_ago.push.' . ($n->yearAgo?->yearsBefore($n->notifiedAt) === 1 ? 'one' : 'more'), [
                    '%puzzle%' => $n->yearAgo->puzzleName ?? '',
                    '%year%' => $n->yearAgo?->finishedOn->format('Y') ?? '',
                ]),
                $n->yearAgo !== null ? $this->path('puzzle_result_detail', ['timeId' => $n->yearAgo->timeId]) : $notifications,
            ],
            // Never composed, see forNotification()
            NotificationType::TeammateLeft, NotificationType::NamedAsTeammate, NotificationType::WholeTeamCancelled, NotificationType::WholeTeamHandedOver => ['', $notifications],
            NotificationType::EventCommunityPhotosAdded => [
                $this->trans('event_photos.notification.added', ['%event%' => $n->participantLinkCompetitionName ?? '']),
                $n->participantLinkCompetitionId !== null
                    ? $this->path('event_photos_by_id', ['competitionId' => $n->participantLinkCompetitionId, 'view' => 'community'])
                    : $notifications,
            ],
        };

        $category = PushCategory::ofNotificationType($type);

        return new PushMessage(
            category: $category,
            // Reactions: "Applause"; "faster": the puzzle's name - neutral, never race-first
            title: match ($type) {
                NotificationType::ResultReactions => $this->trans('native_app.push.title.reactions'),
                NotificationType::EventChanged => $this->trans('native_app.push.title.event_changed'),
                NotificationType::FasterThanYou => $n->puzzleName ?? $this->trans('native_app.push.title.faster'),
                NotificationType::ResultComments, NotificationType::ResultCommentReplies => $n->puzzleName ?? $this->trans('native_app.push.title.comments'),
                NotificationType::PuzzleQuestionAsked, NotificationType::PuzzleQuestionAnswered, NotificationType::PuzzleAnswerHelpful => $n->puzzleName ?? $this->trans('native_app.push.title.questions'),
                default => $this->trans('native_app.push.title.' . $category->value),
            },
            body: self::shorten($body),
            path: $path,
            // One lock-screen slot for all applause, one per puzzle (faster): a new push replaces, never stacks
            threadId: match ($type) {
                NotificationType::ResultReactions => self::APPLAUSE_SLOT,
                NotificationType::FasterThanYou => 'faster-' . ($n->puzzleId ?? $notificationId),
                NotificationType::ResultComments, NotificationType::ResultCommentReplies => 'comments-' . ($n->resultTimeId ?? $notificationId),
                // The lock screen groups one question
                NotificationType::PuzzleQuestionAsked, NotificationType::PuzzleQuestionAnswered, NotificationType::PuzzleAnswerHelpful => 'qa-' . ($n->qaQuestionId ?? $notificationId),
                default => 'notification-' . $notificationId,
            },
            // Where the apps keep every stopwatch
            ownTab: $type === NotificationType::StopwatchTogether ? 'add' : null,
        );
    }

    /**
     * The bell row's words (notifications/_event.html.twig), plain: "Anna and 3 others applauded your finish of London
     * Postcard". The named applauder comes from the
     * read model, which in the worker reveals nobody: never a private player, never one blocked either way.
     */
    private function reactionsText(PlayerNotification $n): string
    {
        $puzzle = $n->puzzleName ?? '';

        $named = $n->reactionNamedPlayerDisplayName();

        return match (true) {
            $named !== null && $n->reactionApplause === 1 => $this->trans('notifications.reactions.applause_named_alone', ['%name%' => $named, '%puzzle%' => $puzzle]),
            $named !== null => $this->trans('notifications.reactions.applause_named', ['%count%' => $n->reactionApplause - 1, '%name%' => $named, '%puzzle%' => $puzzle]),
            default => $this->trans('notifications.reactions.applause_anonymous', ['%count%' => $n->reactionApplause, '%puzzle%' => $puzzle]),
        };
    }

    /**
     * The bell row's words, plain (docs/features/home-feed/phase-4-comments.md "Notifications"): "Anna and 2 others
     * commented on your finish of London Postcard" / "Anna replied to your comment on the finish of …". The named
     * commenter comes from the read model, which in the worker reveals nobody: never a private player, never one blocked
     * either way.
     */
    private function commentsText(PlayerNotification $n): string
    {
        $puzzle = $n->puzzleName ?? '';
        $named = $n->commentNamedPlayerDisplayName();
        $prefix = $n->isCommentReply() ? 'notifications.comment_replies.' : 'notifications.comments.';
        $count = max(1, $n->commentCount);

        return match (true) {
            $named !== null && $count === 1 => $this->trans($prefix . 'named_alone', ['%name%' => $named, '%puzzle%' => $puzzle]),
            $named !== null => $this->trans($prefix . 'named', ['%count%' => $count - 1, '%name%' => $named, '%puzzle%' => $puzzle]),
            default => $this->trans($prefix . 'anonymous', ['%count%' => $count, '%puzzle%' => $puzzle]),
        };
    }

    /**
     * The newest comment, shortened - "Anna: Beautiful colours…" (the chat push precedent); a commenter the reader may
     * not name is "A puzzler"
     */
    private function commentQuote(PlayerNotification $n): string
    {
        $named = $n->commentNamedPlayerDisplayName();
        $text = trim((string) preg_replace('/\s+/u', ' ', (string) $n->commentText));

        return $this->trans($n->isCommentReply() ? 'native_app.push.comment_reply_body' : 'native_app.push.comment_body', [
            '%name%' => $named ?? $this->trans('native_app.push.someone'),
            '%text%' => $text,
        ]);
    }

    /**
     * The bell row's words, plain (docs/features/home-feed/phase-5-puzzle-qa.md "Notifications"): "You solved Hello
     * Vinyl. Can you help Kate?" + the question's start; "Petr answered your question about Hello Vinyl" + "Petr: …".
     * The named person comes from the read model, which in the worker reveals nobody (the asker only when public by
     * their own setting, never one blocked either way).
     */
    private function puzzleQaText(NotificationType $type, PlayerNotification $n): string
    {
        $puzzle = $n->puzzleName ?? '';
        $named = $n->commentNamedPlayerDisplayName();
        $text = trim((string) preg_replace('/\s+/u', ' ', (string) $n->commentText));
        $answerers = max(1, $n->commentCount);

        $line = match (true) {
            $type === NotificationType::PuzzleQuestionAsked && $n->qaNeedsHelp => $this->trans($named !== null ? 'notifications.puzzle_question_asked.open' : 'notifications.puzzle_question_asked.open_masked', ['%name%' => $named ?? '', '%puzzle%' => $puzzle]),
            $type === NotificationType::PuzzleQuestionAsked => $this->trans($named !== null ? 'notifications.puzzle_question_asked.has_answers' : 'notifications.puzzle_question_asked.has_answers_masked', ['%name%' => $named ?? '', '%puzzle%' => $puzzle]),
            $type === NotificationType::PuzzleQuestionAnswered && $named !== null && $answerers === 1 => $this->trans('notifications.puzzle_question_answered.named_alone', ['%name%' => $named, '%puzzle%' => $puzzle]),
            $type === NotificationType::PuzzleQuestionAnswered && $named !== null => $this->trans('notifications.puzzle_question_answered.named', ['%count%' => $answerers - 1, '%name%' => $named, '%puzzle%' => $puzzle]),
            $type === NotificationType::PuzzleQuestionAnswered => $this->trans('notifications.puzzle_question_answered.anonymous', ['%count%' => $answerers, '%puzzle%' => $puzzle]),
            default => $this->trans($named !== null ? 'notifications.puzzle_answer_helpful.named' : 'notifications.puzzle_answer_helpful.masked', ['%name%' => $named ?? '', '%puzzle%' => $puzzle]),
        };

        if ($text === '') {
            return $line;
        }

        return $type === NotificationType::PuzzleQuestionAnswered
            ? $line . ' - ' . $this->trans('native_app.push.comment_body', ['%name%' => $named ?? $this->trans('native_app.push.someone'), '%text%' => $text])
            : $line . ' - ' . $text;
    }

    private function lendingText(NotificationType $type, PlayerNotification $n): string
    {
        $someone = $this->someone();

        return match ($type) {
            NotificationType::PuzzleLentToYou => $this->trans('notifications.lending.lent_to_you', ['%owner%' => $n->ownerPlayerName ?? $someone]),
            NotificationType::PuzzleBorrowedFromYou => $this->trans('notifications.lending.borrowed_from_you', ['%borrower%' => $n->toPlayerName ?? $someone]),
            NotificationType::PuzzleReturnedToYou => $this->trans('notifications.lending.returned_to_you', ['%holder%' => $n->fromPlayerName ?? $someone]),
            NotificationType::PuzzleTakenBack => $this->trans('notifications.lending.taken_back', ['%owner%' => $n->ownerPlayerName ?? $someone]),
            NotificationType::PuzzlePassedToYou => $this->trans('notifications.lending.passed_to_you', ['%from%' => $n->fromPlayerName ?? $someone]),
            NotificationType::PuzzlePassedFromYou => $this->trans('notifications.lending.passed_from_you', ['%to%' => $n->toPlayerName ?? $someone]),
            default => $this->trans('notifications.lending.your_puzzle_passed', ['%from%' => $n->fromPlayerName ?? $someone, '%to%' => $n->toPlayerName ?? $someone]),
        };
    }

    private function officialResultsPath(PlayerNotification $n): null|string
    {
        if ($n->roundCompetitionSlug === null) {
            return null;
        }

        if ($n->roundSlug === null) {
            return $this->eventPath($n->roundCompetitionSlug, $n->roundSeriesSlug);
        }

        return $n->roundSeriesSlug !== null
            ? $this->path('edition_round_results', ['seriesSlug' => $n->roundSeriesSlug, 'editionSlug' => $n->roundCompetitionSlug, 'roundSlug' => $n->roundSlug])
            : $this->path('event_round_results', ['slug' => $n->roundCompetitionSlug, 'roundSlug' => $n->roundSlug]);
    }

    private function eventPath(null|string $competitionSlug, null|string $seriesSlug): string
    {
        if ($competitionSlug === null) {
            return $this->path('events');
        }

        return $seriesSlug !== null
            ? $this->path('edition_detail', ['seriesSlug' => $seriesSlug, 'editionSlug' => $competitionSlug])
            : $this->path('event_detail', ['slug' => $competitionSlug]);
    }

    /**
     * @param array<string, mixed> $parameters
     */
    private function path(string $route, array $parameters = []): string
    {
        return $this->urlGenerator->generate($route, $parameters, UrlGeneratorInterface::ABSOLUTE_PATH);
    }

    private function boxSuggestionText(null|BoxSuggestionNews $news, NotificationType $type): string
    {
        $text = $this->trans('notifications.puzzle_box_suggestion.' . ($news?->outcome($type) ?? 'approved'));
        $name = $news->boxName ?? $news->puzzleName ?? null;
        $more = $news?->morePuzzles() ?? 0;

        return $text
            . ($name !== null ? ' - ' . $name : '')
            . ($more > 0 ? ' ' . $this->trans('notifications.puzzle_box_suggestion.and_more', ['%count%' => $more]) : '');
    }

    /**
     * @param array<string, mixed> $parameters
     */
    private function trans(string $key, array $parameters = []): string
    {
        // The bell's texts are HTML-safe strings (an &nbsp;, a <b>) - a push is plain text. The values are escaped first,
        // so stripping the template's tags never cuts a name like "Tom <3 puzzles"; decoding brings them back
        $escaped = array_map(
            static fn (mixed $value): mixed => is_string($value) ? htmlspecialchars($value, ENT_QUOTES | ENT_HTML5) : $value,
            $parameters,
        );

        return html_entity_decode(strip_tags($this->translator->trans($key, $escaped)), ENT_QUOTES | ENT_HTML5);
    }

    /**
     * A player without a name is shown by their code, like everywhere on the site ("#LXTXPK")
     */
    private function nameOrCode(null|string $name, null|string $code): string
    {
        return PlayerDisplayName::orNull($name, $code) ?? $this->someone();
    }

    private function someone(): string
    {
        return $this->trans('native_app.push.someone');
    }

    private static function locale(null|string $locale): string
    {
        return in_array($locale, self::LOCALES, true) ? $locale : 'en';
    }

    private static function shorten(string $text): string
    {
        $text = trim((string) preg_replace('/\s+/u', ' ', $text));

        return mb_strlen($text) > self::BODY_MAX_LENGTH ? rtrim(mb_substr($text, 0, self::BODY_MAX_LENGTH - 1)) . '…' : $text;
    }
}
