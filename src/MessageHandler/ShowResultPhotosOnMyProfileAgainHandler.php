<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use SpeedPuzzling\Web\Exceptions\PlayerNotFound;
use SpeedPuzzling\Web\Exceptions\PuzzleSolvingTimeNotFound;
use SpeedPuzzling\Web\Message\ShowResultPhotosOnMyProfileAgain;
use SpeedPuzzling\Web\Repository\PlayerRepository;
use SpeedPuzzling\Web\Repository\ProfileHiddenResultPhotosRepository;
use SpeedPuzzling\Web\Repository\PuzzleSolvingTimeRepository;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * Removes the member's hide (docs/features/result-photos.md "Hide from my profile"); nothing hidden = nothing changes.
 * No rule check: anybody may remove their own row, whatever happened to the result meanwhile.
 */
#[AsMessageHandler]
readonly final class ShowResultPhotosOnMyProfileAgainHandler
{
    public function __construct(
        private PlayerRepository $playerRepository,
        private PuzzleSolvingTimeRepository $puzzleSolvingTimeRepository,
        private ProfileHiddenResultPhotosRepository $profileHiddenResultPhotosRepository,
    ) {
    }

    /**
     * @throws PlayerNotFound
     * @throws PuzzleSolvingTimeNotFound
     */
    public function __invoke(ShowResultPhotosOnMyProfileAgain $message): void
    {
        $player = $this->playerRepository->get($message->playerId);
        $result = $this->puzzleSolvingTimeRepository->get($message->resultId);
        $hidden = $this->profileHiddenResultPhotosRepository->findOne($player, $result);

        if ($hidden !== null) {
            $this->profileHiddenResultPhotosRepository->delete($hidden);
        }
    }
}
