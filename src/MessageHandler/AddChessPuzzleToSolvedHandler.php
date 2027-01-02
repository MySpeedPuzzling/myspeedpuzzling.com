<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use LogicException;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\Player;
use SpeedPuzzling\Web\Entity\PuzzleChessGame;
use SpeedPuzzling\Web\Entity\PuzzleChessPlayer;
use SpeedPuzzling\Web\Exceptions\PuzzleChessGameCannotBeSolved;
use SpeedPuzzling\Web\Exceptions\PuzzleChessGameNotFound;
use SpeedPuzzling\Web\Exceptions\PuzzleNotFound;
use SpeedPuzzling\Web\Exceptions\PuzzleNotRevealedYet;
use SpeedPuzzling\Web\Message\AddChessPuzzleToSolved;
use SpeedPuzzling\Web\Message\AddPuzzleTracking;
use SpeedPuzzling\Web\Query\GetUserBlocks;
use SpeedPuzzling\Web\Repository\PlayerRepository;
use SpeedPuzzling\Web\Repository\PuzzleChessGameRepository;
use SpeedPuzzling\Web\Repository\PuzzleSolvingTimeRepository;
use SpeedPuzzling\Web\Services\Doctrine\IdLock;
use SpeedPuzzling\Web\Services\SecretPuzzleAccess;
use SpeedPuzzling\Web\Value\SolveDate;
use SpeedPuzzling\Web\Value\SolvingTimeSource;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Messenger\MessageBusInterface;

#[AsMessageHandler]
readonly final class AddChessPuzzleToSolvedHandler
{
    public function __construct(
        private IdLock $idLock,
        private PlayerRepository $playerRepository,
        private PuzzleChessGameRepository $gameRepository,
        private PuzzleSolvingTimeRepository $solvingTimeRepository,
        private SecretPuzzleAccess $secretPuzzleAccess,
        private GetUserBlocks $getUserBlocks,
        private MessageBusInterface $messageBus,
    ) {
    }

    /**
     * @throws PuzzleChessGameNotFound
     * @throws PuzzleChessGameCannotBeSolved
     */
    public function __invoke(AddChessPuzzleToSolved $message): void
    {
        $this->idLock->lockUntilCommit($message->gameId);
        $player = $this->playerRepository->getByUserIdCreateIfNotExists($message->userId);
        $game = $this->gameRepository->getPlayedBy($message->gameId, $player);

        // Two of them tapped, or one of them twice
        if ($game->solvedTime !== null) {
            return;
        }

        $others = $this->othersAsInputs($game, $player);

        if ($game->puzzle === null || $others === []) {
            throw new PuzzleChessGameCannotBeSolved();
        }

        try {
            $this->secretPuzzleAccess->assertPuzzleWritableBy($game->puzzle, $player->id->toString());
        } catch (PuzzleNotFound | PuzzleNotRevealedYet) {
            // It became a secret after the game. The page of the game has no button then, and says no more than that
            throw new PuzzleChessGameCannotBeSolved();
        }

        $trackingId = Uuid::uuid7();
        $this->messageBus->dispatch(new AddPuzzleTracking(
            trackingId: $trackingId,
            userId: $message->userId,
            puzzleId: $game->puzzle->id->toString(),
            comment: null,
            finishedPuzzlesPhoto: null,
            groupPlayers: $others,
            finishedAt: SolveDate::dayOf($game->endedAt, $player->timezone),
            // No value of its own: the release before this one could not read such a row
            createdVia: SolvingTimeSource::Form,
        ));

        $game->addedToSolved($this->solvingTimeRepository->findById($trackingId)
            ?? throw new LogicException('The result made of a game of puzzle chess was not found right after it was added.'));
    }

    /**
     * Who else played, as PuzzlersGrouping reads what is typed into the form: "#CODE" is an account, anything else a name. It splits at
     * commas and takes every "#" for an account, so a typed name loses both on this way. Somebody without a name cannot be written down.
     * A block since the game, either way: a guest, so that nothing comes to their account (as in an import, data-import/people.md)
     *
     * @return list<string>
     */
    private function othersAsInputs(PuzzleChessGame $game, Player $player): array
    {
        $inputs = [];
        $people = array_filter($this->gameRepository->people($game), static fn (PuzzleChessPlayer $person): bool => $person->player?->id->equals($player->id) !== true);
        $blocked = $this->getUserBlocks->blockedEitherWay($player->id->toString(), array_values(array_filter(array_map(static fn (PuzzleChessPlayer $person): null|string => $person->player?->id->toString(), $people))));

        foreach ($people as $person) {
            if ($person->player !== null && in_array($person->player->id->toString(), $blocked, true) === false) {
                $inputs[] = '#' . $person->player->code;

                continue;
            }

            $name = trim(ltrim((string) preg_replace('/[\s,]+/u', ' ', (string) $person->nameWithoutAccount()), '# '));

            if ($name !== '') {
                $inputs[] = $name;
            }
        }

        return $inputs;
    }
}
