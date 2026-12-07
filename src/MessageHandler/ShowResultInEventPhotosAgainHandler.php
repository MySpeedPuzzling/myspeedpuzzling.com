<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use SpeedPuzzling\Web\Exceptions\CompetitionNotFound;
use SpeedPuzzling\Web\Exceptions\EventPhotosNotManageable;
use SpeedPuzzling\Web\Exceptions\PlayerNotFound;
use SpeedPuzzling\Web\Exceptions\PuzzleSolvingTimeNotFound;
use SpeedPuzzling\Web\Message\ShowResultInEventPhotosAgain;
use SpeedPuzzling\Web\Repository\CompetitionRepository;
use SpeedPuzzling\Web\Repository\EventHiddenResultRepository;
use SpeedPuzzling\Web\Repository\PlayerRepository;
use SpeedPuzzling\Web\Repository\PuzzleSolvingTimeRepository;
use SpeedPuzzling\Web\Services\EventPhotos\EventPhotosManagement;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * Takes the team's hide of a shared finish back (docs/features/galleries.md §4.2) - nothing to take back changes nothing
 */
#[AsMessageHandler]
readonly final class ShowResultInEventPhotosAgainHandler
{
    public function __construct(
        private CompetitionRepository $competitionRepository,
        private PlayerRepository $playerRepository,
        private PuzzleSolvingTimeRepository $puzzleSolvingTimeRepository,
        private EventHiddenResultRepository $eventHiddenResultRepository,
        private EventPhotosManagement $eventPhotosManagement,
    ) {
    }

    /**
     * @throws CompetitionNotFound
     * @throws PlayerNotFound
     * @throws PuzzleSolvingTimeNotFound
     * @throws EventPhotosNotManageable
     */
    public function __invoke(ShowResultInEventPhotosAgain $message): void
    {
        $competition = $this->competitionRepository->get($message->competitionId);
        $player = $this->playerRepository->get($message->playerId);
        $result = $this->puzzleSolvingTimeRepository->get($message->resultId);

        $this->eventPhotosManagement->assertManages($player, $competition);
        $this->eventPhotosManagement->assertResultOf($result, $competition);

        $hidden = $this->eventHiddenResultRepository->findOne($competition, $result);

        if ($hidden !== null) {
            $this->eventHiddenResultRepository->delete($hidden);
        }
    }
}
