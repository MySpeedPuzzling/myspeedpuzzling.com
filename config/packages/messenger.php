<?php

declare(strict_types=1);

namespace Symfony\Component\DependencyInjection\Loader\Configurator;

use SpeedPuzzling\Web\Message\InviteToStopwatch;
use SpeedPuzzling\Web\Message\FetchImportPhotos;
use SpeedPuzzling\Web\Message\DeleteObsoletePuzzleImage;
use SpeedPuzzling\Web\Message\DeliverLiveCard;
use SpeedPuzzling\Web\Message\DeliverPush;
use SpeedPuzzling\Web\Message\EndStoppedStopwatchCard;
use SpeedPuzzling\Web\Message\SendStopwatchCards;
use SpeedPuzzling\Web\Message\PushCatalogueDecisions;
use SpeedPuzzling\Web\Message\PushFollowedPlayerTime;
use SpeedPuzzling\Web\Message\PushTimeAddedWithYou;
use SpeedPuzzling\Web\Message\PublishNotificationCounts;
use SpeedPuzzling\Web\Message\DeleteOnlineReferenceImage;
use SpeedPuzzling\Web\Message\DeleteCompetitionDisplayImages;
use SpeedPuzzling\Web\Message\DeleteEventPhotoFiles;
use SpeedPuzzling\Web\Message\DeleteLiveVideoPeopleOfDeletedEvent;
use SpeedPuzzling\Web\Message\RetryLiveVideoRemoval;
use SpeedPuzzling\Web\Message\TidyStageMeeting;
use SpeedPuzzling\Web\Message\DeleteCopyPhotoObjects;
use SpeedPuzzling\Web\Message\DeleteHiddenResultObjects;
use SpeedPuzzling\Web\Message\ReleaseHiddenResultWhenDue;
use SpeedPuzzling\Web\Message\DeletePageSectionImages;
use SpeedPuzzling\Web\Message\AutoConfirmOnlineFinish;
use SpeedPuzzling\Web\Message\AddOnlineResultToProfile;
use SpeedPuzzling\Web\Message\PlanOnlineTimelapseRender;
use SpeedPuzzling\Web\Message\PlanOnlineTimelapsesOfRound;
use SpeedPuzzling\Web\Message\ReleaseAdvanceRuns;
use SpeedPuzzling\Web\Message\RenderOnlineTimelapse;
use SpeedPuzzling\Web\Message\AutoConfirmOnlineRound;
use SpeedPuzzling\Web\Message\PublishOnlineRoundWhenDone;
use SpeedPuzzling\Web\Message\AwardXpForSolvingTime;
use SpeedPuzzling\Web\Message\AwardSantaClaus;
use SpeedPuzzling\Web\Message\BackfillFeedEvents;
use SpeedPuzzling\Web\Message\RecalculateFeedPlaces;
use SpeedPuzzling\Web\Message\NotifyFasterThanYou;
use SpeedPuzzling\Web\Message\RecordResultInFeed;
use SpeedPuzzling\Web\Message\RefreshResultInFeed;
use SpeedPuzzling\Web\Message\CheckOnlineFinishPhoto;
use SpeedPuzzling\Web\Message\EnableSavingPaymentMethodOnSubscription;
use SpeedPuzzling\Web\Message\CompensateXpForDeletedSolve;
use SpeedPuzzling\Web\Message\DeletePlayerStoredFiles;
use SpeedPuzzling\Web\Message\PrepareDigestEmailForPlayer;
use SpeedPuzzling\Web\Message\ProcessSesEvent;
use SpeedPuzzling\Web\Message\PushNewsletterSubscriberToListmonk;
use SpeedPuzzling\Web\Message\BuildImportPuzzles;
use SpeedPuzzling\Web\Message\MatchImportPuzzlesFuzzy;
use SpeedPuzzling\Web\Message\ParseImportSheet;
use SpeedPuzzling\Web\Message\ProcessImportBatch;
use SpeedPuzzling\Web\Message\AnswerImportPuzzlePile;
use SpeedPuzzling\Web\Message\DeliverRoundCards;
use SpeedPuzzling\Web\Message\LookAtRoundCard;
use SpeedPuzzling\Web\Message\ProcessImportGroupAnswer;
use SpeedPuzzling\Web\Message\ProcessImportUndo;
use SpeedPuzzling\Web\Message\ProcessUnlistedPairing;
use SpeedPuzzling\Web\Message\ProposeImportMappings;
use SpeedPuzzling\Web\Message\ShareImportLayout;
use SpeedPuzzling\Web\Message\ReadImportFile;
use SpeedPuzzling\Web\Message\RecalculateBadgesForPlayer;
use SpeedPuzzling\Web\Message\RecalculateDerivedMetricsForPuzzle;
use SpeedPuzzling\Web\Message\RecalculateKarma;
use SpeedPuzzling\Web\Message\RecalculateRanking;
use SpeedPuzzling\Web\Message\RecalculateRankingRound;
use SpeedPuzzling\Web\Message\RecalculateXpChainForSolve;
use SpeedPuzzling\Web\Message\RecalculateXpForPlayer;
use SpeedPuzzling\Web\Message\RemindOfRoundWithoutCard;
use SpeedPuzzling\Web\Message\RemoveNewsletterSubscriberFromListmonk;
use SpeedPuzzling\Web\Message\SendPartnerListingReminder;
use SpeedPuzzling\Web\Message\SendBorrowRequestEmail;
use SpeedPuzzling\Web\Message\SendImportAddedEmail;
use SpeedPuzzling\Web\Message\SendListingRequestEmail;
use SpeedPuzzling\Web\Message\SendPartnerRequestEmail;
use SpeedPuzzling\Web\Message\SendPartnerTeamedUpEmail;
use SpeedPuzzling\Web\Message\SendEmailChangeNotice;
use SpeedPuzzling\Web\Message\SendAnswerReminder;
use SpeedPuzzling\Web\Message\SendParticipantClaimInvitation;
use SpeedPuzzling\Web\Message\SendPlayerContentDigest;
use SpeedPuzzling\Web\Message\SettleToDoItems;
use SpeedPuzzling\Web\Message\SettleToDoList;
use SpeedPuzzling\Web\Message\SettleXpBonuses;
use SpeedPuzzling\Web\Message\StartImportFromGoogleSheet;
use SpeedPuzzling\Web\Message\VerifyOnlineMedia;
use SpeedPuzzling\Web\Message\WarmAnalyticsStudioPredictions;
use Symfony\Component\Mailer\Messenger\SendEmailMessage;
use SpeedPuzzling\Web\Message\RemoveFromLoungeTables;
use SpeedPuzzling\Web\Message\SendCompetitionJoinInviteEmail;
use SpeedPuzzling\Web\Message\SendOnlineJoinLinkEmail;
use SpeedPuzzling\Web\Message\SyncRevenue;

return App::config([
    'framework' => [
        'messenger' => [
            'buses' => [
                'command_bus' => [
                    'middleware' => [
                        // OUTERMOST on purpose: it must see HandlerFailedException
                        // only after doctrine_transaction has rolled back, so a
                        // handler's 404-flavoured exception reaches the controller
                        // as itself (→ real 404) instead of a wrapper (→ silent 500
                        // that Sentry discards). See the class docblock.
                        'SpeedPuzzling\Web\Services\MessengerMiddleware\UnwrapHttpExceptionMiddleware',
                        'SpeedPuzzling\Web\Services\MessengerMiddleware\ClearEntityManagerMiddleware',
                        // Outside the transaction (and the locks) on purpose: the live bell publishes the counts of
                        // the players whose bell rows changed only after the outermost message committed
                        'SpeedPuzzling\Web\Services\MessengerMiddleware\PublishNotificationCountsMiddleware',
                        // Outside the transaction on purpose: "Your event is live" forgets the players whose participant
                        // rows changed only after the outermost message committed
                        'SpeedPuzzling\Web\Services\MessengerMiddleware\ForgetLiveEventShortcutsMiddleware',
                        // Outside doctrine_transaction on purpose: the per-key lock of a
                        // SerializedByLock message is released only after the commit.
                        'SpeedPuzzling\Web\Services\MessengerMiddleware\LockUntilCommittedMiddleware',
                        // doctrine_transaction for every message but a HandledOutsideTransaction one (its handler
                        // waits for a slow external call - its write is a message of its own)
                        'SpeedPuzzling\Web\Services\MessengerMiddleware\TransactionMiddleware',
                        // Innermost: a season's change never reaches a ranking over time and the other way round
                        'SpeedPuzzling\Web\Services\MessengerMiddleware\LeagueKindMiddleware',
                    ],
                ],
            ],
            'failure_transport' => 'failed',
            'transports' => [
                'sync' => [
                    'dsn' => 'sync://',
                ],
                'failed' => [
                    'dsn' => 'doctrine://default?queue_name=failed',
                ],
                'async' => [
                    'dsn' => '%env(MESSENGER_TRANSPORT_DSN)%?auto_setup=false',
                    // Exponential backoff: 30s, 2m, 8m, 30m (capped) — transient failures
                    // like SMTP timeouts need minutes, not the default 1s/2s/4s
                    'retry_strategy' => [
                        'max_retries' => 4,
                        'delay' => 30000,
                        'multiplier' => 4,
                        'max_delay' => 1800000,
                    ],
                ],
                // Dedicated queue on the same Doctrine table, drained by the digest
                // consumer container — SMTP pacing stays isolated from transactional mail.
                // The spreadsheet import's own queue on the same Doctrine table, drained by its own consumer
                // container: reading a file, searching similar names and adding rows are many short jobs that
                // must never wait in front of the sign-in e-mails on `async` (docs/features/data-import/README.md
                // D9). No retries: an import job is driven by the rows' state and continued by its own sweeper -
                // a failed job is recorded on the import, never re-run blindly.
                'imports' => [
                    'dsn' => '%env(MESSENGER_TRANSPORT_DSN)%?auto_setup=false&queue_name=imports',
                    'retry_strategy' => [
                        'max_retries' => 0,
                    ],
                ],
                // The analytics studio's round-wide prediction warm (docs/features/competitions-management/
                // analytics-studio.md R28): its own queue on the same Doctrine table, drained by its own consumer
                // container (lily.srv `studio-consumer`), so a warm never delays a player's spreadsheet import on
                // `imports` nor the sign-in e-mails on `async`. No retries: a lost warm is asked for again by the next
                // page request
                'analytics_studio' => [
                    'dsn' => '%env(MESSENGER_TRANSPORT_DSN)%?auto_setup=false&queue_name=analytics_studio',
                    'retry_strategy' => [
                        'max_retries' => 0,
                    ],
                ],
                // The time-lapse worker's own queue (venue.md §5 "As built: G, pull request 2"): ffmpeg renders a run's
                // video for seconds to a minute, so it never waits in front of `async` and never runs inside a web or
                // `async` container - its own consumer (lily.srv `timelapse-consumer`, `messenger:consume timelapse`). No
                // retries: a failure is recorded on the video row (RecordOnlineTimelapseRenderFailed), a dead worker's
                // claim goes stale and the next trigger takes it again (OnlineTimelapseVideo::MAX_ATTEMPTS)
                // redeliver_timeout: a message a dead worker held goes to another after 65 minutes - after the claim went
                // stale (OnlineTimelapseVideo::STALE_AFTER_SECONDS, 60 min = twice an attempt's worst case), so the claim
                // is retaken; a living attempt is never doubled. What no redelivery takes again: the daily prune
                'timelapse' => [
                    'dsn' => '%env(MESSENGER_TRANSPORT_DSN)%?auto_setup=false&queue_name=timelapse&redeliver_timeout=3900',
                    'retry_strategy' => [
                        'max_retries' => 0,
                    ],
                ],
                'content_digest_emails' => [
                    'dsn' => '%env(MESSENGER_TRANSPORT_DSN)%?auto_setup=false&queue_name=content_digest_emails',
                    'retry_strategy' => [
                        'max_retries' => 5,
                        'delay' => 60_000,         // 1m → 4m → 16m → 64m → 4h (capped)
                        'multiplier' => 4,
                        'max_delay' => 14_400_000, // 4h
                    ],
                ],
            ],
            'routing' => [
                SendEmailMessage::class => 'async',
                PrepareDigestEmailForPlayer::class => 'async',
                // The partner finder's "I'd like to puzzle with you" e-mail - never in the sender's request
                // (docs/features/partner-finder.md D6)
                SendPartnerRequestEmail::class => 'async',
                SendBorrowRequestEmail::class => 'async',
                SendListingRequestEmail::class => 'async',
                // Its "Still looking?" reminder, planned by the daily myspeedpuzzling:remind-partner-listings
                SendPartnerListingReminder::class => 'async',
                // "<name> says you teamed up" beside the PartnerTeamedUp notification
                SendPartnerTeamedUpEmail::class => 'async',
                // One claim invitation e-mail per person, queued by SendParticipantClaimInvitations (participant-linking.md §5.5)
                // Never breaks the change of the address itself
                SendEmailChangeNotice::class => 'async',
                SendParticipantClaimInvitation::class => 'async',
                SendAnswerReminder::class => 'async',
                // The join link's e-mails, after the commit (docs/features/online-competitions/join-link.md D5, D7)
                SendOnlineJoinLinkEmail::class => 'async',
                SendCompetitionJoinInviteEmail::class => 'async',
                RecalculateDerivedMetricsForPuzzle::class => 'async',
                // Listmonk API calls must not block or fail the user-facing request
                PushNewsletterSubscriberToListmonk::class => 'async',
                RemoveNewsletterSubscriberFromListmonk::class => 'async',
                // Amazon SES events: the endpoint answers SNS at once (docs/features/mass-mailing/README.md)
                ProcessSesEvent::class => 'async',
                // Lounge tables' video rooms (F3): a RealtimeKit call per member never waits in a phone's venue read
                RemoveFromLoungeTables::class => 'async',
                // The revenue ledger: a webhook only queues it, Stripe is read in the worker (docs/features/revenue.md)
                SyncRevenue::class => 'async',
                // Object storage calls after an account deletion - never in the way of the deletion
                DeletePlayerStoredFiles::class => 'async',
                DeleteObsoletePuzzleImage::class => 'async',
                DeletePageSectionImages::class => 'async',
                DeleteCompetitionDisplayImages::class => 'async',
                // Photos uploaded to events: their objects after the commit, unless still referenced (galleries.md §4.2)
                DeleteEventPhotoFiles::class => 'async',
                // The people of a deleted event's live video rooms: RealtimeKit's API after the commit (venue.md §2.8)
                DeleteLiveVideoPeopleOfDeletedEvent::class => 'async',
                // Taken out of a live video room while RealtimeKit did not answer: tried again (venue.md §2.6)
                RetryLiveVideoRemoval::class => 'async',
                // A scheduled start: who stands on the Stage leaves the public stage meeting when they count as solving
                // (StageMeetingRemoval, delayed until that moment)
                TidyStageMeeting::class => 'async',
                // A removed photo of a player's copy: its objects after the commit, unless still referenced
                DeleteCopyPhotoObjects::class => 'async',
                // Hidden results (docs/features/hidden-results.md §5): the precise release, delayed until its moment
                // (DelayStamp - `available_at`), and the private photos of a row that was shown or deleted
                ReleaseHiddenResultWhenDue::class => 'async',
                DeleteHiddenResultObjects::class => 'async',
                // An online round's replaced or removed reference image, after the commit (OnlineReferenceImages)
                DeleteOnlineReferenceImage::class => 'async',
                RecalculateBadgesForPlayer::class => 'async',
                // Its own message on the queue, never inside GiftVouchersPurchased: a failing award must not roll back
                // the buyer's voucher e-mail (the event's other handler) - docs/features/badges.md "Santa Claus"
                AwardSantaClaus::class => 'async',
                RecalculateXpForPlayer::class => 'async',
                // Karma after a moderation decision - never in the way of the decision (docs/features/karma.md)
                RecalculateKarma::class => 'async',
                // A ranking over time follows the official results (docs/features/leagues/ranking.md) - never in the request
                // that published or corrected them
                RecalculateRanking::class => 'async',
                RecalculateRankingRound::class => 'async',
                AwardXpForSolvingTime::class => 'async',
                RecalculateXpChainForSolve::class => 'async',
                CompensateXpForDeletedSolve::class => 'async',
                SettleXpBonuses::class => 'async',
                // A HEAD request to object storage after a phone reported an evidence upload - never in the phone's
                // request; a missing object is tried again by the transport (docs/features/online-competitions/)
                VerifyOnlineMedia::class => 'async',
                // The completeness check of a finish photo: the CV worker downloads and checks it - seconds, never in a
                // request, nor in a transaction (HandledOutsideTransaction - its row is written by RecordOnlineMediaCheck,
                // not routed: handled at once); a busy worker is asked again by a delayed message of the handler's own
                // (Phase 3)
                CheckOnlineFinishPhoto::class => 'async',
                // The automatic confirmation of an online round's taps (docs/features/online-competitions/join-link.md §3.2):
                // delayed past the tap's undo window (DelayStamp - the Doctrine transport keeps it in `available_at`), and
                // the round-end safety net delayed to the round's end; each handled under the participants lock
                AutoConfirmOnlineFinish::class => 'async',
                PlanOnlineTimelapseRender::class => 'async',
                PlanOnlineTimelapsesOfRound::class => 'async',
                RenderOnlineTimelapse::class => 'timelapse',
                AutoConfirmOnlineRound::class => 'async',
                // An online result on its way to the profile (venue-parts.md §1): after the commit of the confirmation,
                // outside a transaction - it reads the finish photo from the store; a refusal never fails the confirmation
                AddOnlineResultToProfile::class => 'async',
                // A venue round's publishing by itself (venue-parts.md §2 "Publishing"): delayed from the round's end and
                // asked again every 2 minutes until it publishes - under the participants lock
                PublishOnlineRoundWhenDone::class => 'async',
                // Solves recorded in advance become official a little after the round's end (venue-parts.md §7) - delayed
                ReleaseAdvanceRuns::class => 'async',
                // One Stripe call after a failed payment (docs/features/stripe.md "Cards") - never in the Stripe webhook's
                // request; a Stripe error is tried again by the transport
                EnableSavingPaymentMethodOnSubscription::class => 'async',
                // Push notifications (docs/features/mobile-apps/push-notifications.md): never in the request. The followed
                // players' fan-out after a time is saved, then one HTTP/2 request to APNs or FCM per device - outside a
                // transaction (HandledOutsideTransaction); a busy provider is tried again by the transport's backoff, a push
                // older than an hour is dropped instead. NotificationCreated rides the Events\* rule below
                PushFollowedPlayerTime::class => 'async',
                PushTimeAddedWithYou::class => 'async',
                // "Eva wants to puzzle with you": nobody's tap waits for it
                InviteToStopwatch::class => 'async',
                // Decided suggestions of a player, 10 minutes after the last one - delayed
                PushCatalogueDecisions::class => 'async',
                // The live bell of a time's followers (more than PublishNotificationCountsMiddleware::INLINE_LIMIT
                // players) - never hundreds of counts in the request that saved the time
                PublishNotificationCounts::class => 'async',
                DeliverPush::class => 'async',
                // The cards on the lock screen (docs/features/mobile-apps/lock-screen.md): which phones, then one request per phone,
                // and two hours after a Stop the iPhone's card goes - delayed
                SendStopwatchCards::class => 'async',
                DeliverLiveCard::class => 'async',
                EndStoppedStopwatchCard::class => 'async',
                // The card of a competition round: one look a minute per round - delayed -, then up to 100 phones a message
                LookAtRoundCard::class => 'async',
                DeliverRoundCards::class => 'async',
                RemindOfRoundWithoutCard::class => 'async',
                SendPlayerContentDigest::class => 'content_digest_emails',
                // Home's feed log (docs/features/home-feed/phase-2-feed.md "Write path"): queued by the sync
                // PuzzleSolved / PuzzleSolvingTimeModified handlers - the facts are never worked out in the request that
                // saved the result. The backfill's days go to `imports`, so 30 days of history never delay a sign-in
                // e-mail on `async`
                RecordResultInFeed::class => 'async',
                RefreshResultInFeed::class => 'async',
                // "Someone was faster than you", an hour after the finish (DelayStamp) - docs/features/home-feed/phase-3-reactions-share.md
                NotifyFasterThanYou::class => 'async',
                BackfillFeedEvents::class => 'imports',
                RecalculateFeedPlaces::class => 'imports',
                // The To do lists a result finishes or opens again (docs/features/collections/types-and-look.md) - queued
                // by the sync result events like the feed, never worked out in the request that saves the result
                SettleToDoItems::class => 'async',
                // Old results on a list switched to To do (the same doc)
                SettleToDoList::class => 'async',
                // Reading an uploaded spreadsheet into the import's tables: downloads and parses the file outside a
                // transaction (HandledOutsideTransaction), writes through small messages of its own - not routed:
                // handled at once, each in its transaction (docs/features/data-import/reading.md)
                ReadImportFile::class => 'imports',
                // Recognising a read import's sheets and parsing their rows (docs/features/data-import/columns.md): both
                // read thousands of rows outside a transaction and write through small messages of their own
                ProposeImportMappings::class => 'imports',
                ParseImportSheet::class => 'imports',
                // Sheets of a workbook following a confirmed one: each is worked out from its own rows, outside a
                // transaction (docs/features/data-import/layouts.md "One workbook")
                ShareImportLayout::class => 'imports',
                // Pairing an import's distinct puzzles with the catalogue (docs/features/data-import/pairing.md): the
                // exact rules for the whole import in one short job, the similar-name search in chunks that queue
                // themselves again - other players' imports take their turns in between
                BuildImportPuzzles::class => 'imports',
                MatchImportPuzzlesFuzzy::class => 'imports',
                // Fetching a Google sheet's export for an import: waits for Google outside a transaction, then hands
                // the file to the reading above (docs/features/data-import/google-sheets.md)
                StartImportFromGoogleSheet::class => 'imports',
                // Adding an import's rows to the profile and taking them back (docs/features/data-import/adding.md):
                // turns of a few rows outside a transaction, each row a message of its own (not routed: handled at
                // once), the job sending itself again - other players' imports take their turns in between
                ProcessImportBatch::class => 'imports',
                ProcessImportUndo::class => 'imports',
                // The photos an import's file links to (docs/features/data-import/photos.md): a few a turn, the job sending
                // itself again
                FetchImportPhotos::class => 'imports',
                // One answer for a whole group of an import's rows (docs/features/data-import/group-answers.md):
                // chunks that queue themselves again; a small group is handled at once (TransportNamesStamp `sync`)
                ProcessImportGroupAnswer::class => 'imports',
                // One answer for a whole pile of an import's puzzles too large for a request ("Keep them just for me",
                // docs/features/data-import/guided-flow.md §6.3): a chunk a turn, the job sending itself again
                AnswerImportPuzzlePile::class => 'imports',
                // A pairing of an unlisted puzzle with a catalogue puzzle, and its Undo - the same worker, in turns
                ProcessUnlistedPairing::class => 'imports',
                // The analytics studio's round-wide time predictions (docs/features/competitions-management/
                // analytics-studio.md R28): seconds of reads per round - on their own queue and consumer, never in
                // front of a player's import (`imports`) or the sign-in e-mails (`async`); turns of at most
                // WarmAnalyticsStudioPredictionsHandler::SECONDS_PER_TURN (8 s) that queue themselves again
                WarmAnalyticsStudioPredictions::class => 'analytics_studio',
                // "Your import is done" - never in the worker's turn
                SendImportAddedEmail::class => 'async',
                // Events that must run synchronously for immediate UI updates (Turbo Streams)
                'SpeedPuzzling\Web\Events\PuzzlesBorrowed' => 'sync',
                'SpeedPuzzling\Web\Events\PuzzlesAddedToCollection' => 'sync',
                'SpeedPuzzling\Web\Events\LendingTransfersCompleted' => 'sync',
                // Events that must run synchronously for statistics recalculation
                'SpeedPuzzling\Web\Events\PuzzleSolved' => 'sync',
                'SpeedPuzzling\Web\Events\PuzzleSolvingTimeModified' => 'sync',
                'SpeedPuzzling\Web\Events\PuzzleSolvingTimeDeleted' => 'sync',
                'SpeedPuzzling\Web\Events\PuzzleSolvingTimeMovedToOtherPuzzle' => 'sync',
                // Events that must run synchronously for proper transaction ordering
                'SpeedPuzzling\Web\Events\PuzzleMergeApproved' => 'sync',
                'SpeedPuzzling\Web\Events\PuzzleMergeReverted' => 'sync',
                // Reconciles solving times to rounds on postFlush, inside the transaction that changed the rounds
                'SpeedPuzzling\Web\Events\CompetitionRoundsChanged' => 'sync',
                // Re-matches series picks to the series' editions on postFlush, in the same transaction
                // (docs/features/events-page/high-frequency-series.md)
                'SpeedPuzzling\Web\Events\SeriesEditionsChanged' => 'sync',
                // Which phone changed a stopwatch only the request knows (TellPhonesOfStopwatchChange); the rest is queued
                'SpeedPuzzling\Web\Events\StopwatchChanged' => 'sync',
                'SpeedPuzzling\Web\Events\StopwatchDeleted' => 'sync',
                // Only puts the look at the round's card in the queue (LookAtRoundCardOnStopwatchChange)
                'SpeedPuzzling\Web\Events\RoundStopwatchChanged' => 'sync',
                // All other events can run asynchronously
                'SpeedPuzzling\Web\Events\*' => 'async',
            ],
        ],
    ],
]);
