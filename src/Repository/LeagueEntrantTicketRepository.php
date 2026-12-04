<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Repository;

use Doctrine\ORM\EntityManagerInterface;
use SpeedPuzzling\Web\Entity\League;
use SpeedPuzzling\Web\Entity\LeagueEntrant;
use SpeedPuzzling\Web\Entity\LeagueEntrantTicket;

readonly final class LeagueEntrantTicketRepository
{
    public function __construct(
        private EntityManagerInterface $entityManager,
    ) {
    }

    /**
     * The ticket with this key (LeagueEntrant::externalIdKey() - case and outer spaces ignored).
     */
    public function findOfLeague(League $league, string $externalId): null|LeagueEntrantTicket
    {
        /** @var null|LeagueEntrantTicket $ticket */
        $ticket = $this->entityManager->createQueryBuilder()
            ->select('ticket')
            ->from(LeagueEntrantTicket::class, 'ticket')
            ->where('ticket.league = :league')
            ->andWhere('ticket.externalId = :key')
            ->setParameter('league', $league)
            ->setParameter('key', LeagueEntrant::externalIdKey($externalId))
            ->setMaxResults(1)
            ->getQuery()
            ->getOneOrNullResult();

        return $ticket;
    }

    /**
     * The team holding this ticket (a removed one included), case and outer spaces ignored.
     */
    public function entrantOf(League $league, string $externalId): null|LeagueEntrant
    {
        return $this->findOfLeague($league, $externalId)?->entrant;
    }

    /**
     * @return list<LeagueEntrantTicket> by ticket
     */
    public function ofEntrant(LeagueEntrant $entrant): array
    {
        /** @var list<LeagueEntrantTicket> $tickets */
        $tickets = $this->entityManager->createQueryBuilder()
            ->select('ticket')
            ->from(LeagueEntrantTicket::class, 'ticket')
            ->where('ticket.entrant = :entrant')
            ->setParameter('entrant', $entrant)
            ->orderBy('ticket.externalId')
            ->getQuery()
            ->getResult();

        return $tickets;
    }

    /**
     * @return list<LeagueEntrantTicket> by ticket
     */
    public function ofLeague(League $league): array
    {
        /** @var list<LeagueEntrantTicket> $tickets */
        $tickets = $this->entityManager->createQueryBuilder()
            ->select('ticket')
            ->from(LeagueEntrantTicket::class, 'ticket')
            ->where('ticket.league = :league')
            ->setParameter('league', $league)
            ->orderBy('ticket.externalId')
            ->getQuery()
            ->getResult();

        return $tickets;
    }

    public function save(LeagueEntrantTicket $ticket): void
    {
        $this->entityManager->persist($ticket);
    }

    public function delete(LeagueEntrantTicket $ticket): void
    {
        $this->entityManager->remove($ticket);
    }
}
