<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use DateTimeImmutable;
use Psr\Clock\ClockInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\BorrowRequest;
use SpeedPuzzling\Web\Entity\BorrowRequestItem;
use SpeedPuzzling\Web\Entity\Notification;
use SpeedPuzzling\Web\Entity\Player;
use SpeedPuzzling\Web\Exceptions\BorrowRequestLimitReached;
use SpeedPuzzling\Web\Exceptions\BorrowRequestTooLarge;
use SpeedPuzzling\Web\Exceptions\PlayerNotFound;
use SpeedPuzzling\Web\Exceptions\PuzzleNotFound;
use SpeedPuzzling\Web\Message\AskToBorrowPuzzles;
use SpeedPuzzling\Web\Message\SendBorrowRequestEmail;
use SpeedPuzzling\Web\Query\GetBorrowCandidates;
use SpeedPuzzling\Web\Query\GetLibrariansAsks;
use SpeedPuzzling\Web\Repository\BorrowRequestRepository;
use SpeedPuzzling\Web\Repository\CollectionRepository;
use SpeedPuzzling\Web\Repository\NotificationRepository;
use SpeedPuzzling\Web\Repository\OrganizationRepository;
use SpeedPuzzling\Web\Repository\PlayerRepository;
use SpeedPuzzling\Web\Repository\PuzzleRepository;
use SpeedPuzzling\Web\Repository\UserBlockRepository;
use SpeedPuzzling\Web\Results\BorrowCandidate;
use SpeedPuzzling\Web\Value\BorrowAskOutcome;
use SpeedPuzzling\Web\Value\BorrowAskSkipReason;
use SpeedPuzzling\Web\Value\NotificationType;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\DispatchAfterCurrentBusStamp;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;

/**
 * "Could I borrow these?" (docs/features/wishlist-availability.md). Everything is checked here, whatever the sheet
 * showed: each puzzle is asked of an owner only while GetBorrowCandidates still lists them for it (a favorite, a public
 * collection, no block either way, the allow list for a private owner, never a secret puzzle), it is not lent out, and
 * the asker is not already waiting for it at that owner. The rest is skipped with a reason - every failure of the first
 * rule is "unavailable", so a block can never be told apart from a puzzle that left the collection. A puzzle is asked of
 * one owner only (the first it is assigned to).
 *
 * A resent form (the same send id) finds what it created and creates nothing. The rate limit counts sends, not
 * requests.
 */
#[AsMessageHandler]
readonly final class AskToBorrowPuzzlesHandler
{
    public function __construct(
        private PlayerRepository $playerRepository,
        private PuzzleRepository $puzzleRepository,
        private CollectionRepository $collectionRepository,
        private BorrowRequestRepository $borrowRequestRepository,
        private NotificationRepository $notificationRepository,
        private GetBorrowCandidates $getBorrowCandidates,
        private RateLimiterFactoryInterface $borrowRequestLimiter,
        private OrganizationRepository $organizationRepository,
        private UserBlockRepository $userBlockRepository,
        private GetLibrariansAsks $getLibrariansAsks,
        private MessageBusInterface $messageBus,
        private ClockInterface $clock,
    ) {
    }

    /**
     * @throws PlayerNotFound
     * @throws PuzzleNotFound
     * @throws BorrowRequestTooLarge
     * @throws BorrowRequestLimitReached
     */
    public function __invoke(AskToBorrowPuzzles $message): BorrowAskOutcome
    {
        $asker = $this->playerRepository->get($message->askerId);
        $askerId = $asker->id->toString();

        $puzzlesByOwner = $this->normalized($message->puzzlesByOwner);
        // A puzzle is asked of one owner or club only: an owner's comes first
        $puzzlesByOrganization = $this->normalized($message->puzzlesByOrganization, array_merge([], ...array_values($puzzlesByOwner)));
        $puzzleCount = array_sum(array_map(count(...), $puzzlesByOwner)) + array_sum(array_map(count(...), $puzzlesByOrganization));

        if (count($puzzlesByOwner) + count($puzzlesByOrganization) > AskToBorrowPuzzles::MAX_OWNERS || $puzzleCount > AskToBorrowPuzzles::MAX_PUZZLES) {
            throw new BorrowRequestTooLarge();
        }

        $alreadySent = $this->borrowRequestRepository->findBySend($askerId, $message->sendId);

        if ($alreadySent !== []) {
            $items = array_sum(array_map(fn (BorrowRequest $request): int => count($this->borrowRequestRepository->itemsOf($request)), $alreadySent));

            return new BorrowAskOutcome(requestsSent: count($alreadySent), puzzlesAsked: $items);
        }

        if ($puzzlesByOwner === [] && $puzzlesByOrganization === []) {
            return new BorrowAskOutcome(requestsSent: 0, puzzlesAsked: 0);
        }

        if ($this->borrowRequestLimiter->create($askerId)->consume()->isAccepted() === false) {
            throw new BorrowRequestLimitReached();
        }

        $candidates = $puzzlesByOwner === [] ? [] : $this->candidatesByPuzzleAndOwner(
            $this->getBorrowCandidates->fromOwners($askerId, array_keys($puzzlesByOwner), array_merge(...array_values($puzzlesByOwner))),
        );

        $waiting = [];

        foreach ($this->borrowRequestRepository->waitingItemsOf($askerId, array_keys($puzzlesByOwner)) as $item) {
            $waiting[$item->owner?->id->toString() . '|' . $item->puzzle->id->toString()] = true;
        }

        $now = $this->clock->now();
        $skipped = [];
        $requestsSent = 0;
        $puzzlesAsked = 0;

        foreach ($puzzlesByOwner as $ownerId => $puzzleIds) {
            $asked = [];

            foreach ($puzzleIds as $puzzleId) {
                $candidate = $candidates[$puzzleId][$ownerId] ?? null;

                if ($candidate === null) {
                    $skipped[$puzzleId] = BorrowAskSkipReason::Unavailable;
                } elseif ($candidate->lentOut) {
                    $skipped[$puzzleId] = BorrowAskSkipReason::LentOut;
                } elseif (isset($waiting[$ownerId . '|' . $puzzleId])) {
                    $skipped[$puzzleId] = BorrowAskSkipReason::AlreadyAsked;
                } else {
                    $asked[] = $puzzleId;
                }
            }

            if ($asked === []) {
                continue;
            }

            $owner = $this->playerRepository->get($ownerId);
            $request = new BorrowRequest(
                id: Uuid::uuid7(),
                asker: $asker,
                owner: $owner,
                sendId: Uuid::fromString($message->sendId),
                note: $message->notes[$ownerId] ?? null,
                createdAt: $now,
            );
            $this->borrowRequestRepository->save($request);

            foreach ($asked as $puzzleId) {
                $this->borrowRequestRepository->saveItem(new BorrowRequestItem(
                    Uuid::uuid7(),
                    $request,
                    $this->puzzleRepository->get($puzzleId),
                ));
            }

            $this->notificationRepository->save(new Notification(
                Uuid::uuid7(),
                $owner,
                NotificationType::BorrowRequested,
                $now,
                actorPlayer: $asker,
                targetBorrowRequest: $request,
            ));

            $this->messageBus->dispatch(
                new SendBorrowRequestEmail($request->id->toString()),
                [new DispatchAfterCurrentBusStamp()],
            );

            $requestsSent++;
            $puzzlesAsked += count($asked);
        }

        if ($puzzlesByOrganization !== []) {
            $clubs = $this->askOrganizations($asker, $puzzlesByOrganization, $message, $now);
            $requestsSent += $clubs['sent'];
            $puzzlesAsked += $clubs['asked'];
            $skipped = [...$skipped, ...$clubs['skipped']];
        }

        return new BorrowAskOutcome($requestsSent, $puzzlesAsked, $skipped);
    }

    /**
     * Asking clubs (docs/features/collections/organization-collections.md O14): one request per organization, read
     * by its whole team. Every team member gets the notification and the e-mail - except one with a block either way
     * with the asker; with nobody left the puzzles are "unavailable", like any other refusal. The librarians of a collection
     * whose team lets them answer are told too, when the asker was told so (O30) - they never stand in for the team.
     *
     * @param array<string, list<string>> $puzzlesByOrganization
     * @return array{sent: int, asked: int, skipped: array<string, BorrowAskSkipReason>}
     */
    private function askOrganizations(Player $asker, array $puzzlesByOrganization, AskToBorrowPuzzles $message, DateTimeImmutable $now): array
    {
        $askerId = $asker->id->toString();
        $candidates = [];

        foreach ($this->getBorrowCandidates->fromOrganizations($askerId, array_merge(...array_values($puzzlesByOrganization))) as $candidate) {
            $candidates[$candidate->puzzleId][$candidate->organizationId] = $candidate;
        }

        $waiting = [];

        foreach ($this->borrowRequestRepository->waitingItemsOfOrganizations($askerId, array_keys($puzzlesByOrganization)) as $item) {
            $waiting[$item->organization?->id->toString() . '|' . $item->puzzle->id->toString()] = true;
        }

        $toldAbout = array_map(strtolower(...), $message->librariansReadFrom);
        $skipped = [];
        $sent = 0;
        $askedCount = 0;

        foreach ($puzzlesByOrganization as $organizationId => $puzzleIds) {
            $asked = [];

            foreach ($puzzleIds as $puzzleId) {
                $candidate = $candidates[$puzzleId][$organizationId] ?? null;

                if ($candidate === null) {
                    $skipped[$puzzleId] = BorrowAskSkipReason::Unavailable;
                } elseif ($candidate->lentOut) {
                    $skipped[$puzzleId] = BorrowAskSkipReason::LentOut;
                } elseif (isset($waiting[$organizationId . '|' . $puzzleId])) {
                    $skipped[$puzzleId] = BorrowAskSkipReason::AlreadyAsked;
                } else {
                    $asked[] = $puzzleId;
                }
            }

            if ($asked === []) {
                continue;
            }

            $organization = $this->organizationRepository->get($organizationId);
            $recipients = array_values(array_filter(
                $organization->teamMembers(),
                fn (Player $member): bool => $member->id->equals($asker->id) === false
                    && $this->userBlockRepository->findByBlockerAndBlocked($asker, $member) === null
                    && $this->userBlockRepository->findByBlockerAndBlocked($member, $asker) === null,
            ));

            if ($recipients === []) {
                foreach ($asked as $puzzleId) {
                    $skipped[$puzzleId] = BorrowAskSkipReason::Unavailable;
                }

                continue;
            }

            $request = BorrowRequest::ofOrganization(
                id: Uuid::uuid7(),
                asker: $asker,
                organization: $organization,
                sendId: Uuid::fromString($message->sendId),
                note: $message->organizationNotes[$organizationId] ?? null,
                createdAt: $now,
            );
            $this->borrowRequestRepository->save($request);

            $librariansRead = [];

            foreach ($asked as $puzzleId) {
                $collectionId = strtolower($message->collections[$puzzleId] ?? '');
                $collection = in_array($collectionId, $candidates[$puzzleId][$organizationId]->collectionIds, true)
                    ? $this->collectionRepository->get($collectionId)
                    : null;
                // Turned on while the window was open: the asker was not told, so it stays with the team
                $isReadByLibrarians = $collection?->librariansAnswerRequests === true && in_array($collectionId, $toldAbout, true);

                if ($isReadByLibrarians) {
                    $librariansRead[$collectionId] = true;
                }

                $this->borrowRequestRepository->saveItem(new BorrowRequestItem(
                    Uuid::uuid7(),
                    $request,
                    $this->puzzleRepository->get($puzzleId),
                    $collection,
                    $isReadByLibrarians,
                ));
            }

            foreach ($this->getLibrariansAsks->toldAbout($organizationId, array_keys($librariansRead), $askerId) as $librarianId) {
                $recipients[] = $this->playerRepository->get($librarianId);
            }

            foreach ($recipients as $recipient) {
                $this->notificationRepository->save(new Notification(
                    Uuid::uuid7(),
                    $recipient,
                    NotificationType::BorrowRequested,
                    $now,
                    actorPlayer: $asker,
                    targetBorrowRequest: $request,
                ));

                $this->messageBus->dispatch(
                    new SendBorrowRequestEmail($request->id->toString(), $recipient->id->toString()),
                    [new DispatchAfterCurrentBusStamp()],
                );
            }

            $sent++;
            $askedCount += count($asked);
        }

        return ['sent' => $sent, 'asked' => $askedCount, 'skipped' => $skipped];
    }

    /**
     * Lower-case valid ids, each puzzle with the first owner it is assigned to, empty owners dropped. `$taken`: puzzles
     * assigned elsewhere already.
     *
     * @param array<string, list<string>> $puzzlesByOwner
     * @param list<string> $taken
     * @return array<string, list<string>>
     */
    private function normalized(array $puzzlesByOwner, array $taken = []): array
    {
        $normalized = [];
        $seen = array_fill_keys($taken, true);

        foreach ($puzzlesByOwner as $ownerId => $puzzleIds) {
            $ownerId = strtolower((string) $ownerId);

            if (Uuid::isValid($ownerId) === false) {
                continue;
            }

            foreach ($puzzleIds as $puzzleId) {
                $puzzleId = strtolower($puzzleId);

                if (Uuid::isValid($puzzleId) === false || isset($seen[$puzzleId])) {
                    continue;
                }

                $seen[$puzzleId] = true;
                $normalized[$ownerId][] = $puzzleId;
            }
        }

        return $normalized;
    }

    /**
     * @param list<BorrowCandidate> $candidates
     * @return array<string, array<string, BorrowCandidate>>
     */
    private function candidatesByPuzzleAndOwner(array $candidates): array
    {
        $byPuzzle = [];

        foreach ($candidates as $candidate) {
            $byPuzzle[$candidate->puzzleId][$candidate->ownerId] = $candidate;
        }

        return $byPuzzle;
    }
}
