<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use SpeedPuzzling\Web\Entity\Badge;
use SpeedPuzzling\Web\Entity\ChatMessage;
use SpeedPuzzling\Web\Entity\Collection;
use SpeedPuzzling\Web\Entity\CollectionItem;
use SpeedPuzzling\Web\Entity\CollectionLibrarian;
use SpeedPuzzling\Web\Entity\CollectionViewer;
use SpeedPuzzling\Web\Entity\CopyPhoto;
use SpeedPuzzling\Web\Entity\Competition;
use SpeedPuzzling\Web\Entity\CompetitionSeries;
use SpeedPuzzling\Web\Entity\Organization;
use SpeedPuzzling\Web\Entity\ComparisonSubject;
use SpeedPuzzling\Web\Entity\Conversation;
use SpeedPuzzling\Web\Entity\ContentReport;
use SpeedPuzzling\Web\Entity\ConversationReport;
use SpeedPuzzling\Web\Entity\CustomField;
use SpeedPuzzling\Web\Entity\EventCollectionEntry;
use SpeedPuzzling\Web\Entity\EventCollectionPerson;
use SpeedPuzzling\Web\Entity\EventPhoto;
use SpeedPuzzling\Web\Entity\Gallery;
use SpeedPuzzling\Web\Entity\GalleryViewer;
use SpeedPuzzling\Web\Entity\DigestEmailLog;
use SpeedPuzzling\Web\Entity\DismissedHint;
use SpeedPuzzling\Web\Entity\MonthRecapCard;
use SpeedPuzzling\Web\Entity\FeatureRequest;
use SpeedPuzzling\Web\Entity\FeatureRequestComment;
use SpeedPuzzling\Web\Entity\PuzzleQaEntry;
use SpeedPuzzling\Web\Message\SignalAdvanceRunMoved;
use SpeedPuzzling\Web\Value\PuzzleQaKind;
use SpeedPuzzling\Web\Entity\FeatureRequestCommentReport;
use SpeedPuzzling\Web\Entity\FeatureRequestVote;
use SpeedPuzzling\Web\Entity\DataImport;
use SpeedPuzzling\Web\Entity\Membership;
use SpeedPuzzling\Web\Entity\ModerationAction;
use SpeedPuzzling\Web\Entity\Notification;
use SpeedPuzzling\Web\Entity\OAuth2\OAuth2ClientRequest;
use SpeedPuzzling\Web\Entity\Player;
use SpeedPuzzling\Web\Entity\PreviouslyOwnedPuzzle;
use SpeedPuzzling\Web\Entity\PuzzleSolvingTime;
use SpeedPuzzling\Web\Entity\SellSwapListItem;
use SpeedPuzzling\Web\Entity\SoldSwappedItem;
use SpeedPuzzling\Web\Entity\SolvingTimeCustomValues;
use SpeedPuzzling\Web\Entity\Stopwatch;
use SpeedPuzzling\Web\Entity\TransactionRating;
use SpeedPuzzling\Web\Entity\PrivateProfileViewer;
use SpeedPuzzling\Web\Entity\UserBlock;
use SpeedPuzzling\Web\Entity\WishListItem;
use SpeedPuzzling\Web\Entity\XpEntry;
use SpeedPuzzling\Web\Entity\XpSolveTier;
use SpeedPuzzling\Web\Exceptions\PlayerNotFound;
use SpeedPuzzling\Web\Message\DeletePlayer;
use SpeedPuzzling\Web\Message\DeletePlayerStoredFiles;
use SpeedPuzzling\Web\Message\RemoveNewsletterSubscriberFromListmonk;
use SpeedPuzzling\Web\Repository\EventPhotoRepository;
use SpeedPuzzling\Web\Repository\OnlineAdvanceRequestRepository;
use SpeedPuzzling\Web\Repository\OnlineAdvanceRunRepository;
use SpeedPuzzling\Web\Repository\OnlineMessageRepository;
use SpeedPuzzling\Web\Repository\OnlineMessageReportRepository;
use SpeedPuzzling\Web\Repository\RoundUnofficialResultRepository;
use SpeedPuzzling\Web\Repository\OnlineCheckInRequestRepository;
use SpeedPuzzling\Web\Repository\NewsletterSubscriberRepository;
use SpeedPuzzling\Web\Repository\PlayerRepository;
use SpeedPuzzling\Web\Repository\SolvingTimeGraveyardRepository;
use SpeedPuzzling\Web\Repository\StoreSubscriptionRepository;
use SpeedPuzzling\Web\Services\StoreBilling\Google\GooglePlayDeveloperApi;
use SpeedPuzzling\Web\Exceptions\StoreApiUnavailable;
use SpeedPuzzling\Web\Value\StoreKind;
use SpeedPuzzling\Web\Value\UnofficialResultSource;
use SpeedPuzzling\Web\Repository\UserAccountRepository;
use SpeedPuzzling\Web\Repository\OauthIdentityRepository;
use SpeedPuzzling\Web\Message\RevokeAppleSignInTokens;
use SpeedPuzzling\Web\Value\OauthProvider;
use SpeedPuzzling\Web\Services\PlayerAccountEmail;
use SpeedPuzzling\Web\Services\EventResultsImport\EventResultSlotRelease;
use SpeedPuzzling\Web\Repository\ResultClaimLogRepository;
use SpeedPuzzling\Web\Repository\ResultMediaRepository;
use SpeedPuzzling\Web\Repository\HiddenResultRepository;
use SpeedPuzzling\Web\Services\RoundRegistrations;
use SpeedPuzzling\Web\Services\SecretPuzzleHides;
use SpeedPuzzling\Web\Services\WholeTeamNotifications;
use SpeedPuzzling\Web\Services\WholeTeams;
use SpeedPuzzling\Web\Services\SellSwap\SellerOffersLock;
use SpeedPuzzling\Web\Repository\CompetitionParticipantRepository;
use SpeedPuzzling\Web\Repository\ResultPhotoRepository;
use SpeedPuzzling\Web\Services\ParticipantLinking\ParticipantLinksOfDeletedAccount;
use SpeedPuzzling\Web\Services\PuzzleChess\PuzzleChessPeople;
use SpeedPuzzling\Web\Services\PuzzlingTeamMemberConversion;
use SpeedPuzzling\Web\Value\EventResultsImport\ResultClaimAction;
use SpeedPuzzling\Web\Value\SolvingTimeSource;
use SpeedPuzzling\Web\Value\Puzzler;
use SpeedPuzzling\Web\Value\PuzzlersGroup;
use Stripe\Exception\ApiErrorException;
use Stripe\StripeClient;
use SpeedPuzzling\Web\Message\DeleteOnlineMediaOfParticipant;
use SpeedPuzzling\Web\Query\GetParticipantOnlineMedia;
use SpeedPuzzling\Web\Services\OrganizationCollections\OrganizationCollectionHolders;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\DispatchAfterCurrentBusStamp;

#[AsMessageHandler]
final class DeletePlayerHandler
{
    /** `length: 200` of senderName, initiatorName, sellerName, authorName, reviewerName... */
    private const int KEPT_NAME_LENGTH = 200;

    public function __construct(
        private readonly SellerOffersLock $sellerOffersLock,
        private readonly EntityManagerInterface $entityManager,
        private readonly HiddenResultRepository $hiddenResultRepository,
        private readonly SecretPuzzleHides $secretPuzzleHides,
        private readonly ResultPhotoRepository $resultPhotoRepository,
        private readonly ResultMediaRepository $resultMediaRepository,
        private readonly PlayerRepository $playerRepository,
        private readonly StripeClient $stripeClient,
        private readonly LoggerInterface $logger,
        private readonly NewsletterSubscriberRepository $newsletterSubscriberRepository,
        private readonly MessageBusInterface $messageBus,
        private readonly UserAccountRepository $userAccountRepository,
        private readonly PuzzlingTeamMemberConversion $puzzlingTeamMemberConversion,
        private readonly PlayerAccountEmail $playerAccountEmail,
        private readonly SolvingTimeGraveyardRepository $solvingTimeGraveyardRepository,
        private readonly EventResultSlotRelease $eventResultSlotRelease,
        private readonly ResultClaimLogRepository $resultClaimLogRepository,
        private readonly ParticipantLinksOfDeletedAccount $participantLinksOfDeletedAccount,
        private readonly CompetitionParticipantRepository $participantRepository,
        private readonly RoundRegistrations $roundRegistrations,
        private readonly WholeTeams $wholeTeams,
        private readonly WholeTeamNotifications $wholeTeamNotifications,
        private readonly GetParticipantOnlineMedia $getParticipantOnlineMedia,
        private readonly OnlineCheckInRequestRepository $onlineCheckInRequestRepository,
        private readonly OnlineMessageRepository $onlineMessageRepository,
        private readonly OnlineAdvanceRequestRepository $onlineAdvanceRequestRepository,
        private readonly OnlineAdvanceRunRepository $onlineAdvanceRunRepository,
        private readonly OnlineMessageReportRepository $onlineMessageReportRepository,
        private readonly RoundUnofficialResultRepository $roundUnofficialResultRepository,
        private readonly StoreSubscriptionRepository $storeSubscriptionRepository,
        private readonly ClockInterface $clock,
        private readonly GooglePlayDeveloperApi $googlePlayDeveloperApi,
        private readonly OauthIdentityRepository $oauthIdentityRepository,
        private readonly EventPhotoRepository $eventPhotoRepository,
        private readonly OrganizationCollectionHolders $organizationCollectionHolders,
        private readonly PuzzleChessPeople $puzzleChessPeople,
    ) {
    }

    /**
     * @return list<string>
     */
    private function dataImportFiles(Player $player): array
    {
        /** @var list<string> $keys */
        $keys = $this->entityManager->createQueryBuilder()
            ->select('i.fileKey')
            ->from(DataImport::class, 'i')
            ->where('i.player = :player')
            ->andWhere('i.fileKey IS NOT NULL')
            ->setParameter('player', $player)
            ->getQuery()
            ->getSingleColumnResult();

        return $keys;
    }

    /**
     * @throws PlayerNotFound
     */
    public function __invoke(DeletePlayer $message): void
    {
        $this->sellerOffersLock->lock([$message->playerId]);

        $player = $this->playerRepository->get($message->playerId);
        $playerId = $player->id->toString();
        // What stays of them elsewhere keeps the name as plain text, in columns shorter than the name's own
        $playerName = mb_substr($player->name ?? $player->code, 0, self::KEPT_NAME_LENGTH);
        // Read before anything is removed - the rows holding the paths go with the player
        $storedFiles = $player->avatar !== null ? [$player->avatar] : [];

        // Their spreadsheets waiting in object storage - the imports themselves go with the player (foreign key), and
        // so do the puzzles of those spreadsheets that are not in the catalogue, with their results, marks and pairings
        // (docs/features/data-import/unlisted-puzzles.md - every one of those tables cascades with the player)
        $storedFiles = [...$storedFiles, ...$this->dataImportFiles($player)];

        $this->cancelStripeSubscription($playerId);

        // The others keep the games of puzzle chess they played together (docs/features/puzzle-chess.md "Who goes")
        $this->puzzleChessPeople->accountIsGoing($player);

        // First: nothing below then meets a row of theirs
        $this->deleteCustomFields($playerId);

        // Their waiting hidden results go with the account (foreign key): a new puzzle one of them keeps secret stays
        // secret to its date, never stuck in the far future (docs/features/hidden-results.md §18)
        foreach ($this->hiddenResultRepository->trackedBy($playerId) as $hiddenResult) {
            $hiddenResult->letGoOfPuzzleSecrecy($this->secretPuzzleHides->rowsOf($hiddenResult->puzzle) !== []);
        }

        $storedFiles = [...$storedFiles, ...$this->handlePuzzleSolvingTimes($player, $playerName)];
        // The claim log of imported event results keeps ids, actions and times, never a deleted account's name
        foreach ($this->resultClaimLogRepository->findOfPlayer($player->id) as $claimLog) {
            $claimLog->eraseNameOfDeletedAccount();
        }
        // Erasure: their times go without a grave, and the graves + tombstones of times deleted earlier go too
        // (docs/features/api/solving-time-sync.md)
        $this->solvingTimeGraveyardRepository->eraseOfPlayer($playerId);
        // Same anonymisation for the pairs/teams the times belong to - the member row would block the delete otherwise
        $this->puzzlingTeamMemberConversion->playerToGuest($playerId, $playerName);
        $this->scrubFavoritePlayers($playerId);
        $this->clearEstimatesForPeopleWith($playerId);
        // An organization's collection they hold stays the club's: another team member holds it from now on
        // (docs/features/collections/organization-collections.md O15) - before their collections go below
        $this->organizationCollectionHolders->beforeAccountDeleted($player);
        // Their collections go below in one statement - the managed player must not keep pointing at one
        $player->changeDefaultCollection(null);
        $this->deletePlayerOwnedRows($playerId);
        $this->deleteUserBlocks($playerId);
        $this->deletePrivateProfileViewers($playerId);
        $this->deleteCollectionViewers($playerId);
        $this->deleteCollectionLibrarians($playerId);
        $this->deleteGalleries($playerId);
        $this->deleteFromEventCollections($playerId);
        $storedFiles = [...$storedFiles, ...$this->deleteCommunityEventPhotos($playerId)];
        $this->deleteComparisonSubjects($playerId);
        $this->erasePuzzleQa($player);
        $this->anonymizeConversations($player, $playerName);
        $this->anonymizeChatMessages($player, $playerName);
        $this->anonymizeFeatureRequests($player, $playerName);
        $this->anonymizeFeatureRequestComments($player, $playerName);
        $this->anonymizeFeatureRequestVotes($playerId);
        $this->anonymizeReportsAndModeration($playerId);
        $this->anonymizeSoldSwappedItems($player, $playerName);
        $this->anonymizeTransactionRatings($player, $playerName);
        $this->anonymizeCompetitionSeries($playerId);
        // Their competition rows let go of the account (participant-linking.md §11) - before player_id is gone
        // The online venue's check-ins keep no name of the account - while it is still known which ones are theirs
        foreach ($this->onlineCheckInRequestRepository->namingPlayer($playerId) as $checkIn) {
            $checkIn->eraseNamesOfDeletedAccount($player, $this->clock->now());
        }

        // Every entry of theirs - read while the rows still name the account: the time-lapse pictures of the entries that
        // stay go too (venue.md §5, below)
        $participantIds = $this->getParticipantOnlineMedia->participantIdsOfPlayer($playerId);

        // Solving in advance (venue-parts.md §7): the names they asked with, their notes, and every run of their own that is
        // not official yet - its pictures go with DeleteOnlineMediaOfParticipant below
        foreach ($this->onlineAdvanceRequestRepository->ofPlayer($playerId) as $advanceRequest) {
            $this->onlineAdvanceRequestRepository->delete($advanceRequest);
        }

        foreach ($this->onlineAdvanceRunRepository->ofParticipants($participantIds) as $advanceRun) {
            $advanceRun->forgetDeletedAccount($advanceRun->onlineEntry->entry->team === null, $this->clock->now());
            $this->messageBus->dispatch(new SignalAdvanceRunMoved($advanceRun->id->toString()), [new DispatchAfterCurrentBusStamp()]);
        }

        // What they wrote to the hosts of an online round and in its lounge goes with them (venue-parts.md §2, §4) - the
        // rows whose entries stay would otherwise keep their words; a host's message keeps no author (SET NULL). Their
        // reports of others' lounge messages go too (a report keeps a copy of the text, not of the reporter)
        foreach ($this->onlineMessageReportRepository->ofReporters($participantIds) as $report) {
            $this->onlineMessageReportRepository->delete($report);
        }

        foreach ($this->onlineMessageRepository->toHostsOfParticipants($participantIds) as $onlineMessage) {
            $this->onlineMessageRepository->delete($onlineMessage);
        }

        // Unofficial results (venue-parts.md §5): what they sent themselves goes with them, its photo after the commit; a
        // host's row about them stays with the names the host gave it, without the account
        foreach ($this->roundUnofficialResultRepository->ofPlayer($playerId) as $unofficialResult) {
            if ($unofficialResult->source === UnofficialResultSource::Sent) {
                if ($unofficialResult->photoPath !== null) {
                    $storedFiles[] = $unofficialResult->photoPath;
                }

                $this->roundUnofficialResultRepository->delete($unofficialResult);
            } else {
                $unofficialResult->forgetPlayer();
            }
        }

        // Rounds they chose themselves on a name of an organiser's list go with them - while the rows still say who they are
        $participants = $this->participantRepository->choosingTheirRounds($player);

        // Before anything of theirs ends, or the teams they look after would go on with somebody who is told nothing
        foreach ($participants as $participant) {
            foreach ($this->wholeTeams->nextCaptainsWithout($participant) as [$team, $next]) {
                $this->roundRegistrations->handTeamOver($team, $next);

                if ($this->wholeTeams->isAhead($team->round)) {
                    $this->wholeTeamNotifications->handedOver($team, $participant, $next, isAccountGoing: true);
                }
            }
        }

        $this->roundRegistrations->releaseOwnChoicesOf($participants);
        $this->entityManager->flush();
        $withTheirName = $this->roundRegistrations->accountIsGoing($player);
        $this->entityManager->flush();
        $erasedParticipantIds = $this->participantLinksOfDeletedAccount->release($playerId, $withTheirName);
        $this->anonymizeBulkSimpleFks($playerId);
        // The address lives on the account row, which goes below - read it while it is still there
        $email = $this->playerAccountEmail->ofPlayer($player);
        $this->hashEmailAuditLog($email);
        $this->cleanupNewsletter($email);

        // In-app store subscriptions outlive the account (H §17): the ledger rows stay for the store's later
        // notifications and support, without a person behind them. Apple's billing cannot be stopped by us.
        foreach ($this->storeSubscriptionRepository->findOfPlayer($playerId) as $storeSubscription) {
            if ($storeSubscription->store === StoreKind::GooglePlay && $storeSubscription->state->isAliveSource()) {
                $this->cancelGooglePlaySubscription($playerId, $storeSubscription->storeKey, $storeSubscription->id->toString());
            }

            $storeSubscription->detachDeletedPlayer($this->clock->now());
        }

        $membership = $this->entityManager->getRepository(Membership::class)->findOneBy(['player' => $player]);

        if ($membership !== null) {
            $this->entityManager->remove($membership);
        }

        $appleRefreshTokens = $this->deleteUserAccount($player);
        $this->entityManager->remove($player);

        // WP15: Sign in with Apple's tokens are revoked at Apple once the deletion has committed (best effort, never
        // blocking it - identities whose last Apple sign-in predates storing the token have nothing to revoke)
        if ($appleRefreshTokens !== []) {
            $this->messageBus->dispatch(
                new RevokeAppleSignInTokens($playerId, $appleRefreshTokens),
                [new DispatchAfterCurrentBusStamp()],
            );
        }

        // The online-competition evidence photos of the self-added entries just emptied (participant-linking.md §11):
        // nobody can find them by the player any more. After the commit, never in the deletion's way - the handler
        // never throws for object storage, and what it cannot delete goes with the retention prune
        foreach ($erasedParticipantIds as $participantId) {
            $this->messageBus->dispatch(
                new DeleteOnlineMediaOfParticipant($participantId),
                [new DispatchAfterCurrentBusStamp()],
            );
        }

        // The entries that stay (the organiser's, official results) keep their evidence until its retention, but not the
        // person's time-lapse pictures (venue.md §5: their own consent, which goes with the account) - an entry without
        // any asks no store
        foreach (array_diff($participantIds, $erasedParticipantIds) as $participantId) {
            $this->messageBus->dispatch(
                new DeleteOnlineMediaOfParticipant($participantId, timelapseOnly: true, withAdvance: true),
                [new DispatchAfterCurrentBusStamp()],
            );
        }

        // Files go only once the deletion has committed (the stamp holds the message until the
        // outermost dispatch - ConfirmAccountDeletion included - has finished, and drops it on a
        // rollback); async, so object storage is never in the way of the deletion itself
        $this->messageBus->dispatch(
            new DeletePlayerStoredFiles($playerId, $storedFiles),
            [new DispatchAfterCurrentBusStamp()],
        );

        $this->logger->info('Player deleted via GDPR request', [
            'player_id' => $playerId,
        ]);
    }

    /**
     * Google lets us stop the renewals (H §17: DEVELOPER_REQUESTED_STOP_PAYMENTS, no refund) - Apple does not.
     */
    private function cancelGooglePlaySubscription(string $playerId, string $purchaseToken, string $storeSubscriptionId): void
    {
        try {
            $this->googlePlayDeveloperApi->cancel($purchaseToken);
        } catch (StoreApiUnavailable $e) {
            $this->logger->warning('Failed to cancel the Google Play subscription during player deletion', [
                'player_id' => $playerId,
                'store_subscription_id' => $storeSubscriptionId,
                'exception' => $e,
            ]);
        }
    }

    private function cancelStripeSubscription(string $playerId): void
    {
        /** @var null|Membership $membership */
        $membership = $this->entityManager->getRepository(Membership::class)->findOneBy(['player' => $playerId]);

        if ($membership === null || $membership->stripeSubscriptionId === null) {
            return;
        }

        try {
            $this->stripeClient->subscriptions->cancel($membership->stripeSubscriptionId);
        } catch (ApiErrorException $e) {
            $this->logger->warning('Failed to cancel Stripe subscription during player deletion', [
                'player_id' => $playerId,
                'stripe_subscription_id' => $membership->stripeSubscriptionId,
                'exception' => $e,
            ]);
        }
    }

    /**
     * @return list<string> photos of the removed times - they go with the times
     */
    private function handlePuzzleSolvingTimes(Player $player, string $playerName): array
    {
        $playerId = $player->id->toString();
        $removedPhotos = [];

        // An imported event result is the event's: the player's spot goes back to it, the result stays
        // (docs/features/event-results-import/README.md "Gates") - first, so the loops below never see the player in it
        foreach ($this->importedResultsOf($playerId) as $time) {
            // A relay team's results are released together (solo-and-relays.md §2) - the other one is done already
            if (in_array($playerId, $time->memberPlayerIds(), true) === false) {
                continue;
            }

            $this->eventResultSlotRelease->release($time, $player, ResultClaimAction::AccountDeleted, by: null);
        }

        $ownedTimes = $this->entityManager->getRepository(PuzzleSolvingTime::class)->findBy(['player' => $player]);

        foreach ($ownedTimes as $time) {
            if ($time->isImportedFromEvent()) {
                continue;
            }

            $newOwner = $time->team === null ? null : $this->findNewOwner($time->team, $playerId);

            if ($time->team === null || $newOwner === null) {
                if ($time->finishedPuzzlePhoto !== null) {
                    $removedPhotos[] = $time->finishedPuzzlePhoto;
                }

                // Not PuzzleSolvingTimeRepository::delete() on purpose: an erased account leaves no grave
                $this->entityManager->remove($time);
                continue;
            }

            $newPuzzlers = $this->anonymizePuzzlerInGroup($time->team, $playerId, $playerName);
            $time->transferOwnership($newOwner, new PuzzlersGroup($time->team->teamId, $newPuzzlers));

            // Photos 2-5 stay with the result like its cover - without the deleted player's device summary
            foreach ($this->resultPhotoRepository->ofSolvingTime($time) as $resultPhoto) {
                $resultPhoto->forgetUploadMetadata();
            }

            // "Show to others" was the deleted player's choice: private until the new owner decides
            $this->resultMediaRepository->ofSolvingTime($time)?->hideAfterOwnershipTransfer($this->clock->now());
        }

        $teamMemberTimes = $this->findTimesWherePlayerIsTeamMember($playerId);

        foreach ($teamMemberTimes as $time) {
            if ($time->team === null || $time->isImportedFromEvent()) {
                continue;
            }

            $newPuzzlers = $this->anonymizePuzzlerInGroup($time->team, $playerId, $playerName);
            $time->replaceTeam(new PuzzlersGroup($time->team->teamId, $newPuzzlers));
        }

        return $removedPhotos;
    }

    /**
     * @return array<PuzzleSolvingTime>
     */
    private function importedResultsOf(string $playerId): array
    {
        $ids = $this->entityManager->getConnection()
            ->executeQuery(
                // A spot in a pair/team, or a single person's result the player claimed (solo-and-relays.md §1) - never
                // left with a deleted player
                'SELECT pst.id FROM puzzle_solving_time pst
                    WHERE pst.created_via = :source
                        AND (
                            pst.player_id = :playerId
                            OR EXISTS (SELECT 1 FROM puzzling_team_member member WHERE member.team_id = pst.puzzling_team_id AND member.player_id = :playerId)
                        )',
                ['playerId' => $playerId, 'source' => SolvingTimeSource::EventImport->value],
            )
            ->fetchFirstColumn();

        if (count($ids) === 0) {
            return [];
        }

        return $this->entityManager->getRepository(PuzzleSolvingTime::class)->findBy(['id' => $ids]);
    }

    /**
     * @return array<PuzzleSolvingTime>
     */
    private function findTimesWherePlayerIsTeamMember(string $playerId): array
    {
        $sql = "SELECT id FROM puzzle_solving_time
                WHERE team::jsonb -> 'puzzlers' @> :needle::jsonb
                AND player_id != :playerId";
        $needle = json_encode([['player_id' => $playerId]]);

        $ids = $this->entityManager->getConnection()
            ->executeQuery($sql, ['needle' => $needle, 'playerId' => $playerId])
            ->fetchFirstColumn();

        if (count($ids) === 0) {
            return [];
        }

        return $this->entityManager->getRepository(PuzzleSolvingTime::class)->findBy(['id' => $ids]);
    }

    private function findNewOwner(PuzzlersGroup $team, string $deletedPlayerId): null|Player
    {
        foreach ($team->puzzlers as $puzzler) {
            if ($puzzler->playerId !== null && $puzzler->playerId !== $deletedPlayerId) {
                $candidate = $this->entityManager->find(Player::class, $puzzler->playerId);

                if ($candidate !== null) {
                    return $candidate;
                }
            }
        }

        return null;
    }

    /**
     * @return non-empty-array<Puzzler>
     */
    private function anonymizePuzzlerInGroup(PuzzlersGroup $team, string $deletedPlayerId, string $deletedPlayerName): array
    {
        $puzzlers = [];

        foreach ($team->puzzlers as $puzzler) {
            if ($puzzler->playerId === $deletedPlayerId) {
                $puzzlers[] = new Puzzler(
                    playerId: null,
                    playerName: $deletedPlayerName,
                    playerCode: null,
                    playerCountry: null,
                    isPrivate: false,
                );
                continue;
            }

            $puzzlers[] = $puzzler;
        }

        return $puzzlers;
    }

    private function scrubFavoritePlayers(string $playerId): void
    {
        $this->entityManager->getConnection()->executeStatement(
            "UPDATE player SET favorite_players = (
                SELECT COALESCE(json_agg(elem), '[]'::json)
                FROM json_array_elements_text(favorite_players) elem
                WHERE elem <> :playerId
            ) WHERE favorite_players::jsonb @> :needle::jsonb",
            [
                'playerId' => $playerId,
                'needle' => json_encode([$playerId]),
            ],
        );
    }

    /**
     * "Estimates for" people who have not solved together (EstimatesLineUpPeople): without one of them the whole choice goes -
     * a team of three never becomes a pair nobody chose. One bulk statement: nobody's row is loaded for it.
     */
    private function clearEstimatesForPeopleWith(string $playerId): void
    {
        $this->entityManager->getConnection()->executeStatement(
            "UPDATE player SET estimates_line_up_people = NULL WHERE estimates_line_up_people -> 'player_ids' @> CAST(:needle AS jsonb)",
            ['needle' => json_encode([strtolower($playerId)])],
        );
    }

    private function deletePlayerOwnedRows(string $playerId): void
    {
        $em = $this->entityManager;

        $em->createQuery('DELETE FROM ' . Stopwatch::class . ' s WHERE s.player = :p')->setParameter('p', $playerId)->execute();
        $em->createQuery('DELETE FROM ' . Notification::class . ' n WHERE n.player = :p')->setParameter('p', $playerId)->execute();
        $em->createQuery('DELETE FROM ' . DismissedHint::class . ' d WHERE d.player = :p')->setParameter('p', $playerId)->execute();
        $em->createQuery('DELETE FROM ' . MonthRecapCard::class . ' c WHERE c.player = :p')->setParameter('p', $playerId)->execute();
        $em->createQuery('DELETE FROM ' . DigestEmailLog::class . ' d WHERE d.player = :p')->setParameter('p', $playerId)->execute();
        $em->createQuery('DELETE FROM ' . WishListItem::class . ' w WHERE w.player = :p')->setParameter('p', $playerId)->execute();
        $em->createQuery('DELETE FROM ' . SellSwapListItem::class . ' s WHERE s.player = :p')->setParameter('p', $playerId)->execute();
        $em->createQuery('DELETE FROM ' . OAuth2ClientRequest::class . ' o WHERE o.player = :p')->setParameter('p', $playerId)->execute();

        // The photos of their copies and their "Previously owned" entries (docs/features/collections/home-collection/) -
        // both cascade with the player too; the objects under private/copies/<id>/ go after the commit
        // (DeletePlayerStoredFilesHandler)
        $em->createQuery('DELETE FROM ' . CopyPhoto::class . ' cp WHERE cp.player = :p')->setParameter('p', $playerId)->execute();
        $em->createQuery('DELETE FROM ' . PreviouslyOwnedPuzzle::class . ' po WHERE po.player = :p')->setParameter('p', $playerId)->execute();
        $em->createQuery('DELETE FROM ' . CollectionItem::class . ' ci WHERE ci.player = :p')->setParameter('p', $playerId)->execute();
        // What they added to other people's collections stays there - CollectionItem::$addedBySomeoneElse still says it was not the owner
        $em->createQuery('UPDATE ' . CollectionItem::class . ' ci SET ci.addedBy = NULL WHERE ci.addedBy = :p')->setParameter('p', $playerId)->execute();
        $em->createQuery('DELETE FROM ' . Collection::class . ' c WHERE c.player = :p')->setParameter('p', $playerId)->execute();
        $em->createQuery('DELETE FROM ' . Badge::class . ' b WHERE b.player = :p')->setParameter('p', $playerId)->execute();
        // xp_entry and xp_solve_tier reference players via a plain uuid column (no FK) — clean up explicitly.
        $em->createQuery('DELETE FROM ' . XpEntry::class . ' x WHERE x.playerId = :p')->setParameter('p', $playerId)->execute();
        $em->createQuery('DELETE FROM ' . XpSolveTier::class . ' x WHERE x.playerId = :p')->setParameter('p', $playerId)->execute();
    }

    /**
     * The player's own fields and their values on every result - their own results and the pairs'/teams' results they
     * are on, which stay for the others (docs/features/custom-fields.md). Deleted here although both foreign keys
     * cascade: the purge does not rely on the schema, and as bulk statements - the rows are never loaded one by one.
     */
    private function deleteCustomFields(string $playerId): void
    {
        $this->entityManager->createQuery(
            'DELETE FROM ' . SolvingTimeCustomValues::class . ' v WHERE v.player = :p',
        )->setParameter('p', $playerId)->execute();

        $this->entityManager->createQuery(
            'DELETE FROM ' . CustomField::class . ' f WHERE f.player = :p',
        )->setParameter('p', $playerId)->execute();
    }

    /**
     * Puzzle Q&A (docs/features/home-feed/phase-5-puzzle-qa.md "Account deletion"): their answers and tips go at once
     * (with their Helpful marks, routing rows and notifications - cascades); their questions are erased - deleted
     * outright, unless somebody else's live answer hangs on one: then it stays as an empty tombstone (no author, no
     * text), so those answers keep their place under "Question deleted". The foreign key is SET NULL, so a forgotten
     * step could never block a deletion - this step is what erases the text.
     */
    private function erasePuzzleQa(Player $player): void
    {
        $this->entityManager->createQuery(
            'DELETE FROM ' . PuzzleQaEntry::class . " e WHERE e.player = :p AND e.kind IN ('answer', 'tip')",
        )->setParameter('p', $player->id->toString())->execute();

        $now = $this->clock->now();

        foreach ($this->entityManager->getRepository(PuzzleQaEntry::class)->findBy(['player' => $player, 'kind' => PuzzleQaKind::Question]) as $question) {
            $othersAnswered = $this->entityManager->getConnection()->executeQuery(
                'SELECT 1 FROM puzzle_qa_entry WHERE question_id = :questionId AND deleted_at IS NULL AND player_id IS DISTINCT FROM :playerId LIMIT 1',
                ['questionId' => $question->id->toString(), 'playerId' => $player->id->toString()],
            )->fetchOne() !== false;

            if ($othersAnswered) {
                $question->eraseForDeletedAccount($now);
            } else {
                $this->entityManager->remove($question);
            }
        }
    }

    private function deleteUserBlocks(string $playerId): void
    {
        $this->entityManager->createQuery(
            'DELETE FROM ' . UserBlock::class . ' ub WHERE ub.blocker = :p OR ub.blocked = :p',
        )->setParameter('p', $playerId)->execute();
    }

    /**
     * The players their collections are shared with, and the player as somebody else's chosen viewer
     * (docs/features/collections/home-collection/README.md "Sharing with chosen people"). Deleted here although every
     * foreign key cascades, like the allow list below.
     */
    private function deleteCollectionViewers(string $playerId): void
    {
        $this->entityManager->createQuery(
            'DELETE FROM ' . CollectionViewer::class . ' cv WHERE cv.owner = :p OR cv.viewer = :p',
        )->setParameter('p', $playerId)->execute();
    }

    /**
     * The organizations' collections they look after (docs/features/collections/organization-collections.md O23) - the
     * collection stays. Deleted here although the foreign key cascades, like the collection viewers above.
     */
    private function deleteCollectionLibrarians(string $playerId): void
    {
        $this->entityManager->createQuery(
            'DELETE FROM ' . CollectionLibrarian::class . ' cl WHERE cl.player = :p',
        )->setParameter('p', $playerId)->execute();
    }

    /**
     * What they bring to events and where they are among the chosen people (docs/features/collections/event-collections.md).
     * Deleted here although every foreign key cascades, like the collection viewers above. The collection itself is the
     * event's and stays, also when they turned it on.
     */
    private function deleteFromEventCollections(string $playerId): void
    {
        foreach ([EventCollectionEntry::class, EventCollectionPerson::class] as $entity) {
            $this->entityManager->createQuery("DELETE FROM {$entity} row WHERE row.player = :p")
                ->setParameter('p', $playerId)
                ->execute();
        }
    }

    /**
     * Their galleries with their items, the people they chose for them, and the player as somebody else's chosen
     * viewer (docs/features/galleries.md §4.7). Deleted here although every foreign key cascades, like the collection
     * viewers above. The photos are the results', which have their own rules (handlePuzzleSolvingTimes()).
     */
    private function deleteGalleries(string $playerId): void
    {
        $this->entityManager->createQuery(
            'DELETE FROM ' . GalleryViewer::class . ' gv WHERE gv.owner = :p OR gv.viewer = :p',
        )->setParameter('p', $playerId)->execute();

        $this->entityManager->createQuery(
            'DELETE FROM ' . Gallery::class . ' g WHERE g.owner = :p',
        )->setParameter('p', $playerId)->execute();
    }

    /**
     * Their Community uploads to events go with them; their paths are read first, so the objects go after the commit
     * (DeletePlayerStoredFiles - its own sweep covers only players/<id>/). The Official photos they uploaded for an
     * event's team stay the event's, without them (the foreign key sets null), and so do the hides they made.
     *
     * @return list<string>
     */
    private function deleteCommunityEventPhotos(string $playerId): array
    {
        $paths = $this->eventPhotoRepository->communityPathsOf($playerId);

        $this->entityManager->createQuery(
            'DELETE FROM ' . EventPhoto::class . ' ep WHERE ep.communityUploader = :p',
        )->setParameter('p', $playerId)->execute();

        return $paths;
    }

    private function deletePrivateProfileViewers(string $playerId): void
    {
        $this->entityManager->createQuery(
            'DELETE FROM ' . PrivateProfileViewer::class . ' ppv WHERE ppv.owner = :p OR ppv.viewer = :p',
        )->setParameter('p', $playerId)->execute();
    }

    /**
     * The player's own comparison line-ups, and the player as somebody else's subject. Their pairs/teams stay in
     * other line-ups: the team lives on with the player as a guest (PuzzlingTeamMemberConversion::playerToGuest()).
     * Deleted here although both FKs cascade, like the blocks and allow-list rows above: the purge does not rely on
     * the schema, and as one bulk statement - the rows are never loaded one by one.
     */
    private function deleteComparisonSubjects(string $playerId): void
    {
        $this->entityManager->createQuery(
            'DELETE FROM ' . ComparisonSubject::class . ' cs WHERE cs.player = :p OR cs.subjectPlayer = :p',
        )->setParameter('p', $playerId)->execute();
    }

    private function anonymizeConversations(Player $player, string $playerName): void
    {
        $asInitiator = $this->entityManager->getRepository(Conversation::class)->findBy(['initiator' => $player]);

        foreach ($asInitiator as $conversation) {
            $conversation->anonymizeInitiator($playerName);
        }

        $asRecipient = $this->entityManager->getRepository(Conversation::class)->findBy(['recipient' => $player]);

        foreach ($asRecipient as $conversation) {
            $conversation->anonymizeRecipient($playerName);
        }
    }

    private function anonymizeChatMessages(Player $player, string $playerName): void
    {
        $messages = $this->entityManager->getRepository(ChatMessage::class)->findBy(['sender' => $player]);

        foreach ($messages as $message) {
            $message->anonymizeSender($playerName);
        }
    }

    private function anonymizeFeatureRequests(Player $player, string $playerName): void
    {
        $requests = $this->entityManager->getRepository(FeatureRequest::class)->findBy(['author' => $player]);

        foreach ($requests as $request) {
            $request->anonymizeAuthor($playerName);
        }
    }

    private function anonymizeFeatureRequestComments(Player $player, string $playerName): void
    {
        $comments = $this->entityManager->getRepository(FeatureRequestComment::class)->findBy(['author' => $player]);

        foreach ($comments as $comment) {
            $comment->anonymizeAuthor($playerName);
        }
    }

    private function anonymizeFeatureRequestVotes(string $playerId): void
    {
        $this->entityManager->createQuery(
            'UPDATE ' . FeatureRequestVote::class . ' v SET v.voter = NULL WHERE v.voter = :p',
        )->setParameter('p', $playerId)->execute();
    }

    private function anonymizeReportsAndModeration(string $playerId): void
    {
        $em = $this->entityManager;

        $em->createQuery('UPDATE ' . ConversationReport::class . ' r SET r.reporter = NULL WHERE r.reporter = :p')
            ->setParameter('p', $playerId)->execute();
        $em->createQuery('UPDATE ' . ConversationReport::class . ' r SET r.resolvedBy = NULL WHERE r.resolvedBy = :p')
            ->setParameter('p', $playerId)->execute();
        $em->createQuery('UPDATE ' . FeatureRequestCommentReport::class . ' r SET r.reporter = NULL WHERE r.reporter = :p')
            ->setParameter('p', $playerId)->execute();
        $em->createQuery('UPDATE ' . FeatureRequestCommentReport::class . ' r SET r.resolvedBy = NULL WHERE r.resolvedBy = :p')
            ->setParameter('p', $playerId)->execute();
        // "Report" on a profile, result or listing (docs/features/content-reports.md): reports ABOUT the player stay -
        // with their reason, details and content snapshot - so a reported player cannot wipe the record by leaving and
        // a returning offender is recognised (Jan 2026-12-02; legitimate interest, privacy policy draft section 18). Only
        // the link to the deleted account goes. The player's own reports lose their reporter the same way.
        $em->createQuery('UPDATE ' . ContentReport::class . ' r SET r.reportedPlayer = NULL WHERE r.reportedPlayer = :p')
            ->setParameter('p', $playerId)->execute();
        $em->createQuery('UPDATE ' . ContentReport::class . ' r SET r.reporter = NULL WHERE r.reporter = :p')
            ->setParameter('p', $playerId)->execute();
        $em->createQuery('UPDATE ' . ContentReport::class . ' r SET r.resolvedBy = NULL WHERE r.resolvedBy = :p')
            ->setParameter('p', $playerId)->execute();
        $em->createQuery('UPDATE ' . ModerationAction::class . ' m SET m.targetPlayer = NULL WHERE m.targetPlayer = :p')
            ->setParameter('p', $playerId)->execute();
        // The acting admin/moderator - the action stays on record without them (the FK is ON DELETE SET NULL too)
        $em->createQuery('UPDATE ' . ModerationAction::class . ' m SET m.admin = NULL WHERE m.admin = :p')
            ->setParameter('p', $playerId)->execute();
    }

    private function anonymizeSoldSwappedItems(Player $player, string $playerName): void
    {
        $sellerSide = $this->entityManager->getRepository(SoldSwappedItem::class)->findBy(['seller' => $player]);

        foreach ($sellerSide as $item) {
            $item->anonymizeSeller($playerName);
        }

        $buyerSide = $this->entityManager->getRepository(SoldSwappedItem::class)->findBy(['buyerPlayer' => $player]);

        foreach ($buyerSide as $item) {
            $item->anonymizeBuyer($playerName);
        }
    }

    private function anonymizeTransactionRatings(Player $player, string $playerName): void
    {
        $reviewerSide = $this->entityManager->getRepository(TransactionRating::class)->findBy(['reviewer' => $player]);

        foreach ($reviewerSide as $rating) {
            $rating->anonymizeReviewer($playerName);
        }

        $reviewedSide = $this->entityManager->getRepository(TransactionRating::class)->findBy(['reviewedPlayer' => $player]);

        foreach ($reviewedSide as $rating) {
            $rating->anonymizeReviewedPlayer($playerName);
        }
    }

    private function anonymizeCompetitionSeries(string $playerId): void
    {
        $em = $this->entityManager;

        $em->createQuery('UPDATE ' . CompetitionSeries::class . ' s SET s.addedByPlayer = NULL WHERE s.addedByPlayer = :p')
            ->setParameter('p', $playerId)->execute();
        $em->createQuery('UPDATE ' . CompetitionSeries::class . ' s SET s.approvedByPlayer = NULL WHERE s.approvedByPlayer = :p')
            ->setParameter('p', $playerId)->execute();
        $em->createQuery('UPDATE ' . CompetitionSeries::class . ' s SET s.rejectedByPlayer = NULL WHERE s.rejectedByPlayer = :p')
            ->setParameter('p', $playerId)->execute();

        $em->createQuery('UPDATE ' . Competition::class . ' c SET c.addedByPlayer = NULL WHERE c.addedByPlayer = :p')
            ->setParameter('p', $playerId)->execute();
        $em->createQuery('UPDATE ' . Competition::class . ' c SET c.approvedByPlayer = NULL WHERE c.approvedByPlayer = :p')
            ->setParameter('p', $playerId)->execute();
        $em->createQuery('UPDATE ' . Competition::class . ' c SET c.rejectedByPlayer = NULL WHERE c.rejectedByPlayer = :p')
            ->setParameter('p', $playerId)->execute();

        // An organization survives its creator (docs/features/organizations/README.md) - like a series
        $em->createQuery('UPDATE ' . Organization::class . ' o SET o.addedByPlayer = NULL WHERE o.addedByPlayer = :p')
            ->setParameter('p', $playerId)->execute();
        $em->createQuery('UPDATE ' . Organization::class . ' o SET o.approvedByPlayer = NULL WHERE o.approvedByPlayer = :p')
            ->setParameter('p', $playerId)->execute();
        $em->createQuery('UPDATE ' . Organization::class . ' o SET o.rejectedByPlayer = NULL WHERE o.rejectedByPlayer = :p')
            ->setParameter('p', $playerId)->execute();

        $conn = $em->getConnection();
        $conn->executeStatement('DELETE FROM competition_series_maintainer WHERE player_id = :p', ['p' => $playerId]);
        $conn->executeStatement('DELETE FROM competition_maintainer WHERE player_id = :p', ['p' => $playerId]);
        $conn->executeStatement('DELETE FROM organization_maintainer WHERE player_id = :p', ['p' => $playerId]);
    }

    private function anonymizeBulkSimpleFks(string $playerId): void
    {
        $conn = $this->entityManager->getConnection();

        $conn->executeStatement('UPDATE puzzle SET added_by_user_id = NULL WHERE added_by_user_id = :p', ['p' => $playerId]);
        $conn->executeStatement('UPDATE manufacturer SET added_by_user_id = NULL WHERE added_by_user_id = :p', ['p' => $playerId]);
        $conn->executeStatement('UPDATE wjpc_participant SET player_id = NULL WHERE player_id = :p', ['p' => $playerId]);
        $conn->executeStatement('UPDATE lent_puzzle SET owner_player_id = NULL WHERE owner_player_id = :p', ['p' => $playerId]);
        $conn->executeStatement('UPDATE lent_puzzle SET current_holder_player_id = NULL WHERE current_holder_player_id = :p', ['p' => $playerId]);
        $conn->executeStatement('UPDATE lent_puzzle_transfer SET from_player_id = NULL WHERE from_player_id = :p', ['p' => $playerId]);
        $conn->executeStatement('UPDATE lent_puzzle_transfer SET to_player_id = NULL WHERE to_player_id = :p', ['p' => $playerId]);
        $conn->executeStatement('UPDATE lent_puzzle_transfer SET owner_player_id = NULL WHERE owner_player_id = :p', ['p' => $playerId]);
        $conn->executeStatement('UPDATE sell_swap_list_item SET reserved_for_player_id = NULL WHERE reserved_for_player_id = :p', ['p' => $playerId]);
        $conn->executeStatement('UPDATE oauth2_client_request SET reviewed_by_id = NULL WHERE reviewed_by_id = :p', ['p' => $playerId]);
    }

    /**
     * The account row (and with it the e-mail) is gone after this transaction,
     * so the Listmonk removal must be queued now, carrying the address. A guest
     * newsletter subscription under the same address is wiped too.
     */
    private function cleanupNewsletter(null|string $accountEmail): void
    {
        if ($accountEmail === null) {
            return;
        }

        $email = mb_strtolower(trim($accountEmail));

        $guestSubscriber = $this->newsletterSubscriberRepository->findByEmail($email);

        if ($guestSubscriber !== null) {
            $this->newsletterSubscriberRepository->remove($guestSubscriber);
        }

        $this->messageBus->dispatch(new RemoveNewsletterSubscriberFromListmonk($email));
    }

    /**
     * The account row carries the login email + password hash - PII that must not
     * survive a GDPR deletion (the user can always re-register). Dependent rows
     * (auth_audit_log, reset/login-link requests) go with it via DB-level
     * ON DELETE CASCADE.
     */
    /**
     * @return list<string> the Sign in with Apple refresh tokens of the account's identities (which cascade with it)
     */
    private function deleteUserAccount(Player $player): array
    {
        if ($player->userId === null) {
            return [];
        }

        $userAccount = $this->userAccountRepository->findByUserId($player->userId);

        if ($userAccount === null) {
            return [];
        }

        $appleIdentity = $this->oauthIdentityRepository->findForUserAccount($userAccount, OauthProvider::Apple);
        $this->entityManager->remove($userAccount);

        return $appleIdentity?->appleRefreshToken !== null ? [$appleIdentity->appleRefreshToken] : [];
    }

    private function hashEmailAuditLog(null|string $email): void
    {
        if ($email === null) {
            return;
        }

        $hash = hash('sha256', strtolower($email));

        $this->entityManager->getConnection()->executeStatement(
            'UPDATE email_audit_log SET recipient_email = :hash WHERE LOWER(recipient_email) = :email',
            ['hash' => $hash, 'email' => strtolower($email)],
        );
    }
}
