<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\ResultPhotos;

use League\Flysystem\Filesystem;
use Psr\Log\LoggerInterface;
use SpeedPuzzling\Web\Results\SolvedPuzzleDetail;
use SpeedPuzzling\Web\Services\PhotoStash\PhotoStash;
use SpeedPuzzling\Web\Value\ResultPhotoRef;
use SpeedPuzzling\Web\Value\ResultPhotoRefKind;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\Request;

/**
 * "Edit time" adds a bag nobody had yet: its picture is the first photo the result has after the save - sent with the form,
 * uploaded before it, or stored with the result already (docs/features/bag-question.md).
 */
readonly final class PhotoForNewBag
{
    public function __construct(
        private PhotoStash $photoStash,
        private Filesystem $filesystem,
        private LoggerInterface $logger,
    ) {
    }

    /**
     * A file of its own, which the caller deletes: AddPuzzleHandler changes it in place. Null = there is no photo.
     */
    public function of(Request $request, null|UploadedFile $sent, SolvedPuzzleDetail $result, string $playerId): null|UploadedFile
    {
        if ($sent !== null) {
            return self::file($sent->getClientOriginalName(), static fn (string $path): bool => copy($sent->getPathname(), $path));
        }

        $stored = array_values(array_filter([$result->finishedPuzzlePhoto, ...$result->extraPhotos], is_string(...)));

        // Without the photo row (no script) the result keeps what it has
        foreach (ResultPhotoRef::listFrom($request->request->all()) ?? array_map(ResultPhotoRef::stored(...), $stored) as $ref) {
            $photo = match (true) {
                $ref->value === null => null,
                $ref->kind === ResultPhotoRefKind::Upload => $this->uploaded($ref->value, $playerId),
                in_array($ref->value, $stored, true) => $this->stored($ref->value),
                default => null,
            };

            if ($photo !== null) {
                return $photo;
            }
        }

        return null;
    }

    private function uploaded(string $token, string $playerId): null|UploadedFile
    {
        $photo = $this->photoStash->restore($token, $playerId);

        return $photo === null ? null : self::file($photo->getClientOriginalName(), static fn (string $path): bool => copy($photo->getPathname(), $path));
    }

    private function stored(string $photo): null|UploadedFile
    {
        try {
            $stream = $this->filesystem->readStream($photo);

            return self::file(basename($photo), static fn (string $path): bool => file_put_contents($path, $stream) !== false);
        } catch (\Throwable $exception) {
            $this->logger->warning('The photo of a result could not be read for a new bag', ['photo' => $photo, 'exception' => $exception]);

            return null;
        }
    }

    /**
     * @param callable(string): bool $write
     */
    private static function file(string $name, callable $write): null|UploadedFile
    {
        $path = tempnam(sys_get_temp_dir(), 'bag-photo-');

        if ($path === false) {
            return null;
        }

        if ($write($path) === false) {
            unlink($path);

            return null;
        }

        return new UploadedFile($path, $name, null, UPLOAD_ERR_OK, test: true);
    }
}
