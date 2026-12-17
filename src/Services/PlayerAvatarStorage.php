<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services;

use ImagickException;
use League\Flysystem\Filesystem;
use League\Flysystem\FilesystemException;
use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Entity\Player;
use SpeedPuzzling\Web\Exceptions\PlayerAvatarUnreadable;
use Symfony\Component\HttpFoundation\File\UploadedFile;

/**
 * Stores a player's photo, always as a JPEG of at most MAX_SIZE px without metadata, whatever arrived: the square the
 * browser cut out ("Position your photo"), or a whole photo (a browser that can not show it, a page without a script) -
 * every avatar shows its middle then. The file it replaces is removed by the daily clean-up of orphaned avatars.
 */
readonly final class PlayerAvatarStorage
{
    public const int MAX_SIZE = 800;
    private const int QUALITY = 90;

    public function __construct(
        private Filesystem $filesystem,
        private ImageOptimizer $imageOptimizer,
        private ClockInterface $clock,
    ) {
    }

    /**
     * @return string the stored photo's path
     *
     * @throws PlayerAvatarUnreadable
     * @throws FilesystemException
     */
    public function store(Player $player, UploadedFile $photo): string
    {
        try {
            $jpeg = $this->imageOptimizer->toJpeg($photo->getPathname(), self::MAX_SIZE, self::QUALITY);
        } catch (ImagickException $exception) {
            throw new PlayerAvatarUnreadable($exception);
        }

        $path = "avatars/{$player->id->toString()}-{$this->clock->now()->getTimestamp()}.jpg";
        $this->filesystem->write($path, $jpeg, ['mimetype' => 'image/jpeg']);

        return $path;
    }
}
