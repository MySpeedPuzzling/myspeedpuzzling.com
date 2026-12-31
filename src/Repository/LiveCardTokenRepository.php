<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Repository;

use DateTimeImmutable;
use Doctrine\ORM\EntityManagerInterface;
use SpeedPuzzling\Web\Entity\LiveCardToken;

readonly final class LiveCardTokenRepository
{
    // A card lives 12 hours at most (Apple's limit)
    private const string CARD_IS_OLD = '-2 days';

    // A phone that opens the app tells its start token again
    private const string PHONE_IS_OLD = '-1 year';

    public function __construct(
        private EntityManagerInterface $entityManager,
    ) {
    }

    public function find(string $id): null|LiveCardToken
    {
        return $this->entityManager->find(LiveCardToken::class, $id);
    }

    public function findOfCard(string $installationId, string $cardId): null|LiveCardToken
    {
        return $this->entityManager->getRepository(LiveCardToken::class)->findOneBy(['installationId' => $installationId, 'cardId' => $cardId]);
    }

    /**
     * Every phone that shows the card
     *
     * @return list<LiveCardToken>
     */
    public function findAllOfCard(string $cardId): array
    {
        /** @var list<LiveCardToken> */
        return $this->entityManager->getRepository(LiveCardToken::class)->findBy(['cardId' => $cardId], ['id' => 'ASC']);
    }

    /**
     * @return list<LiveCardToken>
     */
    public function findAllOfInstallation(string $installationId): array
    {
        /** @var list<LiveCardToken> */
        return $this->entityManager->getRepository(LiveCardToken::class)->findBy(['installationId' => $installationId]);
    }

    /**
     * @return list<LiveCardToken>
     */
    public function findAllOfPlayer(string $playerId): array
    {
        /** @var list<LiveCardToken> */
        return $this->entityManager->getRepository(LiveCardToken::class)->findBy(['player' => $playerId]);
    }

    /**
     * Cards nobody ended and phones nobody opens any more, a few at a time
     *
     * @return list<LiveCardToken>
     */
    public function findOutdated(DateTimeImmutable $now, int $limit): array
    {
        /** @var list<LiveCardToken> */
        return $this->entityManager->createQuery(
            'SELECT token FROM ' . LiveCardToken::class . ' token
             WHERE (token.cardId != :starts AND token.lastSeenAt < :cardIsOld) OR token.lastSeenAt < :phoneIsOld
             ORDER BY token.lastSeenAt',
        )
            ->setParameter('starts', LiveCardToken::STARTS_CARDS)
            ->setParameter('cardIsOld', $now->modify(self::CARD_IS_OLD))
            ->setParameter('phoneIsOld', $now->modify(self::PHONE_IS_OLD))
            ->setMaxResults($limit)
            ->getResult();
    }

    /**
     * With their players, in one statement
     *
     * @param list<string> $ids
     * @return list<LiveCardToken>
     */
    public function findAllByIds(array $ids): array
    {
        if ($ids === []) {
            return [];
        }

        /** @var list<LiveCardToken> */
        return $this->entityManager->createQuery('SELECT phone, player FROM ' . LiveCardToken::class . ' phone JOIN phone.player player WHERE phone.id IN (:ids) ORDER BY phone.id')
            ->setParameter('ids', $ids)
            ->getResult();
    }

    public function save(LiveCardToken $token): void
    {
        $this->entityManager->persist($token);
    }

    public function delete(LiveCardToken $token): void
    {
        $this->entityManager->remove($token);
    }
}
