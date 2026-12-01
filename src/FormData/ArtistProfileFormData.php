<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\FormData;

use SpeedPuzzling\Web\Entity\Artist;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\Validator\Constraints as Assert;

/**
 * An artist page's own details (ArtistProfileFormType, docs/features/artists/README.md "P6") - the links are checked
 * by the form type against the page's link rule (ArtistProfileLinks), the handler checks everything again.
 */
final class ArtistProfileFormData
{
    /**
     * @param list<string> $links
     */
    public function __construct(
        public null|UploadedFile $photo = null,
        public bool $removePhoto = false,
        #[Assert\Length(max: Artist::MAX_BIO_LENGTH)]
        public null|string $bio = null,
        public null|string $countryCode = null,
        public array $links = [],
    ) {
    }

    public static function fromArtist(Artist $artist): self
    {
        return new self(
            bio: $artist->bio,
            countryCode: $artist->countryCode,
            links: array_values(array_filter($artist->links, is_string(...))),
        );
    }
}
