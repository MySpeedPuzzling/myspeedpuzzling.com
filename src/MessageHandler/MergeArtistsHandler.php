<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use SpeedPuzzling\Web\Exceptions\ArtistNotFound;
use SpeedPuzzling\Web\Exceptions\InvalidArtistChange;
use SpeedPuzzling\Web\Exceptions\PlayerNotFound;
use SpeedPuzzling\Web\Message\MergeArtists;
use SpeedPuzzling\Web\Repository\ArtistRepository;
use SpeedPuzzling\Web\Repository\PlayerRepository;
use SpeedPuzzling\Web\Services\ArtistMerger;
use SpeedPuzzling\Web\Services\PuzzleModerationDecisionRecorder;
use SpeedPuzzling\Web\Value\PuzzleModerationAction;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * Folds a duplicate artist into another one (ArtistMerger) and records one artist_merged decision - the only trace of
 * the duplicate afterwards.
 */
#[AsMessageHandler]
readonly final class MergeArtistsHandler
{
    public function __construct(
        private ArtistRepository $artistRepository,
        private PlayerRepository $playerRepository,
        private ArtistMerger $artistMerger,
        private PuzzleModerationDecisionRecorder $puzzleModerationDecisionRecorder,
    ) {
    }

    /**
     * @throws ArtistNotFound
     * @throws PlayerNotFound
     * @throws InvalidArtistChange
     */
    public function __invoke(MergeArtists $message): void
    {
        $duplicate = $this->artistRepository->get($message->artistId);
        $moderator = $this->playerRepository->get($message->moderatorId);

        try {
            $into = $this->artistRepository->get($message->intoArtistId);
        } catch (ArtistNotFound) {
            throw new InvalidArtistChange('Pick the artist to merge into.');
        }

        if ($duplicate->id->equals($into->id)) {
            throw new InvalidArtistChange('An artist cannot be merged into itself.');
        }

        // Every puzzle it changes must be one whose lock the message holds
        $locked = array_map(strtolower(...), $message->puzzleIds);

        foreach ($this->artistRepository->puzzlesOf($duplicate) as $puzzle) {
            if (in_array(strtolower($puzzle->id->toString()), $locked, true) === false) {
                throw new InvalidArtistChange('A puzzle got this artist in the meantime - load the page again and merge once more.');
            }
        }

        $merged = $this->artistMerger->merge($duplicate, $into, $message->keepNames);

        $this->puzzleModerationDecisionRecorder->record(
            action: PuzzleModerationAction::ArtistMerged,
            decidedBy: $moderator,
            details: [
                'mergedArtistId' => $duplicate->id->toString(),
                'mergedArtistName' => $duplicate->name,
                'intoArtistId' => $into->id->toString(),
                'intoArtistName' => $into->name,
                'movedPuzzles' => $merged['movedPuzzles'],
                'movedProposals' => $merged['movedProposals'],
                'redirectedSlugs' => $merged['redirectedSlugs'],
                'keptNames' => $message->keepNames,
            ],
        );
    }
}
