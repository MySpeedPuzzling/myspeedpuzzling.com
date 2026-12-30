<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\Unlisted;

use League\Flysystem\Filesystem;
use League\Flysystem\FilesystemException;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use SpeedPuzzling\Web\Services\OnlineRounds\OnlineMediaStores;
use SpeedPuzzling\Web\Services\OnlineRounds\S3QueryPresigner;
use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;
use SpeedPuzzling\Web\Value\CopyPhotoLimits;
use SpeedPuzzling\Web\Value\OnlineMediaStore;
use Symfony\Component\HttpFoundation\File\UploadedFile;

/**
 * THE way the picture of a player's unlisted puzzle reaches a browser (docs/features/data-import/unlisted-puzzles.md "Its
 * picture"): an address that is good for a quarter of an hour, straight from object storage, never through the images host -
 * the way of the photos of a player's copy (CopyPhotoUrls). **It takes no player id**: only a picture in the signed-in
 * player's own directory gets an address, whatever it is asked for. Every page that shows one answers `private, no-store`.
 */
readonly final class UnlistedPuzzlePictures
{
    public const int URL_SECONDS = 900;

    public function __construct(
        private RetrieveLoggedUserProfile $retrieveLoggedUserProfile,
        private S3QueryPresigner $presigner,
        private OnlineMediaStores $stores,
        private ClockInterface $clock,
        private Filesystem $filesystem,
        private LoggerInterface $logger,
    ) {
    }

    /**
     * Null without a picture, for a guest, and for a picture that is not the signed-in player's.
     */
    public function addressOf(null|string $path): null|string
    {
        if ($path === null || $this->isTheirs($path) === false) {
            return null;
        }

        return $this->presigner->presign(
            $this->stores->publicLocation(OnlineMediaStore::Primary),
            'GET',
            $path,
            [],
            $this->clock->now(),
            self::URL_SECONDS,
        );
    }

    /**
     * The picture as the photo of a form, for "Use my picture as this photo" - a temporary copy, the caller deletes it. Null
     * when it is not theirs or cannot be read.
     */
    public function asUpload(null|string $path): null|UploadedFile
    {
        if ($path === null || $this->isTheirs($path) === false) {
            return null;
        }

        try {
            $content = $this->filesystem->read($path);
        } catch (FilesystemException $exception) {
            // Without the path: it holds the player's id
            $this->logger->warning('The private picture of an unlisted puzzle could not be read.', ['exception' => $exception]);

            return null;
        }

        $copy = tempnam(sys_get_temp_dir(), 'own-picture-');

        if ($copy === false) {
            return null;
        }

        file_put_contents($copy, $content);

        return new UploadedFile($copy, 'picture.jpg', 'image/jpeg', UPLOAD_ERR_OK, test: true);
    }

    private function isTheirs(string $path): bool
    {
        $playerId = $this->retrieveLoggedUserProfile->getProfile()?->playerId;

        return $playerId !== null && str_starts_with($path, CopyPhotoLimits::directoryOf($playerId));
    }
}
