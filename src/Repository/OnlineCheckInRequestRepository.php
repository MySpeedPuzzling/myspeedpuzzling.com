<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Repository;

use Doctrine\ORM\EntityManagerInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\OnlineCheckInRequest;
use SpeedPuzzling\Web\Exceptions\OnlineCheckInRequestNotFound;
use SpeedPuzzling\Web\Value\OnlineToken;
use SpeedPuzzling\Web\Value\VenueCheckInStatus;

/**
 * Check-ins to online venues (OnlineCheckInRequest, docs/features/online-competitions/venue.md §3)
 */
readonly final class OnlineCheckInRequestRepository
{
    public function __construct(
        private EntityManagerInterface $entityManager,
    ) {
    }

    /**
     * A check-in of the given event - another event's is not found (the host was authorised for $competitionId only)
     *
     * @throws OnlineCheckInRequestNotFound
     */
    public function getOfCompetition(string $competitionId, string $requestId): OnlineCheckInRequest
    {
        if (!Uuid::isValid($requestId)) {
            throw new OnlineCheckInRequestNotFound();
        }

        $request = $this->entityManager->find(OnlineCheckInRequest::class, $requestId);

        if ($request === null || $request->competition->id->toString() !== strtolower($competitionId)) {
            throw new OnlineCheckInRequestNotFound();
        }

        return $request;
    }

    /**
     * The check-in a waiting browser's secret belongs to - a malformed one never reaches the database
     */
    public function findByWaitToken(string $waitToken): null|OnlineCheckInRequest
    {
        if (OnlineToken::looksValid($waitToken) === false) {
            return null;
        }

        return $this->entityManager->getRepository(OnlineCheckInRequest::class)->findOneBy(['waitToken' => $waitToken]);
    }

    public function find(string $requestId): null|OnlineCheckInRequest
    {
        return Uuid::isValid($requestId) ? $this->entityManager->find(OnlineCheckInRequest::class, strtolower($requestId)) : null;
    }

    /**
     * The player's latest check-in at the venue that let them in (admitted or accepted, at any of its events) - what the
     * door remembers of an account (VenueDoor). Null once a host took the latest one back: that ends the memory.
     */
    public function latestInOfPlayerAtVenue(string $venueId, string $playerId): null|OnlineCheckInRequest
    {
        if (!Uuid::isValid($venueId) || !Uuid::isValid($playerId)) {
            return null;
        }

        /** @var list<OnlineCheckInRequest> $latest */
        $latest = $this->entityManager->createQueryBuilder()
            ->select('request')
            ->from(OnlineCheckInRequest::class, 'request')
            ->where('request.venue = :venueId')
            ->andWhere('request.player = :playerId')
            ->andWhere('request.status IN (:in)')
            ->setParameter('venueId', strtolower($venueId))
            ->setParameter('playerId', strtolower($playerId))
            ->setParameter('in', [VenueCheckInStatus::Admitted->value, VenueCheckInStatus::Accepted->value, VenueCheckInStatus::TakenBack->value])
            ->orderBy('request.decidedAt', 'DESC')
            ->addOrderBy('request.id', 'DESC')
            ->setMaxResults(1)
            ->getQuery()
            ->getResult();

        $request = $latest[0] ?? null;

        return $request !== null && $request->status !== VenueCheckInStatus::TakenBack ? $request : null;
    }

    /**
     * The signed-in player's request still waiting at the event - asking twice makes no second one
     */
    public function findPendingOfPlayer(string $competitionId, string $playerId): null|OnlineCheckInRequest
    {
        if (!Uuid::isValid($competitionId) || !Uuid::isValid($playerId)) {
            return null;
        }

        return $this->entityManager->getRepository(OnlineCheckInRequest::class)->findOneBy([
            'competition' => strtolower($competitionId),
            'player' => strtolower($playerId),
            'status' => VenueCheckInStatus::Pending,
        ]);
    }

    /**
     * The guests' check-ins still waiting at the event (signed-in players' are findPendingOfPlayer()), oldest first - at most
     * CheckInToVenueHandler's cap of them, so loading them is cheap
     *
     * @return list<OnlineCheckInRequest>
     */
    public function pendingGuestsOf(string $competitionId): array
    {
        if (!Uuid::isValid($competitionId)) {
            return [];
        }

        /** @var list<OnlineCheckInRequest> $requests */
        $requests = $this->entityManager->createQueryBuilder()
            ->select('request')
            ->from(OnlineCheckInRequest::class, 'request')
            ->where('request.competition = :competitionId')
            ->andWhere('request.status = :pending')
            ->andWhere('request.player IS NULL')
            ->setParameter('competitionId', strtolower($competitionId))
            ->setParameter('pending', VenueCheckInStatus::Pending)
            ->orderBy('request.createdAt', 'ASC')
            ->getQuery()
            ->getResult();

        return $requests;
    }

    /**
     * Somebody waits for a host's answer at the event
     */
    public function isAnybodyWaiting(string $competitionId): bool
    {
        return Uuid::isValid($competitionId) && $this->entityManager->getRepository(OnlineCheckInRequest::class)->findOneBy([
            'competition' => strtolower($competitionId),
            'status' => VenueCheckInStatus::Pending,
        ]) !== null;
    }

    /**
     * The participant's check-ins that let somebody in (admitted or accepted), newest first - what a take-back undoes
     *
     * @return list<OnlineCheckInRequest>
     */
    public function inOfParticipant(string $participantId): array
    {
        if (!Uuid::isValid($participantId)) {
            return [];
        }

        /** @var list<OnlineCheckInRequest> $requests */
        $requests = $this->entityManager->createQueryBuilder()
            ->select('request')
            ->from(OnlineCheckInRequest::class, 'request')
            ->where('request.participant = :participantId')
            ->andWhere('request.status IN (:in)')
            ->setParameter('participantId', strtolower($participantId))
            ->setParameter('in', [VenueCheckInStatus::Admitted->value, VenueCheckInStatus::Accepted->value])
            ->orderBy('request.createdAt', 'DESC')
            ->getQuery()
            ->getResult();

        return $requests;
    }

    /**
     * Whether a check-in of somebody who is not this account let them in as the participant - and no host took it back
     */
    public function hasSomebodyElseIn(string $participantId, string $playerId): bool
    {
        return array_any(
            $this->inOfParticipant($participantId),
            static fn (OnlineCheckInRequest $request): bool => $request->player?->id->toString() !== strtolower($playerId),
        );
    }

    /**
     * A host took back a check-in of this player at this event: what they come to next is a host's decision again
     */
    public function wasTakenBackFromPlayer(string $competitionId, string $playerId): bool
    {
        if (!Uuid::isValid($competitionId) || !Uuid::isValid($playerId)) {
            return false;
        }

        $found = $this->entityManager->createQueryBuilder()
            ->select('COUNT(request.id)')
            ->from(OnlineCheckInRequest::class, 'request')
            ->where('request.competition = :competitionId')
            ->andWhere('request.player = :playerId')
            ->andWhere('request.status = :takenBack')
            ->setParameter('competitionId', strtolower($competitionId))
            ->setParameter('playerId', strtolower($playerId))
            ->setParameter('takenBack', VenueCheckInStatus::TakenBack->value)
            ->getQuery()
            ->getSingleScalarResult();

        return (int) $found > 0;
    }

    /**
     * Whether the participant's latest check-in that let somebody in was taken back by a host (and nobody was let in as
     * them since) - their account alone no longer lets them in, a host decides (CheckInToVenueHandler step 3)
     */
    public function wasLastTakenBack(string $participantId): bool
    {
        if (!Uuid::isValid($participantId)) {
            return false;
        }

        /** @var list<OnlineCheckInRequest> $latest */
        $latest = $this->entityManager->createQueryBuilder()
            ->select('request')
            ->from(OnlineCheckInRequest::class, 'request')
            ->where('request.participant = :participantId')
            ->andWhere('request.status IN (:decided)')
            ->setParameter('participantId', strtolower($participantId))
            ->setParameter('decided', [VenueCheckInStatus::Admitted->value, VenueCheckInStatus::Accepted->value, VenueCheckInStatus::TakenBack->value])
            ->orderBy('request.decidedAt', 'DESC')
            ->addOrderBy('request.createdAt', 'DESC')
            // Ids are version 7: the later check-in on a tie of seconds
            ->addOrderBy('request.id', 'DESC')
            ->setMaxResults(1)
            ->getQuery()
            ->getResult();

        return $latest !== [] && $latest[0]->status === VenueCheckInStatus::TakenBack;
    }

    /**
     * Every check-in that may hold the account's name: made with it, of (or instead of) a participant linked to it, or one
     * that named the player as a partner they picked (venue-parts.md §9)
     *
     * @return list<OnlineCheckInRequest>
     */
    public function namingPlayer(string $playerId): array
    {
        if (!Uuid::isValid($playerId)) {
            return [];
        }

        /** @var list<OnlineCheckInRequest> $requests */
        $requests = $this->entityManager->createQueryBuilder()
            ->select('request', 'participant', 'replaces')
            ->from(OnlineCheckInRequest::class, 'request')
            ->leftJoin('request.participant', 'participant')
            ->leftJoin('request.replaces', 'replaces')
            ->where('request.player = :playerId OR participant.player = :playerId OR replaces.player = :playerId OR request.id IN (:picking)')
            ->setParameter('playerId', strtolower($playerId))
            ->setParameter('picking', $this->idsPicking(strtolower($playerId)))
            ->getQuery()
            ->getResult();

        return $requests;
    }

    /**
     * The check-ins whose named partners hold the player (OnlineCheckInRequest::$teams) - jsonb containment is not DQL
     *
     * @return list<string>
     */
    private function idsPicking(string $playerId): array
    {
        /** @var list<string> $ids */
        $ids = $this->entityManager->getConnection()->fetchFirstColumn(
            'SELECT id FROM online_check_in_request WHERE teams @> CAST(:picked AS jsonb)',
            ['picked' => json_encode([['members' => [['player' => $playerId]]]], JSON_THROW_ON_ERROR)],
        );

        return $ids;
    }

    /**
     * Read the row again - under the event's lock, after the same request loaded it before taking the lock
     */
    public function refresh(OnlineCheckInRequest $request): void
    {
        $this->entityManager->refresh($request);
    }

    public function save(OnlineCheckInRequest $request): void
    {
        $this->entityManager->persist($request);
    }
}
