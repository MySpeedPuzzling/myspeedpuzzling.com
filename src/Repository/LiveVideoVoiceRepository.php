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

    public function ofParticipant(string $scope, string $participantId): null|LiveVideoVoice
    {
        return $this->entityManager->getRepository(LiveVideoVoice::class)->findOneBy([
            'scope' => $scope,
            'participant' => strtolower($participantId),
        ]);
    }

    /**
     * Every voice of a room - the lounge counts and frees them (LoungeVoices)
     *
     * @return list<LiveVideoVoice>
     */
    public function allOf(string $scope): array
    {
        /** @var list<LiveVideoVoice> $voices */
        $voices = $this->entityManager->createQueryBuilder()
            ->select('voice')
            ->from(LiveVideoVoice::class, 'voice')
            ->where('voice.scope = :scope')
            ->orderBy('voice.allowedAt')
            ->addOrderBy('voice.id')
            ->setParameter('scope', $scope)
            ->getQuery()
            ->getResult();

        return $voices;
    }

    /**
     * Every voice of these participants in the event's rooms - a person taken out
     *
     * @param list<string> $participantIds
     * @return list<LiveVideoVoice>
     */
    public function ofParticipants(string $competitionId, array $participantIds): array
    {
        if ($participantIds === []) {
            return [];
        }

        /** @var list<LiveVideoVoice> $voices */
        $voices = $this->entityManager->createQueryBuilder()
            ->select('voice')
            ->from(LiveVideoVoice::class, 'voice')
            ->where('voice.competition = :competitionId')
            ->andWhere('voice.participant IN (:participantIds)')
            ->setParameter('competitionId', strtolower($competitionId))
            ->setParameter('participantIds', array_map(strtolower(...), $participantIds))
            ->getQuery()
            ->getResult();

        return $voices;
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
