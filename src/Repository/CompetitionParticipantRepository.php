<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Repository;

use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Query;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\Competition;
use SpeedPuzzling\Web\Entity\CompetitionParticipant;
use SpeedPuzzling\Web\Entity\Player;
use SpeedPuzzling\Web\Entity\CompetitionParticipantRound;
use SpeedPuzzling\Web\Exceptions\CompetitionParticipantNotFound;
use SpeedPuzzling\Web\Exceptions\OnlineLinkNotFound;
use SpeedPuzzling\Web\Value\OnlineToken;
use SpeedPuzzling\Web\Value\ParticipantSource;
use SpeedPuzzling\Web\Value\RegistrationStatus;

readonly final class CompetitionParticipantRepository
{
    public function __construct(
        private EntityManagerInterface $entityManager,
    ) {
    }

    /**
     * @throws CompetitionParticipantNotFound
     */
    public function get(string $participantId): CompetitionParticipant
    {
        if (!Uuid::isValid($participantId)) {
            throw new CompetitionParticipantNotFound();
        }

        $participant = $this->entityManager->find(CompetitionParticipant::class, $participantId);

        return $participant ?? throw new CompetitionParticipantNotFound();
    }

    /**
     * A participant of the given event, removed ones included - an organiser's action on another event's participant is a
     * 404 (the organiser was authorised for $competitionId only).
     *
     * @throws CompetitionParticipantNotFound
     */
    public function getOfCompetition(string $competitionId, string $participantId): CompetitionParticipant
    {
        $participant = $this->get($participantId);

        if ($participant->competition->id->toString() !== strtolower($competitionId)) {
            throw new CompetitionParticipantNotFound();
        }

        return $participant;
    }

    /**
     * A participant of the given event that is not deleted - an organiser's action on another event's participant, or
     * on a removed one, is a 404 (the organiser was authorised for $competitionId only).
     *
     * @throws CompetitionParticipantNotFound
     */
    public function getActiveOfCompetition(string $competitionId, string $participantId): CompetitionParticipant
    {
        $participant = $this->get($participantId);

        if ($participant->competition->id->toString() !== strtolower($competitionId) || $participant->isDeleted()) {
            throw new CompetitionParticipantNotFound();
        }

        return $participant;
    }

    /**
     * The participant a personal link belongs to (docs/features/online-competitions/README.md §5.4), with its competition
     * and connected player - removed ones included, the caller decides (OnlineAccess refuses them). A malformed token
     * never reaches the database.
     *
     * @throws OnlineLinkNotFound
     */
    public function getByOnlineToken(string $token): CompetitionParticipant
    {
        if (OnlineToken::looksValid($token) === false) {
            throw new OnlineLinkNotFound();
        }

        /** @var null|CompetitionParticipant $participant */
        $participant = $this->entityManager->createQueryBuilder()
            ->select('participant', 'competition', 'player')
            ->from(CompetitionParticipant::class, 'participant')
            ->innerJoin('participant.competition', 'competition')
            ->leftJoin('participant.player', 'player')
            ->where('participant.onlineToken = :token')
            ->setParameter('token', $token)
            ->getQuery()
            ->getOneOrNullResult();

        return $participant ?? throw new OnlineLinkNotFound();
    }

    /**
     * The event's waitlist, first in line first. With $includeDeleted also the rows of people who left the waitlist -
     * they keep the status on the removed row, and a removed row can come back (joining again, the organiser's restore).
     *
     * @return list<CompetitionParticipant>
     */
    public function waitlistOf(string $competitionId, bool $includeDeleted = false): array
    {
        $queryBuilder = $this->entityManager->createQueryBuilder()
            ->select('participant')
            ->from(CompetitionParticipant::class, 'participant')
            ->where('participant.competition = :competitionId')
            ->andWhere('participant.registrationStatus = :waitlisted')
            ->setParameter('competitionId', $competitionId)
            ->setParameter('waitlisted', RegistrationStatus::Waitlisted)
            ->orderBy('participant.registeredAt', 'ASC')
            ->addOrderBy('participant.id', 'ASC');

        if ($includeDeleted === false) {
            $queryBuilder->andWhere('participant.deletedAt IS NULL');
        }

        /** @var list<CompetitionParticipant> $participants */
        $participants = $queryBuilder->getQuery()->getResult();

        return $participants;
    }

    /**
     * The event's participants who are going (CompetitionParticipant::isGoing() - not removed, not on the waitlist) and
     * have no personal link of an online competition yet (docs/features/online-competitions/README.md §5.4), by name -
     * except the partners of a join-link pair/team (OnlineJoinLinkPartner, the same rule in DQL): their team competes on
     * the captain's link, the only one it has.
     *
     * @return list<CompetitionParticipant>
     */
    public function goingWithoutOnlineToken(string $competitionId): array
    {
        if (!Uuid::isValid($competitionId)) {
            return [];
        }

        /** @var list<CompetitionParticipant> $participants */
        $participants = $this->entityManager->createQueryBuilder()
            ->select('participant')
            ->from(CompetitionParticipant::class, 'participant')
            ->where('participant.competition = :competitionId')
            ->andWhere('participant.deletedAt IS NULL')
            ->andWhere('(participant.registrationStatus IS NULL OR participant.registrationStatus <> :waitlisted)')
            ->andWhere('participant.onlineToken IS NULL')
            ->andWhere('NOT (participant.source = :joinLink AND EXISTS (
                SELECT partnerRound.id
                FROM ' . CompetitionParticipantRound::class . ' partnerRound
                INNER JOIN partnerRound.team partnerTeam
                WHERE partnerRound.participant = participant
                    AND (partnerTeam.onlineCaptainRound IS NULL OR IDENTITY(partnerTeam.onlineCaptainRound) <> partnerRound.id)
            ))')
            ->setParameter('competitionId', $competitionId)
            ->setParameter('waitlisted', RegistrationStatus::Waitlisted)
            ->setParameter('joinLink', ParticipantSource::JoinLink)
            ->orderBy('participant.name', 'ASC')
            ->addOrderBy('participant.id', 'ASC')
            ->getQuery()
            ->getResult();

        return $participants;
    }

    /**
     * How many of the event's people are going (not removed, not waitlisted) - the online venue sizes its queue by it
     */
    public function countGoing(string $competitionId): int
    {
        if (!Uuid::isValid($competitionId)) {
            return 0;
        }

        $count = $this->entityManager->createQueryBuilder()
            ->select('COUNT(participant.id)')
            ->from(CompetitionParticipant::class, 'participant')
            ->where('participant.competition = :competitionId')
            ->andWhere('participant.deletedAt IS NULL')
            ->andWhere('(participant.registrationStatus IS NULL OR participant.registrationStatus <> :waitlisted)')
            ->setParameter('competitionId', $competitionId)
            ->setParameter('waitlisted', RegistrationStatus::Waitlisted)
            ->getQuery()
            ->getSingleScalarResult();

        return (int) $count;
    }

    /**
     * The event's people who may get a personal claim link (docs/features/competitions-management/participant-linking.md
     * §5.2): on the list (not removed - the waitlist included, a claim slip is handed out with the badge), not linked to
     * an account, without a claim token yet - or, given ids, only those of them.
     *
     * @param null|list<string> $participantIds
     * @return list<CompetitionParticipant>
     */
    public function unlinkedWithoutClaimToken(string $competitionId, null|array $participantIds = null): array
    {
        if (!Uuid::isValid($competitionId)) {
            return [];
        }

        $builder = $this->entityManager->createQueryBuilder()
            ->select('participant')
            ->from(CompetitionParticipant::class, 'participant')
            ->where('participant.competition = :competitionId')
            ->andWhere('participant.deletedAt IS NULL')
            ->andWhere('participant.player IS NULL')
            ->andWhere('participant.claimToken IS NULL')
            ->setParameter('competitionId', $competitionId)
            ->orderBy('participant.name', 'ASC')
            ->addOrderBy('participant.id', 'ASC');

        if ($participantIds !== null) {
            $participantIds = array_values(array_filter($participantIds, static fn (string $id): bool => Uuid::isValid($id)));

            if ($participantIds === []) {
                return [];
            }

            $builder->andWhere('participant.id IN (:ids)')->setParameter('ids', $participantIds);
        }

        /** @var list<CompetitionParticipant> $participants */
        $participants = $builder->getQuery()->getResult();

        return $participants;
    }

    /**
     * The event's participants a claim invitation is asked for (participant-linking.md §5.5) - removed ones included,
     * SendParticipantClaimInvitations says why they get none; null = every participant of the event.
     *
     * @param null|list<string> $participantIds
     * @return list<CompetitionParticipant>
     */
    public function ofCompetitionForInvitations(string $competitionId, null|array $participantIds): array
    {
        if (!Uuid::isValid($competitionId)) {
            return [];
        }

        $builder = $this->entityManager->createQueryBuilder()
            ->select('participant')
            ->from(CompetitionParticipant::class, 'participant')
            ->where('participant.competition = :competitionId')
            ->setParameter('competitionId', $competitionId)
            ->orderBy('participant.name', 'ASC')
            ->addOrderBy('participant.id', 'ASC');

        if ($participantIds !== null) {
            $participantIds = array_values(array_filter($participantIds, static fn (string $id): bool => Uuid::isValid($id)));

            if ($participantIds === []) {
                return [];
            }

            $builder->andWhere('participant.id IN (:ids)')->setParameter('ids', $participantIds);
        }

        // As the rows are now, under the caller's lock - not as an earlier read of this request left them in the identity map
        /** @var list<CompetitionParticipant> $participants */
        $participants = $builder->getQuery()->setHint(Query::HINT_REFRESH, true)->getResult();

        return $participants;
    }

    /**
     * The participant a personal claim link belongs to, with its competition and linked player - removed ones included,
     * the caller decides. A malformed token never reaches the database.
     *
     * @throws CompetitionParticipantNotFound
     */
    public function getByClaimToken(string $token): CompetitionParticipant
    {
        if (OnlineToken::looksValid($token) === false) {
            throw new CompetitionParticipantNotFound();
        }

        /** @var null|CompetitionParticipant $participant */
        $participant = $this->entityManager->createQueryBuilder()
            ->select('participant', 'competition', 'player')
            ->from(CompetitionParticipant::class, 'participant')
            ->innerJoin('participant.competition', 'competition')
            ->leftJoin('participant.player', 'player')
            ->where('participant.claimToken = :token')
            ->setParameter('token', $token)
            ->getQuery()
            ->getOneOrNullResult();

        return $participant ?? throw new CompetitionParticipantNotFound();
    }

    /**
     * Every row of the event, also removed ones (they can come back)
     *
     * @return list<CompetitionParticipant>
     */
    public function everybodyOf(Competition $competition): array
    {
        return $this->entityManager->getRepository(CompetitionParticipant::class)->findBy(['competition' => $competition], ['id' => 'ASC']);
    }

    /**
     * The player's rows at events where people choose their rounds
     *
     * @return list<CompetitionParticipant>
     */
    public function choosingTheirRounds(Player $player): array
    {
        /** @var list<CompetitionParticipant> $participants */
        $participants = $this->entityManager->createQueryBuilder()
            ->select('participant', 'competition')
            ->from(CompetitionParticipant::class, 'participant')
            ->innerJoin('participant.competition', 'competition')
            ->where('participant.player = :playerId')
            ->andWhere('participant.deletedAt IS NULL')
            ->andWhere('competition.registrationManaged = true')
            ->andWhere('competition.registrationByRound = true')
            ->setParameter('playerId', $player->id->toString())
            ->getQuery()
            ->getResult();

        return $participants;
    }

    /**
     * Reads the row again - for a handler under the event's participants lock that must act on the row as it is now, not
     * as an earlier read of the same request left it in the identity map (a stale personal link token, a connection).
     */
    public function refresh(CompetitionParticipant $participant): void
    {
        $this->entityManager->refresh($participant);
    }

    /**
     * The person behind a participant in their event: every row of the same player (a guest: the row itself) - a host
     * takes a person out of the lounge, not one of their rows (venue-parts.md §4 "Moderation")
     *
     * @return list<CompetitionParticipant>
     */
    public function samePersonInCompetition(CompetitionParticipant $participant): array
    {
        if ($participant->player === null) {
            return [$participant];
        }

        /** @var list<CompetitionParticipant> $participants */
        $participants = $this->entityManager->createQueryBuilder()
            ->select('participant')
            ->from(CompetitionParticipant::class, 'participant')
            ->where('participant.competition = :competitionId')
            ->andWhere('participant.player = :playerId')
            ->setParameter('competitionId', $participant->competition->id->toString())
            ->setParameter('playerId', $participant->player->id->toString())
            ->getQuery()
            ->getResult();

        return $participants === [] ? [$participant] : $participants;
    }

    /**
     * Many participants in one statement (AdvanceQualified puts a whole qualified field into the next round).
     *
     * @param list<string> $participantIds
     * @return array<string, CompetitionParticipant> lower-case id => participant; unknown ids are left out
     */
    public function findByIds(array $participantIds): array
    {
        $participantIds = array_values(array_filter($participantIds, static fn (string $id): bool => Uuid::isValid($id)));

        if ($participantIds === []) {
            return [];
        }

        /** @var list<CompetitionParticipant> $participants */
        $participants = $this->entityManager->createQueryBuilder()
            ->select('participant')
            ->from(CompetitionParticipant::class, 'participant')
            ->where('participant.id IN (:ids)')
            ->setParameter('ids', $participantIds)
            ->getQuery()
            ->getResult();

        $byId = [];
        foreach ($participants as $participant) {
            $byId[$participant->id->toString()] = $participant;
        }

        return $byId;
    }

    public function save(CompetitionParticipant $participant): void
    {
        $this->entityManager->persist($participant);
    }

    public function delete(CompetitionParticipant $participant): void
    {
        $this->entityManager->remove($participant);
    }
}
