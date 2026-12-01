<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use League\Flysystem\Filesystem;
use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Entity\Artist;
use SpeedPuzzling\Web\Exceptions\ArtistNotFound;
use SpeedPuzzling\Web\Exceptions\InvalidArtistProfile;
use SpeedPuzzling\Web\Message\EditArtistProfile;
use SpeedPuzzling\Web\Repository\ArtistMaintainerRepository;
use SpeedPuzzling\Web\Repository\ArtistRepository;
use SpeedPuzzling\Web\Repository\PlayerRepository;
use SpeedPuzzling\Web\Services\ImageOptimizer;
use SpeedPuzzling\Web\Value\ArtistProfileLinks;
use SpeedPuzzling\Web\Value\CountryCode;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * Saves an artist page's own details (docs/features/artists/README.md "P6") - its maintainers, admins and moderators
 * (the same rule as ArtistEditVoter, checked again here). Everything is checked before the photo is stored; a new
 * photo is optimised (EXIF stripped) and stored under a new key `artists/{id}-{timestamp}.{ext}` like an
 * organization's logo - the old file stays for the stored-files cleanup (GetStoredFileReferences).
 */
#[AsMessageHandler]
readonly final class EditArtistProfileHandler
{
    public function __construct(
        private ArtistRepository $artistRepository,
        private ArtistMaintainerRepository $artistMaintainerRepository,
        private PlayerRepository $playerRepository,
        private Filesystem $filesystem,
        private ImageOptimizer $imageOptimizer,
        private ClockInterface $clock,
    ) {
    }

    /**
     * @throws ArtistNotFound
     * @throws InvalidArtistProfile
     */
    public function __invoke(EditArtistProfile $message): void
    {
        $artist = $this->artistRepository->get($message->artistId);
        $editor = $this->playerRepository->get($message->editorPlayerId);

        if ($editor->isAdmin === false && $editor->isModerator() === false && $this->artistMaintainerRepository->find($artist, $editor) === null) {
            throw new InvalidArtistProfile(InvalidArtistProfile::NOT_ALLOWED);
        }

        $bio = trim(str_replace("\r\n", "\n", (string) $message->bio));

        if (mb_strlen($bio) > Artist::MAX_BIO_LENGTH) {
            throw new InvalidArtistProfile(InvalidArtistProfile::BIO_TOO_LONG);
        }

        $country = null;

        if ($message->countryCode !== null && $message->countryCode !== '') {
            $country = CountryCode::fromCode($message->countryCode) ?? throw new InvalidArtistProfile(InvalidArtistProfile::UNKNOWN_COUNTRY);
        }

        $links = ArtistProfileLinks::fromList($message->links);

        $now = $this->clock->now();
        $photo = $message->removePhoto ? null : $artist->photo;

        if ($message->photo !== null) {
            $extension = $message->photo->guessExtension() ?? 'jpg';
            $photo = "artists/{$artist->id->toString()}-{$now->getTimestamp()}.{$extension}";

            $this->imageOptimizer->optimize($message->photo->getPathname());

            $stream = fopen($message->photo->getPathname(), 'rb');
            $this->filesystem->writeStream($photo, $stream);

            if (is_resource($stream)) {
                fclose($stream);
            }
        }

        $artist->editProfile(
            photo: $photo,
            bio: $bio !== '' ? $bio : null,
            countryCode: $country?->name,
            links: $links,
            now: $now,
        );
    }
}
