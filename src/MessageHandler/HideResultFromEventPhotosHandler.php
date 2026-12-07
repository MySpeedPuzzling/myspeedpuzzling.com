<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use Psr\Clock\ClockInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\EventHiddenResult;
use SpeedPuzzling\Web\Exceptions\CompetitionNotFound;
use SpeedPuzzling\Web\Exceptions\EventPhotosNotManageable;
use SpeedPuzzling\Web\Exceptions\PlayerNotFound;
use SpeedPuzzling\Web\Exceptions\PuzzleSolvingTimeNotFound;
use SpeedPuzzling\Web\Message\HideResultFromEventPhotos;
use SpeedPuzzling\Web\Repository\CompetitionRepository;
use SpeedPuzzling\Web\Repository\EventHiddenResultRepository;
use SpeedPuzzling\Web\Repository\PlayerRepository;
use SpeedPuzzling\Web\Repository\PuzzleSolvingTimeRepository;
use SpeedPuzzling\Web\Services\EventPhotos\EventPhotosManagement;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * Hides a shared finish from the event's Community photos (docs/features/galleries.md §4.2): one event_hidden_result
 * row; the result and its switch are untouched. Hiding a hidden finish again changes nothing.
 */
#[AsMessageHandler]
readonly final class HideResultFromEventPhotosHandler
{
    public function __construct(
        private CompetitionRepository $competitionRepository,
        private PlayerRepository $playerRepository,
        private PuzzleSolvingTimeRepository $puzzleSolvingTimeRepository,
        private EventHiddenResultRepository $eventHiddenResultRepository,
        private EventPhotosManagement $eventPhotosManagement,
        private ClockInterface $clock,
    ) {
    }

    /**
     * @throws CompetitionNotFound
     * @throws PlayerNotFound
     * @throws PuzzleSolvingTimeNotFound
     * @throws EventPhotosNotManageable
     */
    public function __invoke(HideResultFromEventPhotos $message): void
    {
        $competition = $this->competitionRepository->get($message->competitionId);
        $player = $this->playerRepository->get($message->playerId);
        $result = $this->puzzleSolvingTimeRepository->get($message->resultId);

        $this->eventPhotosManagement->assertManages($player, $competition);
        $this->eventPhotosManagement->assertResultOf($result, $competition);

        if ($this->eventHiddenResultRepository->findOne($competition, $result) !== null) {
            return;
        }

        $this->eventHiddenResultRepository->save(new EventHiddenResult(
            id: Uuid::uuid7(),
            competition: $competition,
            puzzleSolvingTime: $result,
            hiddenBy: $player,
            hiddenAt: $this->clock->now(),
        ));
    }
}
