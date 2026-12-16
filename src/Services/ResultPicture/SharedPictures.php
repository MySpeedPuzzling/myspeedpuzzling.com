<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\ResultPicture;

use Imagick;
use League\Flysystem\Filesystem;
use League\Flysystem\FilesystemException;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use SpeedPuzzling\Web\Services\Storage\ObjectStorageFailure;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

/**
 * A picture a player made in the picture editor, kept for a short while under an address of this site
 * (docs/features/result-picture.md "The temporary address"). The installed apps' `share` and `image-actions` bridges take
 * a path of the site and download it WITHOUT the WebView's cookies, so the address itself is the key: a random token, the
 * moment it ends and the server's signature over both.
 *
 * - Only a JPEG or PNG in a size the editor makes is taken, and it is drawn again here (no metadata, nothing hidden behind
 *   the picture) - the address can never serve anything else.
 * - It stops working after LIFETIME_SECONDS. The object lies under the photo stash's prefix, so PhotoStash::prune()
 *   (daily cron) removes it after a day - no table and no cron of its own.
 */
readonly final class SharedPictures
{
    public const int LIFETIME_SECONDS = 1800;
    public const int MAX_BYTES = 6 * 1024 * 1024;

    public const string TOKEN_PATTERN = '[0-9a-f]{32}';
    public const string EXPIRES_PATTERN = '[0-9]{10}';

    /** The prefix of PhotoStash - its prune walks everything below */
    private const string PREFIX = 'tmp-uploads/shared-pictures';

    private const int WIDTH = 1080;
    private const int MAX_HEIGHT = 1920;

    public function __construct(
        private Filesystem $filesystem,
        private ClockInterface $clock,
        private LoggerInterface $logger,
        private UrlGeneratorInterface $urlGenerator,
        private string $kernelSecret,
    ) {
    }

    /**
     * The picture's path on this site, or null when it is no picture of ours
     *
     * @throws FilesystemException
     */
    public function keep(string $content): null|string
    {
        $redrawn = $this->redraw($content);

        if ($redrawn === null) {
            return null;
        }

        [$picture, $extension] = $redrawn;
        $token = bin2hex(random_bytes(16));
        $expires = (string) ($this->clock->now()->getTimestamp() + self::LIFETIME_SECONDS);

        $this->filesystem->write(self::objectKey($token, $extension), $picture);

        return $this->urlGenerator->generate('shared_picture', [
            'token' => $token,
            'expires' => $expires,
            'signature' => $this->sign($token, $expires, $extension),
            'ext' => $extension,
        ]);
    }

    /**
     * Null: not our address, over, or the picture is gone
     */
    public function read(string $token, string $expires, string $signature, string $extension): null|string
    {
        if (
            hash_equals($this->sign($token, $expires, $extension), $signature) === false
            || (int) $expires < $this->clock->now()->getTimestamp()
        ) {
            return null;
        }

        try {
            return $this->filesystem->read(self::objectKey($token, $extension));
        } catch (FilesystemException $exception) {
            if (ObjectStorageFailure::isOutage($exception)) {
                $this->logger->warning('A shared picture could not be read', ['exception' => $exception]);
            }

            return null;
        }
    }

    /**
     * @return null|array{string, string} the picture and its extension
     */
    private function redraw(string $content): null|array
    {
        $isPng = str_starts_with($content, "\x89PNG\r\n\x1a\n");

        if (strlen($content) > self::MAX_BYTES || ($isPng === false && str_starts_with($content, "\xFF\xD8\xFF") === false)) {
            return null;
        }

        // The size is read from the header first: a small file that unpacks to a huge picture is never decoded
        $size = @getimagesizefromstring($content);

        if ($size === false || $size[0] !== self::WIDTH || $size[1] < 1 || $size[1] > self::MAX_HEIGHT) {
            return null;
        }

        $imagick = new Imagick();

        try {
            $imagick->readImageBlob($content, $isPng ? 'picture.png' : 'picture.jpg');
            $imagick->stripImage();
            $imagick->setImageFormat($isPng ? 'png' : 'jpeg');

            if ($isPng === false) {
                $imagick->setImageCompressionQuality(92);
            }

            return [$imagick->getImageBlob(), $isPng ? 'png' : 'jpg'];
        } catch (\ImagickException) {
            return null;
        } finally {
            $imagick->clear();
        }
    }

    private static function objectKey(string $token, string $extension): string
    {
        return self::PREFIX . '/' . $token . '.' . $extension;
    }

    private function sign(string $token, string $expires, string $extension): string
    {
        return substr(hash_hmac('sha256', implode('|', ['shared-picture', $token, $expires, $extension]), $this->kernelSecret), 0, 32);
    }
}
