<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use SpeedPuzzling\Web\Exceptions\ArtistNotFound;
use SpeedPuzzling\Web\Exceptions\InvalidArtistChange;
use SpeedPuzzling\Web\Exceptions\PlayerNotFound;
use SpeedPuzzling\Web\Message\DeleteArtist;
use SpeedPuzzling\Web\Repository\ArtistClaimRepository;
use SpeedPuzzling\Web\Repository\ArtistMaintainerRepository;
use SpeedPuzzling\Web\Repository\ArtistRepository;
use SpeedPuzzling\Web\Repository\PlayerRepository;
use SpeedPuzzling\Web\Services\PuzzleModerationDecisionRecorder;
use SpeedPuzzling\Web\Value\PuzzleModerationAction;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * Deletes an artist no puzzle has - secret puzzles included (docs/features/artists/README.md "Moderator tools"). One
 * with puzzles is refused: merge it into the right artist instead. Its old slugs go with it. Records an
 * artist_deleted decision - the only trace of it afterwards.
 */
#[AsMessageHandler]
readonly final class DeleteArtistHandler
{
    public function __construct(
        private ArtistRepository $artistRepository,
        private PlayerRepository $playerRepository,
        private PuzzleModerationDecisionRecorder $puzzleModerationDecisionRecorder,
        private ArtistMaintainerRepository $artistMaintainerRepository,
        private ArtistClaimRepository $artistClaimRepository,
    ) {
    }

    /**
     * @throws ArtistNotFound
     * @throws PlayerNotFound
     * @throws InvalidArtistChange
     */
    public function __invoke(DeleteArtist $message): void
    {
        $artist = $this->artistRepository->get($message->artistId);
        $moderator = $this->playerRepository->get($message->moderatorId);

        if ($this->artistRepository->puzzlesOf($artist) !== []) {
            throw new InvalidArtistChange('Puzzles still have this artist - merge it into the right artist instead.');
        }

        // A page somebody looks after (or asked to) is not unused, even without puzzles - an approved request of a new
        // page makes exactly such an artist (P6)
        if ($this->artistMaintainerRepository->ofArtist($artist) !== []) {
            throw new InvalidArtistChange('Players look after this artist\'s page - an admin removes them first (Artist claims), or merge it into the right artist.');
        }

        foreach ($this->artistClaimRepository->ofArtist($artist) as $claim) {
            if ($claim->isPending()) {
                throw new InvalidArtistChange('A player\'s claim of this artist\'s page waits for an admin - decide it first, or merge the artist into the right one.');
            }
        }

        $this->artistRepository->delete($artist);

        $this->puzzleModerationDecisionRecorder->record(
            action: PuzzleModerationAction::ArtistDeleted,
            decidedBy: $moderator,
            details: [
                'artistId' => $artist->id->toString(),
                'artistName' => $artist->name,
                'slug' => $artist->slug,
            ],
        );
    }
}
