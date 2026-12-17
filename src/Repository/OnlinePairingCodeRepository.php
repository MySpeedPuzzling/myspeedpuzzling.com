<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Repository;

use DateTimeImmutable;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use SpeedPuzzling\Web\Entity\CompetitionParticipant;
use SpeedPuzzling\Web\Entity\OnlinePairingCode;
use SpeedPuzzling\Web\Value\OnlineDevicePairs;

readonly final class OnlinePairingCodeRepository
{
    private const int PAIRS_READ = 20;

    public function __construct(
        private EntityManagerInterface $entityManager,
    ) {
    }

    /**
     * The code not used and not expired, locked until the transaction ends - two devices typing it at the same moment:
     * the second waits, then finds it used (Postgres re-checks the condition on the locked row)
     */
    public function findUsableForUpdate(string $codeHash, DateTimeImmutable $now): null|OnlinePairingCode
    {
        /** @var null|OnlinePairingCode $code */
        $code = $this->entityManager->createQueryBuilder()
            ->select('code')
            ->from(OnlinePairingCode::class, 'code')
            ->where('code.codeHash = :codeHash')
            ->andWhere('code.usedAt IS NULL')
            ->andWhere('code.expiresAt > :now')
            ->setParameter('codeHash', $codeHash)
            ->setParameter('now', $now)
            ->getQuery()
            ->setLockMode(LockMode::PESSIMISTIC_WRITE)
            ->getOneOrNullResult();

        return $code;
    }

    /**
     * The devices paired with a code for the participant's personal link as it is now - a link made anew starts with
     * none (the latest PAIRS_READ, in the order they were paired)
     */
    public function pairsOf(CompetitionParticipant $participant): OnlineDevicePairs
    {
        if ($participant->onlineToken === null) {
            return new OnlineDevicePairs([]);
        }

        $rows = $this->entityManager->getConnection()->fetchAllAssociative(
            'SELECT device_id, used_by_device_id FROM online_pairing_code WHERE participant_id = :participantId AND token_hash = :tokenHash AND used_by_device_id IS NOT NULL ORDER BY used_at DESC, id DESC LIMIT ' . self::PAIRS_READ,
            ['participantId' => $participant->id->toString(), 'tokenHash' => hash('sha256', $participant->onlineToken)],
        );
        $pairs = [];

        foreach (array_reverse($rows) as $row) {
            if (is_string($row['device_id']) && is_string($row['used_by_device_id'])) {
                $pairs[] = [$row['device_id'], $row['used_by_device_id']];
            }
        }

        return new OnlineDevicePairs($pairs);
    }

    /**
     * The used codes of the participant's personal link that paired devices up to a moment
     *
     * @return list<OnlinePairingCode>
     */
    public function usedUntil(CompetitionParticipant $participant, DateTimeImmutable $until): array
    {
        if ($participant->onlineToken === null) {
            return [];
        }

        /** @var list<OnlinePairingCode> $codes */
        $codes = $this->entityManager->createQueryBuilder()
            ->select('code')
            ->from(OnlinePairingCode::class, 'code')
            ->where('code.participant = :participantId')
            ->andWhere('code.tokenHash = :tokenHash')
            ->andWhere('code.usedByDeviceId IS NOT NULL')
            ->andWhere('code.usedAt <= :until')
            ->setParameter('participantId', $participant->id->toString())
            ->setParameter('tokenHash', hash('sha256', $participant->onlineToken))
            ->setParameter('until', $until)
            ->getQuery()
            ->getResult();

        return $codes;
    }

    public function existsWithHash(string $codeHash): bool
    {
        return $this->entityManager->getConnection()->fetchOne('SELECT 1 FROM online_pairing_code WHERE code_hash = :codeHash', ['codeHash' => $codeHash]) !== false;
    }

    public function save(OnlinePairingCode $code): void
    {
        $this->entityManager->persist($code);
    }

    public function delete(OnlinePairingCode $code): void
    {
        $this->entityManager->remove($code);
    }
}
