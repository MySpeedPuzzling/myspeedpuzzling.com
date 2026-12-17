<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use League\Flysystem\FilesystemException;
use SpeedPuzzling\Web\Exceptions\PlayerAvatarUnreadable;
use SpeedPuzzling\Web\Exceptions\PlayerNotFound;
use SpeedPuzzling\Web\Message\ChangePlayerAvatar;
use SpeedPuzzling\Web\Repository\PlayerRepository;
use SpeedPuzzling\Web\Services\PlayerAvatarStorage;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler]
readonly final class ChangePlayerAvatarHandler
{
    public function __construct(
        private PlayerRepository $playerRepository,
        private PlayerAvatarStorage $avatarStorage,
    ) {
    }

    /**
     * @return string the new photo's path
     *
     * @throws PlayerNotFound
     * @throws PlayerAvatarUnreadable
     * @throws FilesystemException
     */
    public function __invoke(ChangePlayerAvatar $message): string
    {
        $player = $this->playerRepository->get($message->playerId);
        $path = $this->avatarStorage->store($player, $message->photo);
        $player->changeAvatar($path);

        return $path;
    }
}
