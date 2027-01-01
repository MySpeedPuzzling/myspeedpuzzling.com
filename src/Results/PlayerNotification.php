<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

use DateTimeImmutable;
use SpeedPuzzling\Web\Value\CountryCode;
use SpeedPuzzling\Web\Value\GeneratedRoundName;
use SpeedPuzzling\Web\Value\NotificationType;
use SpeedPuzzling\Web\Value\PartnerKind;
use SpeedPuzzling\Web\Value\PlayerDisplayName;
use SpeedPuzzling\Web\Value\Puzzler;
use SpeedPuzzling\Web\Value\TransferType;
use SpeedPuzzling\Web\Message\RejectPuzzleChangeRequest;

readonly final class PlayerNotification
{
    public function __construct(
        public DateTimeImmutable $notifiedAt,
        public null|DateTimeImmutable $readAt,
        public null|NotificationType $notificationType,
        // Puzzle solving notification fields
        public null|string $targetPlayerId,
        public null|string $targetPlayerName,
        public null|string $targetPlayerAvatar,
        public null|CountryCode $targetPlayerCountry,
        public null|string $puzzleId,
        public null|string $puzzleName,
        public null|string $manufacturerName,
        public null|int $piecesCount,
        public null|int $time,
        public null|bool $firstAttempt,
        public null|bool $unboxed,
        public null|string $puzzleImage,
        public null|float $puzzleImageRatio,
        public null|string $teamId,
        /** @var null|array<Puzzler> */
        public null|array $players,
        // Lending notification fields
        public null|string $transferId = null,
        public null|TransferType $transferType = null,
        public null|string $fromPlayerId = null,
        public null|string $fromPlayerName = null,
        public null|string $fromPlayerAvatar = null,
        public null|string $toPlayerId = null,
        public null|string $toPlayerName = null,
        public null|string $toPlayerAvatar = null,
        public null|string $ownerPlayerId = null,
        public null|string $ownerPlayerName = null,
        public null|string $lendingPuzzleId = null,
        public null|string $lendingPuzzleName = null,
        public null|string $lendingPuzzleImage = null,
        public null|float $lendingPuzzleImageRatio = null,
        public null|string $lendingManufacturerName = null,
        public null|int $lendingPiecesCount = null,
        // Puzzle report notification fields
        public null|string $changeRequestId = null,
        public null|string $changeRequestPuzzleId = null,
        public null|string $changeRequestPuzzleName = null,
        public null|string $changeRequestPuzzleImage = null,
        public null|string $changeRequestRejectionReason = null,
        public null|string $mergeRequestId = null,
        public null|string $mergeRequestPuzzleId = null,
        public null|string $mergeRequestPuzzleName = null,
        public null|string $mergeRequestPuzzleImage = null,
        public null|string $mergeRequestRejectionReason = null,
        // Transaction rating notification fields
        public null|string $soldSwappedItemId = null,
        public null|string $ratingPuzzleName = null,
        public null|string $ratingPuzzleImage = null,
        public null|string $ratingOtherPlayerName = null,
        public null|string $ratingOtherPlayerId = null,
        // Conversation request notification fields
        public null|string $conversationId = null,
        public null|string $conversationInitiatorId = null,
        public null|string $conversationInitiatorName = null,
        public null|string $conversationInitiatorAvatar = null,
        public null|bool $conversationIsMarketplace = null,
        public null|string $conversationPuzzleName = null,
        public null|string $conversationPuzzleImage = null,
        // The target player is a private profile the reader is not allowed to see
        public bool $targetPlayerIsPrivate = false,
        // Current name of the pair/team a PuzzlingTeamRenamed notification is about - null when the name was taken away
        public null|string $teamName = null,
        // GuestLinkRequested / GuestLinkAccepted: the question and the guest it is about
        public null|string $guestLinkRequestId = null,
        public null|string $guestLinkGuestName = null,
        // OfficialResultPublished: the round, and what its page URL is built from (a series edition's or an event's)
        public null|string $roundId = null,
        public null|string $roundName = null,
        // What the name says when we made it ourselves (RoundNames)
        public null|GeneratedRoundName $roundGeneratedName = null,
        public null|string $roundSlug = null,
        public null|string $roundCompetitionName = null,
        public null|string $roundCompetitionSlug = null,
        public null|string $roundSeriesSlug = null,
        // PartnerRequest: the "I'd like to puzzle with you" on the player's listing (who asks = targetPlayer*) and the
        // event it is about, its finder page URL built from the slugs
        public null|string $partnerRequestId = null,
        public null|PartnerKind $partnerRequestKind = null,
        public null|string $partnerRequestNote = null,
        public bool $partnerRequestReplied = false,
        public null|string $partnerCompetitionName = null,
        public null|string $partnerCompetitionSlug = null,
        public null|string $partnerSeriesSlug = null,
        // PartnerTeamedUp / PartnerGroupMember: the reader still has an open listing at that event
        public bool $partnerReaderListed = false,
        // BorrowRequested / BorrowRequestAnswered / BorrowRequestExpired: the request (who = targetPlayer*), how many
        // puzzles it holds and how many the owner said yes to
        public null|string $borrowRequestId = null,
        public int $borrowItemsTotal = 0,
        public null|string $borrowOrganizationName = null,
        public int $borrowItemsYes = 0,
        // An organization's ask nobody on its team has to answer any more
        public bool $borrowIsSettled = false,
        // ListingRequested / ListingRequestAnswered / ListingRequestExpired / ListingRequestUnavailable: the request (who =
        // targetPlayer*), how many listings it holds and how many the seller agreed to (for Unavailable: how many went)
        public null|string $listingRequestId = null,
        public int $listingItemsTotal = 0,
        public int $listingItemsYes = 0,
        // ImportRowsAdded: the reader's spreadsheet import and what the finished "Add" came to
        public null|string $importId = null,
        public null|string $importFileName = null,
        public int $importRowsAdded = 0,
        public int $importRowsAlreadyYours = 0,
        public int $importRowsNotAdded = 0,
        // ImportRowsTakenBack: how many results the admin's Undo deleted, and why
        public int $importResultsTakenBack = 0,
        public null|string $importTakenBackReason = null,
        // SubscribedPlayerAddedTime of an unfinished competition result (docs/features/competitions-management/unfinished-results-plan.md):
        // the pieces placed when the round's time ran out - $time is null, and it is no relax solve
        public null|int $piecesPlaced = null,
        public null|int $finishedLaterSeconds = null,
        // ParticipantLinkRequested / Approved / Declined / ParticipantListedYou (participant-linking.md §9.2): the event
        // (its page URL built from the slugs, the organiser's sheet from its id) and the participant, by the organiser's
        // name; participantLinkNotMe = "Not me" is offered (the organiser's link of the reader stands)
        public null|string $participantLinkCompetitionId = null,
        public null|string $participantLinkCompetitionName = null,
        public null|string $participantLinkCompetitionSlug = null,
        public null|string $participantLinkSeriesSlug = null,
        public null|string $participantLinkParticipantId = null,
        public null|string $participantLinkParticipantName = null,
        public bool $participantLinkNotMe = false,
        // ResultReactions (docs/features/home-feed/phase-3-reactions-share.md): the counts now, and the newest applauder
        // the reader may name (null = nobody nameable - "4 puzzlers applauded…")
        public int $reactionApplause = 0,
        public null|string $reactionNamedPlayerId = null,
        public null|string $reactionNamedPlayerName = null,
        public null|string $reactionNamedPlayerCode = null,
        public null|string $reactionNamedPlayerAvatar = null,
        // FasterThanYou: the reader's solo timed best on the puzzle now (the finisher's time is $time)
        public null|int $fasterYourSeconds = null,
        // When the result was logged - a ResultReactions push only for results of the last 30 days
        public null|DateTimeImmutable $resultTrackedAt = null,
        // The result a ResultReactions / FasterThanYou row is about - its link (the result detail)
        public null|string $resultTimeId = null,
        // ResultComments / ResultCommentReplies (docs/features/home-feed/phase-4-comments.md): how many other people wrote,
        // the newest one the reader may name, the newest text and its id (a reply row's deep link)
        public int $commentCount = 0,
        public null|string $commentNamedPlayerId = null,
        public null|string $commentNamedPlayerName = null,
        public null|string $commentNamedPlayerCode = null,
        public null|string $commentNamedPlayerAvatar = null,
        public null|string $commentText = null,
        public null|string $commentNewestId = null,
        // Puzzle Q&A (docs/features/home-feed/phase-5-puzzle-qa.md "Notifications") - the comment fields above carry the
        // named person, the count of answerers and the text: the target (question or answer), the question, and whether
        // a routed question still needs help
        public null|string $qaEntryId = null,
        public null|string $qaQuestionId = null,
        public bool $qaNeedsHelp = false,
        // The country of the applauder / commenter a row names - the flag on their avatar
        public null|CountryCode $reactionNamedPlayerCountry = null,
        public null|CountryCode $commentNamedPlayerCountry = null,
        // SubscribedPlayerAddedTime: the puzzle is kept secret now (PuzzleSecrecy) - the row says so instead of its name
        public bool $puzzleIsSecret = false,
        // The row itself: where the reader was in the list (notifications_place_controller.js)
        public null|string $id = null,
        // PuzzleBoxChangeApproved / Declined / Closed (docs/features/multi-box/README.md "part 8")
        public null|BoxChangeNews $boxChange = null,
        // PuzzleBoxSuggestionConfirmed / Separate / SamePuzzle / Closed ("What whoever suggested it hears" there)
        public null|BoxSuggestionNews $boxSuggestion = null,
        // RoundStartsSoon, EventTomorrow: the time and the table
        public null|EventReminderFacts $reminder = null,
        // EventChanged: what changed, and what it is now
        public null|EventOfPersonNow $eventNow = null,
        // StopwatchStillRunning
        public null|NotifiedStopwatch $stopwatch = null,
        // StopwatchTogether
        public null|StopwatchInvitation $stopwatchInvitation = null,
        // WishlistOffers
        public null|ToldWishlistOffers $wishlistOffers = null,
        // YearAgo
        public null|ToldYearAgo $yearAgo = null,
        public NotificationPlace $place = new NotificationPlace(),
    ) {
    }

    /**
     * @param array<string, mixed> $row
     */
    public static function fromDatabaseRow(array $row): self
    {
        $players = null;
        $playersData = $row['players'] ?? null;
        if (is_string($playersData)) {
            $players = Puzzler::createPuzzlersFromJson($playersData);
        }

        $readAt = null;
        $readAtData = $row['read_at'] ?? null;
        if (is_string($readAtData)) {
            $readAt = new DateTimeImmutable($readAtData);
        }

        $notifiedAt = $row['notified_at'];
        assert(is_string($notifiedAt));

        $notificationType = $row['notification_type'];
        assert(is_string($notificationType));

        $targetPlayerId = $row['target_player_id'] ?? null;
        // A player without a name is shown as "#CODE" - a private one arrives here with the name already taken away
        // (GetNotifications), each row type then decides whether it may show even the code
        $targetPlayerName = PlayerDisplayName::orNull(
            is_string($row['target_player_name'] ?? null) ? $row['target_player_name'] : null,
            is_string($row['target_player_code'] ?? null) ? $row['target_player_code'] : null,
        );
        $targetPlayerAvatar = $row['target_player_avatar'] ?? null;
        $targetPlayerCountry = $row['target_player_country'] ?? null;
        $puzzleId = $row['puzzle_id'] ?? null;
        $puzzleName = $row['puzzle_name'] ?? null;
        $manufacturerName = $row['manufacturer_name'] ?? null;
        $puzzleImage = $row['puzzle_image'] ?? null;
        $teamId = $row['team_id'] ?? null;
        $transferId = $row['transfer_id'] ?? null;
        $transferType = $row['transfer_type'] ?? null;
        $fromPlayerId = $row['from_player_id'] ?? null;
        $fromPlayerName = $row['from_player_name'] ?? null;
        $fromPlayerAvatar = $row['from_player_avatar'] ?? null;
        $toPlayerId = $row['to_player_id'] ?? null;
        $toPlayerName = $row['to_player_name'] ?? null;
        $toPlayerAvatar = $row['to_player_avatar'] ?? null;
        $ownerPlayerId = $row['owner_player_id'] ?? null;
        $ownerPlayerName = $row['owner_player_name'] ?? null;
        $lendingPuzzleId = $row['lending_puzzle_id'] ?? null;
        $lendingPuzzleName = $row['lending_puzzle_name'] ?? null;
        $lendingPuzzleImage = $row['lending_puzzle_image'] ?? null;
        $lendingManufacturerName = $row['lending_manufacturer_name'] ?? null;

        return new self(
            notifiedAt: new DateTimeImmutable($notifiedAt),
            readAt: $readAt,
            notificationType: NotificationType::tryFrom($notificationType),
            // Puzzle solving fields
            targetPlayerId: is_string($targetPlayerId) ? $targetPlayerId : null,
            targetPlayerName: is_string($targetPlayerName) ? $targetPlayerName : null,
            targetPlayerAvatar: is_string($targetPlayerAvatar) ? $targetPlayerAvatar : null,
            targetPlayerCountry: is_string($targetPlayerCountry) ? CountryCode::fromCode($targetPlayerCountry) : null,
            puzzleId: is_string($puzzleId) ? $puzzleId : null,
            puzzleName: is_string($puzzleName) ? $puzzleName : null,
            manufacturerName: is_string($manufacturerName) ? $manufacturerName : null,
            piecesCount: isset($row['pieces_count']) && is_numeric($row['pieces_count']) ? (int) $row['pieces_count'] : null,
            time: isset($row['time']) && is_numeric($row['time']) ? (int) $row['time'] : null,
            firstAttempt: isset($row['first_attempt']) ? (bool) $row['first_attempt'] : null,
            unboxed: isset($row['unboxed']) ? (bool) $row['unboxed'] : null,
            puzzleImage: is_string($puzzleImage) ? $puzzleImage : null,
            puzzleImageRatio: is_numeric($row['puzzle_image_ratio'] ?? null) ? (float) $row['puzzle_image_ratio'] : null,
            teamId: is_string($teamId) ? $teamId : null,
            players: $players,
            // Lending fields
            transferId: is_string($transferId) ? $transferId : null,
            transferType: is_string($transferType) ? TransferType::tryFrom($transferType) : null,
            fromPlayerId: is_string($fromPlayerId) ? $fromPlayerId : null,
            fromPlayerName: is_string($fromPlayerName) ? $fromPlayerName : null,
            fromPlayerAvatar: is_string($fromPlayerAvatar) ? $fromPlayerAvatar : null,
            toPlayerId: is_string($toPlayerId) ? $toPlayerId : null,
            toPlayerName: is_string($toPlayerName) ? $toPlayerName : null,
            toPlayerAvatar: is_string($toPlayerAvatar) ? $toPlayerAvatar : null,
            ownerPlayerId: is_string($ownerPlayerId) ? $ownerPlayerId : null,
            ownerPlayerName: is_string($ownerPlayerName) ? $ownerPlayerName : null,
            lendingPuzzleId: is_string($lendingPuzzleId) ? $lendingPuzzleId : null,
            lendingPuzzleName: is_string($lendingPuzzleName) ? $lendingPuzzleName : null,
            lendingPuzzleImage: is_string($lendingPuzzleImage) ? $lendingPuzzleImage : null,
            lendingPuzzleImageRatio: is_numeric($row['lending_puzzle_image_ratio'] ?? null) ? (float) $row['lending_puzzle_image_ratio'] : null,
            lendingManufacturerName: is_string($lendingManufacturerName) ? $lendingManufacturerName : null,
            lendingPiecesCount: isset($row['lending_pieces_count']) && is_numeric($row['lending_pieces_count']) ? (int) $row['lending_pieces_count'] : null,
            // Puzzle report fields
            changeRequestId: is_string($row['change_request_id'] ?? null) ? $row['change_request_id'] : null,
            changeRequestPuzzleId: is_string($row['change_request_puzzle_id'] ?? null) ? $row['change_request_puzzle_id'] : null,
            changeRequestPuzzleName: is_string($row['change_request_puzzle_name'] ?? null) ? $row['change_request_puzzle_name'] : null,
            changeRequestPuzzleImage: is_string($row['change_request_puzzle_image'] ?? null) ? $row['change_request_puzzle_image'] : null,
            changeRequestRejectionReason: is_string($row['change_request_rejection_reason'] ?? null) ? $row['change_request_rejection_reason'] : null,
            mergeRequestId: is_string($row['merge_request_id'] ?? null) ? $row['merge_request_id'] : null,
            mergeRequestPuzzleId: is_string($row['merge_request_puzzle_id'] ?? null) ? $row['merge_request_puzzle_id'] : null,
            mergeRequestPuzzleName: is_string($row['merge_request_puzzle_name'] ?? null) ? $row['merge_request_puzzle_name'] : null,
            mergeRequestPuzzleImage: is_string($row['merge_request_puzzle_image'] ?? null) ? $row['merge_request_puzzle_image'] : null,
            mergeRequestRejectionReason: is_string($row['merge_request_rejection_reason'] ?? null) ? $row['merge_request_rejection_reason'] : null,
            // Rating notification fields
            soldSwappedItemId: is_string($row['sold_swapped_item_id'] ?? null) ? $row['sold_swapped_item_id'] : null,
            ratingPuzzleName: is_string($row['rating_puzzle_name'] ?? null) ? $row['rating_puzzle_name'] : null,
            ratingPuzzleImage: is_string($row['rating_puzzle_image'] ?? null) ? $row['rating_puzzle_image'] : null,
            ratingOtherPlayerName: is_string($row['rating_other_player_name'] ?? null) ? $row['rating_other_player_name'] : null,
            ratingOtherPlayerId: is_string($row['rating_other_player_id'] ?? null) ? $row['rating_other_player_id'] : null,
            // Conversation request notification fields
            conversationId: is_string($row['conversation_id'] ?? null) ? $row['conversation_id'] : null,
            conversationInitiatorId: is_string($row['conversation_initiator_id'] ?? null) ? $row['conversation_initiator_id'] : null,
            conversationInitiatorName: is_string($row['conversation_initiator_name'] ?? null) ? $row['conversation_initiator_name'] : null,
            conversationInitiatorAvatar: is_string($row['conversation_initiator_avatar'] ?? null) ? $row['conversation_initiator_avatar'] : null,
            conversationIsMarketplace: isset($row['conversation_is_marketplace']) ? (bool) $row['conversation_is_marketplace'] : null,
            conversationPuzzleName: is_string($row['conversation_puzzle_name'] ?? null) ? $row['conversation_puzzle_name'] : null,
            conversationPuzzleImage: is_string($row['conversation_puzzle_image'] ?? null) ? $row['conversation_puzzle_image'] : null,
            targetPlayerIsPrivate: ($row['target_player_is_private'] ?? false) === true,
            teamName: is_string($row['team_name'] ?? null) ? $row['team_name'] : null,
            guestLinkRequestId: is_string($row['guest_link_request_id'] ?? null) ? $row['guest_link_request_id'] : null,
            guestLinkGuestName: is_string($row['guest_link_guest_name'] ?? null) ? $row['guest_link_guest_name'] : null,
            roundId: is_string($row['round_id'] ?? null) ? $row['round_id'] : null,
            roundName: is_string($row['round_name'] ?? null) ? $row['round_name'] : null,
            roundGeneratedName: GeneratedRoundName::fromJson(is_string($row['round_generated_name'] ?? null) ? $row['round_generated_name'] : null),
            roundSlug: is_string($row['round_slug'] ?? null) ? $row['round_slug'] : null,
            roundCompetitionName: is_string($row['round_competition_name'] ?? null) ? $row['round_competition_name'] : null,
            roundCompetitionSlug: is_string($row['round_competition_slug'] ?? null) ? $row['round_competition_slug'] : null,
            roundSeriesSlug: is_string($row['round_series_slug'] ?? null) ? $row['round_series_slug'] : null,
            partnerRequestId: is_string($row['partner_request_id'] ?? null) ? $row['partner_request_id'] : null,
            partnerRequestKind: is_string($row['partner_request_kind'] ?? null) ? PartnerKind::tryFrom($row['partner_request_kind']) : null,
            partnerRequestNote: is_string($row['partner_request_note'] ?? null) ? $row['partner_request_note'] : null,
            partnerRequestReplied: ($row['partner_request_replied'] ?? false) === true,
            partnerCompetitionName: is_string($row['partner_competition_name'] ?? null) ? $row['partner_competition_name'] : null,
            partnerCompetitionSlug: is_string($row['partner_competition_slug'] ?? null) ? $row['partner_competition_slug'] : null,
            partnerSeriesSlug: is_string($row['partner_series_slug'] ?? null) ? $row['partner_series_slug'] : null,
            partnerReaderListed: ($row['partner_reader_listed'] ?? false) === true,
            borrowRequestId: is_string($row['borrow_request_id'] ?? null) ? $row['borrow_request_id'] : null,
            borrowItemsTotal: is_int($row['borrow_items_total'] ?? null) ? $row['borrow_items_total'] : 0,
            borrowOrganizationName: is_string($row['borrow_organization_name'] ?? null) ? $row['borrow_organization_name'] : null,
            borrowItemsYes: is_int($row['borrow_items_yes'] ?? null) ? $row['borrow_items_yes'] : 0,
            borrowIsSettled: ($row['borrow_is_settled'] ?? null) === true,
            listingRequestId: is_string($row['listing_request_id'] ?? null) ? $row['listing_request_id'] : null,
            listingItemsTotal: is_int($row['listing_items_total'] ?? null) ? $row['listing_items_total'] : 0,
            listingItemsYes: is_int($row['listing_items_yes'] ?? null) ? $row['listing_items_yes'] : 0,
            importId: is_string($row['import_id'] ?? null) ? $row['import_id'] : null,
            importFileName: is_string($row['import_file_name'] ?? null) ? $row['import_file_name'] : null,
            importRowsAdded: is_int($row['import_rows_added'] ?? null) ? $row['import_rows_added'] : 0,
            importRowsAlreadyYours: is_int($row['import_rows_already_yours'] ?? null) ? $row['import_rows_already_yours'] : 0,
            importRowsNotAdded: is_int($row['import_rows_not_added'] ?? null) ? $row['import_rows_not_added'] : 0,
            importResultsTakenBack: is_int($row['import_results_taken_back'] ?? null) ? $row['import_results_taken_back'] : 0,
            importTakenBackReason: is_string($row['import_taken_back_reason'] ?? null) ? $row['import_taken_back_reason'] : null,
            piecesPlaced: is_numeric($row['pieces_placed'] ?? null) ? (int) $row['pieces_placed'] : null,
            finishedLaterSeconds: is_numeric($row['finished_later_seconds'] ?? null) ? (int) $row['finished_later_seconds'] : null,
            participantLinkCompetitionId: is_string($row['participant_link_competition_id'] ?? null) ? $row['participant_link_competition_id'] : null,
            participantLinkCompetitionName: is_string($row['participant_link_competition_name'] ?? null) ? $row['participant_link_competition_name'] : null,
            participantLinkCompetitionSlug: is_string($row['participant_link_competition_slug'] ?? null) ? $row['participant_link_competition_slug'] : null,
            participantLinkSeriesSlug: is_string($row['participant_link_series_slug'] ?? null) ? $row['participant_link_series_slug'] : null,
            participantLinkParticipantId: is_string($row['participant_link_participant_id'] ?? null) ? $row['participant_link_participant_id'] : null,
            participantLinkParticipantName: is_string($row['participant_link_participant_name'] ?? null) ? $row['participant_link_participant_name'] : null,
            participantLinkNotMe: ($row['participant_link_not_me'] ?? false) === true,
            reactionApplause: is_numeric($row['reaction_applause'] ?? null) ? (int) $row['reaction_applause'] : 0,
            reactionNamedPlayerId: is_string($row['reaction_named_player_id'] ?? null) ? $row['reaction_named_player_id'] : null,
            reactionNamedPlayerName: is_string($row['reaction_named_player_name'] ?? null) ? $row['reaction_named_player_name'] : null,
            reactionNamedPlayerCode: is_string($row['reaction_named_player_code'] ?? null) ? $row['reaction_named_player_code'] : null,
            reactionNamedPlayerAvatar: is_string($row['reaction_named_player_avatar'] ?? null) ? $row['reaction_named_player_avatar'] : null,
            fasterYourSeconds: is_numeric($row['faster_your_seconds'] ?? null) ? (int) $row['faster_your_seconds'] : null,
            resultTrackedAt: is_string($row['result_tracked_at'] ?? null) ? new DateTimeImmutable($row['result_tracked_at']) : null,
            resultTimeId: is_string($row['result_time_id'] ?? null) ? $row['result_time_id'] : null,
            commentCount: is_numeric($row['comment_count'] ?? null) ? (int) $row['comment_count'] : 0,
            commentNamedPlayerId: is_string($row['comment_named_player_id'] ?? null) ? $row['comment_named_player_id'] : null,
            commentNamedPlayerName: is_string($row['comment_named_player_name'] ?? null) ? $row['comment_named_player_name'] : null,
            commentNamedPlayerCode: is_string($row['comment_named_player_code'] ?? null) ? $row['comment_named_player_code'] : null,
            commentNamedPlayerAvatar: is_string($row['comment_named_player_avatar'] ?? null) ? $row['comment_named_player_avatar'] : null,
            commentText: is_string($row['comment_text'] ?? null) ? $row['comment_text'] : null,
            commentNewestId: is_string($row['comment_newest_id'] ?? null) ? $row['comment_newest_id'] : null,
            qaEntryId: is_string($row['qa_entry_id'] ?? null) ? $row['qa_entry_id'] : null,
            qaQuestionId: is_string($row['qa_question_id'] ?? null) ? $row['qa_question_id'] : null,
            qaNeedsHelp: ($row['qa_needs_help'] ?? false) === true,
            boxChange: is_string($row['box_change'] ?? null) ? BoxChangeNews::fromJson($row['box_change']) : null,
            boxSuggestion: is_string($row['box_suggestion'] ?? null) ? BoxSuggestionNews::fromJson($row['box_suggestion']) : null,
            reactionNamedPlayerCountry: CountryCode::fromCode(is_string($row['reaction_named_player_country'] ?? null) ? $row['reaction_named_player_country'] : null),
            commentNamedPlayerCountry: CountryCode::fromCode(is_string($row['comment_named_player_country'] ?? null) ? $row['comment_named_player_country'] : null),
            puzzleIsSecret: ($row['puzzle_is_secret'] ?? null) === true,
            id: is_string($row['notification_id'] ?? null) ? $row['notification_id'] : null,
            reminder: ($row['reminder'] ?? null) instanceof EventReminderFacts ? $row['reminder'] : null,
            eventNow: ($row['event_now'] ?? null) instanceof EventOfPersonNow ? $row['event_now'] : null,
            stopwatch: ($row['stopwatch'] ?? null) instanceof NotifiedStopwatch ? $row['stopwatch'] : null,
            stopwatchInvitation: ($row['stopwatch_invitation'] ?? null) instanceof StopwatchInvitation ? $row['stopwatch_invitation'] : null,
            wishlistOffers: ($row['wishlist_offers'] ?? null) instanceof ToldWishlistOffers ? $row['wishlist_offers'] : null,
            yearAgo: ($row['year_ago'] ?? null) instanceof ToldYearAgo ? $row['year_ago'] : null,
            place: NotificationPlace::fromDatabaseRow($row),
        );
    }

    public function isLendingNotification(): bool
    {
        return $this->transferId !== null;
    }

    /**
     * "A puzzler you follow finished a puzzle" - the one kind that is not about the reader
     */
    public function isFollowedFinish(): bool
    {
        return $this->notificationType === NotificationType::SubscribedPlayerAddedTime;
    }

    /**
     * A pair/team time the reader is part of, saved by another member
     */
    public function isTimeAddedWithYou(): bool
    {
        return $this->notificationType === NotificationType::TimeAddedWithYou;
    }

    /**
     * Both comment rows (docs/features/home-feed/phase-4-comments.md): ResultComments and ResultCommentReplies
     */
    public function isResultCommentsNotification(): bool
    {
        return in_array($this->notificationType, [NotificationType::ResultComments, NotificationType::ResultCommentReplies], true) && $this->puzzleId !== null;
    }

    public function isCommentReply(): bool
    {
        return $this->notificationType === NotificationType::ResultCommentReplies;
    }

    /**
     * The newest commenter the reader may name - null when nobody (private to them, blocked either way)
     */
    public function commentNamedPlayerDisplayName(): null|string
    {
        if ($this->commentNamedPlayerId === null) {
            return null;
        }

        return PlayerDisplayName::orNull($this->commentNamedPlayerName, $this->commentNamedPlayerCode);
    }

    /**
     * The three puzzle Q&A rows (docs/features/home-feed/phase-5-puzzle-qa.md "Notifications")
     */
    public function isPuzzleQaNotification(): bool
    {
        return in_array($this->notificationType, [NotificationType::PuzzleQuestionAsked, NotificationType::PuzzleQuestionAnswered, NotificationType::PuzzleAnswerHelpful], true);
    }

    public function isResultReactionsNotification(): bool
    {
        return $this->notificationType === NotificationType::ResultReactions && $this->puzzleId !== null;
    }

    public function isFasterThanYouNotification(): bool
    {
        return $this->notificationType === NotificationType::FasterThanYou && $this->puzzleId !== null;
    }

    /**
     * The newest applauder the reader may name, as the site names a player ("#LXTXPK" without a name) - null when nobody
     */
    public function reactionNamedPlayerDisplayName(): null|string
    {
        if ($this->reactionNamedPlayerId === null) {
            return null;
        }

        return PlayerDisplayName::orNull($this->reactionNamedPlayerName, $this->reactionNamedPlayerCode);
    }

    public function isGroupSolvingTimeEditedNotification(): bool
    {
        return $this->notificationType === NotificationType::GroupSolvingTimeEdited;
    }

    public function isChangeRequestNotification(): bool
    {
        return $this->changeRequestId !== null;
    }

    /**
     * Rejected with the ready reason that another suggestion went in: nobody was wrong, so it is not called "rejected". A
     * reason the moderator changed is theirs, and stays a rejection with that reason.
     */
    public function lostToAnotherSuggestion(): bool
    {
        return $this->notificationType === NotificationType::PuzzleChangeRequestRejected
            && trim($this->changeRequestRejectionReason ?? '') === RejectPuzzleChangeRequest::ANOTHER_WENT_IN;
    }

    public function isMergeRequestNotification(): bool
    {
        return $this->mergeRequestId !== null;
    }

    public function isRatingNotification(): bool
    {
        return $this->soldSwappedItemId !== null;
    }

    /**
     * "Your hidden result couldn't be shown" (docs/features/hidden-results.md) - the HiddenResultShown one rides on the
     * puzzle-solving branch (its target is the released result)
     */
    public function isHiddenResultNeedsAttentionNotification(): bool
    {
        return $this->notificationType === NotificationType::HiddenResultNeedsAttention;
    }

    public function isModeratorRoleNotification(): bool
    {
        return $this->notificationType === NotificationType::ModeratorRoleGranted
            || $this->notificationType === NotificationType::ModeratorRoleRevoked
            || $this->notificationType === NotificationType::ModeratorInvitationReceived;
    }

    public function isGuestLinkNotification(): bool
    {
        return $this->notificationType === NotificationType::GuestLinkRequested
            || $this->notificationType === NotificationType::GuestLinkAccepted
            || $this->notificationType === NotificationType::GuestClaimRequested
            || $this->notificationType === NotificationType::GuestClaimAccepted;
    }

    /**
     * An imported event result (docs/features/event-results-import/README.md "Gates"): somebody joined a team the player
     * claimed, or the player's claim was taken back.
     */
    public function isEventResultClaimNotification(): bool
    {
        return $this->notificationType === NotificationType::EventResultClaimed
            || $this->notificationType === NotificationType::EventResultClaimRemoved;
    }

    public function isPuzzlingTeamRenamedNotification(): bool
    {
        return $this->notificationType === NotificationType::PuzzlingTeamRenamed;
    }

    /**
     * "<player> added you to results you solved together" - the target is the pair/team they are of now.
     */
    public function isResultsSharedNotification(): bool
    {
        return $this->notificationType === NotificationType::ResultsSharedWithYou;
    }

    public function isOfficialResultNotification(): bool
    {
        return $this->notificationType === NotificationType::OfficialResultPublished && $this->roundId !== null;
    }

    /**
     * A host accepted or refused the unofficial result the player sent (venue-parts.md §5)
     */
    public function isUnofficialResultAnsweredNotification(): bool
    {
        return ($this->notificationType === NotificationType::UnofficialResultAccepted || $this->notificationType === NotificationType::UnofficialResultRefused)
            && $this->roundId !== null;
    }

    public function isUnofficialResultAccepted(): bool
    {
        return $this->notificationType === NotificationType::UnofficialResultAccepted;
    }

    /**
     * A solve recorded in advance waits for a host's check (venue-parts.md §7) - told to the event's organisers only
     */
    public function isAdvanceRecordingSentNotification(): bool
    {
        return $this->notificationType === NotificationType::AdvanceRecordingSent && $this->roundId !== null;
    }

    /**
     * Somebody asked at the private address to solve a round in advance (venue-parts.md §7) - organisers only
     */
    public function isAdvanceSolveAskedNotification(): bool
    {
        return $this->notificationType === NotificationType::AdvanceSolveAsked && $this->roundId !== null;
    }

    public function isOnlineTimelapseReadyNotification(): bool
    {
        return $this->notificationType === NotificationType::OnlineTimelapseReady && $this->roundId !== null;
    }

    public function isPartnerRequestNotification(): bool
    {
        return $this->notificationType === NotificationType::PartnerRequest && $this->partnerRequestId !== null;
    }

    public function isPartnerTeamedUpNotification(): bool
    {
        return $this->notificationType === NotificationType::PartnerTeamedUp && $this->partnerCompetitionName !== null;
    }

    public function isPartnerGroupMemberNotification(): bool
    {
        return $this->notificationType === NotificationType::PartnerGroupMember && $this->partnerCompetitionName !== null;
    }

    public function isConversationRequestNotification(): bool
    {
        return $this->conversationId !== null;
    }

    /**
     * "Some of your unlisted puzzles may be in the catalogue now" - no target: the page it leads to is the reader's own.
     */
    public function isUnlistedPuzzlesNotification(): bool
    {
        return $this->notificationType === NotificationType::UnlistedPuzzlesFound;
    }

    /**
     * "<importer> added N results with you from a spreadsheet" (docs/features/data-import/people.md): the reader is
     * a registered partner on results of somebody's import. `importRowsAdded` is the reader's own count.
     */
    public function isImportPartnerNotification(): bool
    {
        return $this->notificationType === NotificationType::ImportResultsAddedWithYou;
    }

    public function isImportNotification(): bool
    {
        return $this->importId !== null && in_array($this->notificationType, [NotificationType::ImportRowsAdded, NotificationType::ImportRowsTakenBack], true);
    }

    public function isListingRequestNotification(): bool
    {
        return $this->listingRequestId !== null && in_array($this->notificationType, [
            NotificationType::ListingRequested,
            NotificationType::ListingRequestAnswered,
            NotificationType::ListingRequestExpired,
            NotificationType::ListingRequestUnavailable,
        ], true);
    }

    /**
     * Participant linking (docs/features/competitions-management/participant-linking.md §9.2)
     */
    public function isParticipantLinkNotification(): bool
    {
        return $this->participantLinkCompetitionId !== null && in_array($this->notificationType, [
            NotificationType::ParticipantLinkRequested,
            NotificationType::ParticipantLinkApproved,
            NotificationType::ParticipantLinkDeclined,
            NotificationType::ParticipantListedYou,
        ], true);
    }

    /**
     * A co-puzzler pick on an online event's join link (docs/features/online-competitions/join-link.md D5): the event and
     * the member row ride on the participant link fields, who picked on the target player fields
     */
    public function isCompetitionJoinInviteNotification(): bool
    {
        return $this->participantLinkParticipantId !== null && $this->notificationType === NotificationType::CompetitionJoinInvited;
    }

    /**
     * Somebody gave their place in the reader's pair or team back (registration.md "Somebody leaves a pair or team"): the
     * event and who left ride on the participant link fields (no name = never told whom), the round on the round fields and
     * whether it was a pair or a team on the partner request's kind - both null for several rounds at once
     */
    public function isTeammateLeftNotification(): bool
    {
        return $this->participantLinkCompetitionId !== null && $this->notificationType === NotificationType::TeammateLeft;
    }

    /**
     * A spot from the waitlist (registration.md): the event rides on the participant link fields, the round - when it is a
     * single one - on the round fields
     */
    public function isSpotGivenNotification(): bool
    {
        return $this->participantLinkCompetitionId !== null && $this->notificationType === NotificationType::SpotGiven;
    }

    /**
     * Somebody named the reader as their teammate (registration.md "Named as a teammate"): the event and who it was ride on the
     * participant link fields, the round on the round fields - null for several rounds at once
     */
    public function isNamedAsTeammateNotification(): bool
    {
        return $this->participantLinkCompetitionId !== null && $this->notificationType === NotificationType::NamedAsTeammate;
    }

    /**
     * "Your round starts soon", "your event is tomorrow" (docs/features/event-reminders.md), on the same fields
     */
    public function isEventReminderNotification(): bool
    {
        return $this->participantLinkCompetitionId !== null && in_array($this->notificationType, [NotificationType::RoundStartsSoon, NotificationType::EventTomorrow], true);
    }

    /**
     * "Something changed" at the reader's event (docs/features/event-changed.md), on the same fields
     */
    public function isEventChangedNotification(): bool
    {
        return $this->participantLinkCompetitionId !== null && $this->notificationType === NotificationType::EventChanged;
    }

    /** `round_registration.teammate_left.*` */
    public function teammateLeftWords(): string
    {
        return match (true) {
            $this->roundName === null || $this->partnerRequestKind === null => 'event',
            $this->isAboutWholeTeam() => 'whole_' . $this->partnerRequestKind->value,
            default => $this->partnerRequestKind->value,
        };
    }

    /**
     * One person registers the whole pair or team of the round (registration.md) - on the partner request's field
     */
    public function isAboutWholeTeam(): bool
    {
        return $this->participantLinkCompetitionId !== null && $this->roundId !== null && $this->partnerReaderListed === true;
    }

    /**
     * Whoever registered the reader's pair or team cancelled it or left it to them, on the fields of isTeammateLeftNotification()
     */
    public function isWholeTeamNotification(): bool
    {
        return $this->participantLinkCompetitionId !== null && in_array($this->notificationType, [NotificationType::WholeTeamCancelled, NotificationType::WholeTeamHandedOver], true);
    }

    /** `whole_team.bell.*` */
    public function wholeTeamWords(): string
    {
        $what = $this->notificationType === NotificationType::WholeTeamCancelled ? 'cancelled' : 'handed_over';

        return $what . '_' . ($this->partnerRequestKind->value ?? 'team');
    }

    /**
     * "New community photos at {event}" (docs/features/galleries.md §4.8): the event's id, name and address ride on the
     * participant link fields - no uploader is named
     */
    public function isEventCommunityPhotosNotification(): bool
    {
        return $this->participantLinkCompetitionId !== null && $this->notificationType === NotificationType::EventCommunityPhotosAdded;
    }

    public function isBorrowRequestNotification(): bool
    {
        return $this->borrowRequestId !== null && in_array($this->notificationType, [
            NotificationType::BorrowRequested,
            NotificationType::BorrowRequestAnswered,
            NotificationType::BorrowRequestExpired,
        ], true);
    }
}
