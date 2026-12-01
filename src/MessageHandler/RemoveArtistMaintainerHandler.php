<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use SpeedPuzzling\Web\Exceptions\ArtistNotFound;
use SpeedPuzzling\Web\Exceptions\InvalidArtistProfile;
use SpeedPuzzling\Web\Message\RemoveArtistMaintainer;
use SpeedPuzzling\Web\Repository\ArtistMaintainerRepository;
use SpeedPuzzling\Web\Repository\ArtistRepository;
use SpeedPuzzling\Web\Repository\PlayerRepository;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * A maintainer leaves an artist page, or an admin removes one (docs/features/artists/README.md "P6") - nobody else.
 * Not a maintainer (any more) = nothing to do.
 */
#[AsMessageHandler]
readonly final class RemoveArtistMaintainerHandler
{
    public function __construct(
        private ArtistRepository $artistRepository,
        private ArtistMaintainerRepository $artistMaintainerRepository,
        private PlayerRepository $playerRepository,
    ) {
    }

    /**
     * @throws ArtistNotFound
     * @throws InvalidArtistProfile
     */
    public function __invoke(RemoveArtistMaintainer $message): void
    {
        $artist = $this->artistRepository->get($message->artistId);
        $player = $this->playerRepository->get($message->playerId);
        $removedBy = $this->playerRepository->get($message->removedByPlayerId);

        if ($removedBy->isAdmin === false && $removedBy->id->equals($player->id) === false) {
            throw new InvalidArtistProfile(InvalidArtistProfile::NOT_ALLOWED);
        }

        $maintainer = $this->artistMaintainerRepository->find($artist, $player);

        if ($maintainer !== null) {
            $this->artistMaintainerRepository->delete($maintainer);
        }
    }
}
