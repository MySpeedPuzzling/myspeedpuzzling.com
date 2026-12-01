<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

use SpeedPuzzling\Web\Services\MessengerMiddleware\SerializedByLock;
use SpeedPuzzling\Web\Value\ArtistName;
use Symfony\Component\HttpFoundation\File\UploadedFile;

/**
 * The artist page's own details (docs/features/artists/README.md "P6"): photo, short bio, country, up to five links -
 * by a maintainer of the page, an admin or a moderator (ArtistEditVoter; the handler checks the editor again).
 * Under the artist tools' lock: a merge copies these details onto the survivor.
 */
readonly final class EditArtistProfile implements SerializedByLock
{
    /**
     * @param list<string> $links
     */
    public function __construct(
        public string $artistId,
        public string $editorPlayerId,
        public null|string $bio,
        public null|string $countryCode,
        public array $links,
        // A new photo - null keeps the current one (or removes it with $removePhoto)
        public null|UploadedFile $photo = null,
        public bool $removePhoto = false,
    ) {
    }

    public function lockKey(): string
    {
        return ArtistName::LOCK_KEY;
    }
}
