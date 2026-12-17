<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use ImagickException;
use League\Flysystem\Filesystem;
use League\Flysystem\FilesystemException;
use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Exceptions\PlayerAvatarUnreadable;
use SpeedPuzzling\Web\Exceptions\PlayerNotFound;
use SpeedPuzzling\Web\Message\ChangePlayerAvatar;
use SpeedPuzzling\Web\Repository\PlayerRepository;
use SpeedPuzzling\Web\Services\ImageOptimizer;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * Always a JPEG of at most MAX_SIZE px without metadata, whatever arrived: the square the browser cut out, or the whole
 * photo when that browser can not show it (a HEIC outside Safari) - every avatar shows its middle then. The file it
 * replaces is removed by the daily clean-up of orphaned avatars.
 */
#[AsMessageHandler]
readonly final class ChangePlayerAvatarHandler
{
    public const int MAX_SIZE = 800;
    private const int QUALITY = 90;

    public function __construct(
        private PlayerRepository $playerRepository,
        private Filesystem $filesystem,
        private ImageOptimizer $imageOptimizer,
        private ClockInterface $clock,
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

        try {
            $jpeg = $this->imageOptimizer->toJpeg($message->photo->getPathname(), self::MAX_SIZE, self::QUALITY);
        } catch (ImagickException $exception) {
            throw new PlayerAvatarUnreadable($exception);
        }

        $path = "avatars/{$player->id->toString()}-{$this->clock->now()->getTimestamp()}.jpg";
        $this->filesystem->write($path, $jpeg, ['mimetype' => 'image/jpeg']);

        $player->changeAvatar($path);

        return $path;
    }
}
