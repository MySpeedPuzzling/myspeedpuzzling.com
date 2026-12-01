<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use SpeedPuzzling\Web\Exceptions\ArtistNotFound;
use SpeedPuzzling\Web\Exceptions\InvalidArtistChange;
use SpeedPuzzling\Web\Exceptions\PlayerNotFound;
use SpeedPuzzling\Web\Message\DeleteArtist;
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
