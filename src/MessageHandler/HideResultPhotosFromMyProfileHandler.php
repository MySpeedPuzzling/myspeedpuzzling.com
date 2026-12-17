<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use Psr\Clock\ClockInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\ProfileHiddenResultPhotos;
use SpeedPuzzling\Web\Exceptions\NotATeammatesResult;
use SpeedPuzzling\Web\Exceptions\PlayerNotFound;
use SpeedPuzzling\Web\Exceptions\PuzzleSolvingTimeNotFound;
use SpeedPuzzling\Web\Message\HideResultPhotosFromMyProfile;
use SpeedPuzzling\Web\Repository\PlayerRepository;
use SpeedPuzzling\Web\Repository\ProfileHiddenResultPhotosRepository;
use SpeedPuzzling\Web\Repository\PuzzleSolvingTimeRepository;
use SpeedPuzzling\Web\Services\ResultPhotos\ProfileHiddenResultPhotosRule;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * One profile_hidden_result_photos row (docs/features/result-photos.md "Hide from my profile"); hiding a hidden result
 * again changes nothing
 */
#[AsMessageHandler]
readonly final class HideResultPhotosFromMyProfileHandler
{
    public function __construct(
        private PlayerRepository $playerRepository,
        private PuzzleSolvingTimeRepository $puzzleSolvingTimeRepository,
        private ProfileHiddenResultPhotosRepository $profileHiddenResultPhotosRepository,
        private ClockInterface $clock,
    ) {
    }

    /**
     * @throws PlayerNotFound
     * @throws PuzzleSolvingTimeNotFound
     * @throws NotATeammatesResult
     */
    public function __invoke(HideResultPhotosFromMyProfile $message): void
    {
        $player = $this->playerRepository->get($message->playerId);
        $result = $this->puzzleSolvingTimeRepository->get($message->resultId);

        ProfileHiddenResultPhotosRule::assertMayHide($player, $result);

        if ($this->profileHiddenResultPhotosRepository->findOne($player, $result) !== null) {
            return;
        }

        $this->profileHiddenResultPhotosRepository->save(new ProfileHiddenResultPhotos(
            id: Uuid::uuid7(),
            player: $player,
            puzzleSolvingTime: $result,
            hiddenAt: $this->clock->now(),
        ));
    }
}
