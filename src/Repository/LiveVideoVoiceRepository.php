<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Repository;

use Doctrine\ORM\EntityManagerInterface;

use SpeedPuzzling\Web\Entity\LiveVideoVoice;

readonly final class LiveVideoVoiceRepository
{
    public function __construct(
        private EntityManagerInterface $entityManager,
    ) {
    }

    public function of(string $scope, string $customParticipantId): null|LiveVideoVoice
    {
        return $this->entityManager->getRepository(LiveVideoVoice::class)->findOneBy([
            'scope' => $scope,
            'customParticipantId' => $customParticipantId,
        ]);
    }

    /**
     * @return list<string> the custom participant ids allowed to be heard in the room, sorted
     */
    public function voicesOf(string $scope): array
    {
        /** @var list<string> $ids */
        $ids = $this->entityManager->createQueryBuilder()
            ->select('voice.customParticipantId')
            ->from(LiveVideoVoice::class, 'voice')
            ->where('voice.scope = :scope')
            ->orderBy('voice.customParticipantId')
            ->setParameter('scope', $scope)
            ->getQuery()
            ->getSingleColumnResult();

        return $ids;
    }

    public function save(LiveVideoVoice $voice): void
    {
        $this->entityManager->persist($voice);
    }

    public function delete(LiveVideoVoice $voice): void
    {
        $this->entityManager->remove($voice);
    }
}
