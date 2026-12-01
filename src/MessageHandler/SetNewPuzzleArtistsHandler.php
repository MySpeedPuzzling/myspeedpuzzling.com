<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Entity\Puzzle;
use SpeedPuzzling\Web\Exceptions\InvalidPuzzleValues;
use SpeedPuzzling\Web\Exceptions\PlayerNotFound;
use SpeedPuzzling\Web\Message\SetNewPuzzleArtists;
use SpeedPuzzling\Web\Query\IsPuzzleKeptSecret;
use SpeedPuzzling\Web\Repository\PlayerRepository;
use SpeedPuzzling\Web\Repository\PuzzleRepository;
use SpeedPuzzling\Web\Services\ArtistResolver;
use SpeedPuzzling\Web\Value\ArtistChoices;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * The add form's artists of a new puzzle (docs/features/artists/README.md "P3"). Whatever does not fit - the puzzle
 * is approved, somebody else's, kept secret, has artists already, more than Puzzle::MAX_ARTISTS were sent - is left
 * as it is without a word: a resend of the form is routine and a crafted request gets nothing. Only a value that can
 * not become an artist (an id of no artist, a name too long) is refused, before anything is changed.
 */
#[AsMessageHandler]
readonly final class SetNewPuzzleArtistsHandler
{
    public function __construct(
        private PuzzleRepository $puzzleRepository,
        private PlayerRepository $playerRepository,
        private ArtistResolver $artistResolver,
        private IsPuzzleKeptSecret $isPuzzleKeptSecret,
        private ClockInterface $clock,
    ) {
    }

    /**
     * @throws InvalidPuzzleValues
     * @throws PlayerNotFound
     */
    public function __invoke(SetNewPuzzleArtists $message): void
    {
        $choices = ArtistChoices::fromSubmitted($message->artists);

        if ($choices->isEmpty() || $choices->count() > Puzzle::MAX_ARTISTS) {
            return;
        }

        // Locked and read as it is now: the puzzle was saved by this request's AddPuzzle, a moderator may have
        // approved it since
        $puzzle = $this->puzzleRepository->findByIdsForUpdate([$message->puzzleId])[0] ?? null;

        if (
            $puzzle === null
            || $puzzle->approved
            || $puzzle->addedByUser?->id->toString() !== strtolower($message->playerId)
            || $puzzle->artistIds() !== []
            || $this->isPuzzleKeptSecret->byId($message->puzzleId)
        ) {
            return;
        }

        $this->artistResolver->assertResolvable($choices);
        $player = $this->playerRepository->get($message->playerId);

        $puzzle->changeArtists($this->artistResolver->resolve($choices, $player, $this->clock->now()));
    }
}
