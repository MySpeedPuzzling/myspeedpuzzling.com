<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use Psr\Clock\ClockInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\Player;
use SpeedPuzzling\Web\Entity\Puzzle;
use SpeedPuzzling\Web\Entity\PuzzleChessGame;
use SpeedPuzzling\Web\Entity\PuzzleChessPlayer;
use SpeedPuzzling\Web\Exceptions\PuzzleChessGameIdTaken;
use SpeedPuzzling\Web\Exceptions\PuzzleChessGameRefused;
use SpeedPuzzling\Web\Exceptions\PuzzleNotFound;
use SpeedPuzzling\Web\Message\SavePuzzleChessGame;
use SpeedPuzzling\Web\Query\GetUserBlocks;
use SpeedPuzzling\Web\Repository\PlayerRepository;
use SpeedPuzzling\Web\Repository\PuzzleChessGameRepository;
use SpeedPuzzling\Web\Repository\PuzzleRepository;
use SpeedPuzzling\Web\Results\PuzzleChess\PuzzleChessSaveOutcome;
use SpeedPuzzling\Web\Services\Doctrine\IdLock;
use SpeedPuzzling\Web\Services\SecretPuzzleAccess;
use SpeedPuzzling\Web\Value\PuzzleChess\FinishedPuzzleChessGame;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler]
readonly final class SavePuzzleChessGameHandler
{
    // The page throws a game away after this time
    private const string OLDEST = '-30 days';
    // A phone's clock may be fast
    private const string MOST_AHEAD = '+1 day';

    public function __construct(
        private IdLock $idLock,
        private PlayerRepository $playerRepository,
        private PuzzleRepository $puzzleRepository,
        private PuzzleChessGameRepository $gameRepository,
        private SecretPuzzleAccess $secretPuzzleAccess,
        private GetUserBlocks $getUserBlocks,
        private ClockInterface $clock,
    ) {
    }

    /**
     * @throws PuzzleChessGameIdTaken
     * @throws PuzzleChessGameRefused
     */
    public function __invoke(SavePuzzleChessGame $message): PuzzleChessSaveOutcome
    {
        $sent = $message->game;
        // First: the same game sent twice at once waits here, then finds the row
        $this->idLock->lockUntilCommit($sent->id);

        $player = $this->playerRepository->getByUserIdCreateIfNotExists($message->userId);
        $existing = $this->gameRepository->find($sent->id);

        if ($existing !== null) {
            if ($existing->isSavedBy($player) === false || $existing->hasRecord($sent->record) === false) {
                throw new PuzzleChessGameIdTaken();
            }

            return new PuzzleChessSaveOutcome(isPuzzleLeftOut: $sent->puzzleId !== null && $existing->puzzle === null);
        }

        $now = $this->clock->now();
        $startedAt = $sent->record->startedAt();

        if ($startedAt < $now->modify(self::OLDEST) || $startedAt > $now->modify(self::MOST_AHEAD)) {
            throw new PuzzleChessGameRefused('moment');
        }

        $startedAt = min($startedAt, $now);
        $puzzle = $this->puzzle($sent, $player);

        $game = new PuzzleChessGame(
            id: $sent->id,
            savedBy: $player,
            puzzle: $puzzle,
            startedAt: $startedAt,
            // Only for the day: how long they played comes from the taps
            endedAt: max($startedAt, min($sent->record->endedAt(), $now)),
            savedAt: $now,
            record: $sent->record,
        );
        $this->gameRepository->save($game);
        $this->addPeople($game, $sent, $player);

        return new PuzzleChessSaveOutcome(isPuzzleLeftOut: $sent->puzzleId !== null && $puzzle === null);
    }

    private function puzzle(FinishedPuzzleChessGame $sent, Player $player): null|Puzzle
    {
        if ($sent->puzzleId === null) {
            return null;
        }

        try {
            $puzzle = $this->puzzleRepository->get($sent->puzzleId);
            $this->secretPuzzleAccess->assertPuzzleUsableBy($puzzle, $player->id->toString());
        } catch (PuzzleNotFound) {
            // The game is worth more than its puzzle, and the phone could do nothing about it
            return null;
        }

        return $puzzle;
    }

    private function addPeople(PuzzleChessGame $game, FinishedPuzzleChessGame $sent, Player $savedBy): void
    {
        $accounts = $this->playerRepository->findByIds(array_values(array_filter(array_column([...$sent->sides[0], ...$sent->sides[1]], 'playerId'))));

        if (isset($accounts[$savedBy->id->toString()]) === false) {
            throw new PuzzleChessGameRefused('not_theirs');
        }

        $blocked = $this->getUserBlocks->blockedEitherWay($savedBy->id->toString(), array_keys($accounts));

        foreach ($sent->sides as $side => $people) {
            foreach ($people as $position => $seat) {
                // An account deleted since the game, or a block between the two: what the phone called them stays, and nobody is told why
                $account = $seat->playerId !== null && in_array($seat->playerId, $blocked, true) === false ? $accounts[$seat->playerId] ?? null : null;

                $this->gameRepository->save(new PuzzleChessPlayer(
                    id: Uuid::uuid7(),
                    game: $game,
                    side: $side,
                    position: $position,
                    player: $account,
                    guestName: $account === null ? $seat->name : null,
                ));
            }
        }
    }
}
