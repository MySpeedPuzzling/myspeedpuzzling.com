<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Repository;

use Doctrine\ORM\EntityManagerInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\PuzzleBoxSuggestion;
use SpeedPuzzling\Web\Entity\PuzzleBoxSuggestionVoice;
use SpeedPuzzling\Web\Exceptions\PuzzleBoxSuggestionNotFound;
use SpeedPuzzling\Web\Value\PuzzleBoxSuggestionStatus;

readonly final class PuzzleBoxSuggestionRepository
{
    public function __construct(
        private EntityManagerInterface $entityManager,
    ) {
    }

    /**
     * @throws PuzzleBoxSuggestionNotFound
     */
    public function get(string $suggestionId): PuzzleBoxSuggestion
    {
        return (Uuid::isValid($suggestionId) ? $this->entityManager->find(PuzzleBoxSuggestion::class, $suggestionId) : null)
            ?? throw new PuzzleBoxSuggestionNotFound();
    }

    public function save(PuzzleBoxSuggestion $suggestion): void
    {
        $this->entityManager->persist($suggestion);
    }

    public function saveVoice(PuzzleBoxSuggestionVoice $voice): void
    {
        $this->entityManager->persist($voice);
    }

    public function deleteVoice(PuzzleBoxSuggestionVoice $voice): void
    {
        $this->entityManager->remove($voice);
    }

    /**
     * @return list<PuzzleBoxSuggestion> The oldest first
     */
    public function pending(): array
    {
        return $this->entityManager->getRepository(PuzzleBoxSuggestion::class)->findBy(['status' => PuzzleBoxSuggestionStatus::Pending], ['suggestedAt' => 'ASC', 'id' => 'ASC']);
    }

    /**
     * @return list<PuzzleBoxSuggestionVoice>
     */
    public function voicesOf(PuzzleBoxSuggestion $suggestion): array
    {
        return $this->entityManager->getRepository(PuzzleBoxSuggestionVoice::class)->findBy(['suggestion' => $suggestion], ['saidAt' => 'ASC', 'id' => 'ASC']);
    }
}
