<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Repository;

use Doctrine\ORM\EntityManagerInterface;
use Ramsey\Uuid\Uuid;
use Ramsey\Uuid\UuidInterface;
use SpeedPuzzling\Web\Entity\Player;
use SpeedPuzzling\Web\Entity\Puzzle;
use SpeedPuzzling\Web\Entity\PuzzleChessGame;
use SpeedPuzzling\Web\Entity\PuzzleChessPlayer;
use SpeedPuzzling\Web\Exceptions\PuzzleChessGameNotFound;

readonly final class PuzzleChessGameRepository
{
    public function __construct(
        private EntityManagerInterface $entityManager,
    ) {
    }

    public function find(UuidInterface $gameId): null|PuzzleChessGame
    {
        return $this->entityManager->find(PuzzleChessGame::class, $gameId);
    }

    /**
     * @throws PuzzleChessGameNotFound when they did not play it, too
     */
    public function getPlayedBy(UuidInterface $gameId, Player $player): PuzzleChessGame
    {
        $row = $this->entityManager->getRepository(PuzzleChessPlayer::class)->findOneBy(['game' => $gameId, 'player' => $player]);

        return $row->game ?? throw new PuzzleChessGameNotFound();
    }

    /**
     * @return list<PuzzleChessGame>
     */
    public function playedBy(Player $player): array
    {
        return array_map(
            static fn (PuzzleChessPlayer $row): PuzzleChessGame => $row->game,
            $this->entityManager->getRepository(PuzzleChessPlayer::class)->findBy(['player' => $player], ['game' => 'ASC']),
        );
    }

    /**
     * @return list<PuzzleChessGame>
     */
    public function withPuzzle(Puzzle $puzzle): array
    {
        return $this->entityManager->getRepository(PuzzleChessGame::class)->findBy(['puzzle' => $puzzle]);
    }

    /**
     * @return list<PuzzleChessPlayer> the blue side first, each in the order they were written down
     */
    public function people(PuzzleChessGame $game): array
    {
        return $this->entityManager->getRepository(PuzzleChessPlayer::class)->findBy(['game' => $game], ['side' => 'ASC', 'position' => 'ASC']);
    }

    public function findPerson(string $personId): null|PuzzleChessPlayer
    {
        return Uuid::isValid($personId) ? $this->entityManager->find(PuzzleChessPlayer::class, $personId) : null;
    }

    public function save(PuzzleChessGame|PuzzleChessPlayer $row): void
    {
        $this->entityManager->persist($row);
    }

    public function delete(PuzzleChessGame $game): void
    {
        // The database would take them along, but those loaded in this request would still point at a game that is gone
        foreach ($this->people($game) as $person) {
            $this->entityManager->remove($person);
        }

        $this->entityManager->remove($game);
    }
}
