<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use SpeedPuzzling\Web\Exceptions\PuzzleSolvingTimeNotFound;
use SpeedPuzzling\Web\Message\RefreshResultInFeed;
use SpeedPuzzling\Web\Repository\FeedEventRepository;
use SpeedPuzzling\Web\Repository\PuzzleSolvingTimeRepository;
use SpeedPuzzling\Web\Services\HomeFeed\FeedResultRows;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * An edited result: its existing feed row gets facts, weight, pieces, participants and country again, as of the
 * result's original moment. Never creates a row - a claimed imported result stays out of the feed. A result that no
 * longer belongs (turned unfinished, became a relay leg, its solve date moved more than a week back) loses its row.
 */
#[AsMessageHandler]
readonly final class RefreshResultInFeedHandler
{
    public function __construct(
        private PuzzleSolvingTimeRepository $puzzleSolvingTimeRepository,
        private FeedEventRepository $feedEventRepository,
        private FeedResultRows $feedResultRows,
    ) {
    }

    public function __invoke(RefreshResultInFeed $message): void
    {
        $feedEvent = $this->feedEventRepository->findByDedupeKey(FeedResultRows::dedupeKey($message->solvingTimeId));

        if ($feedEvent === null) {
            return;
        }

        try {
            $solvingTime = $this->puzzleSolvingTimeRepository->get($message->solvingTimeId);
        } catch (PuzzleSolvingTimeNotFound) {
            return;
        }

        if ($this->feedResultRows->belongsInFeed($solvingTime) === false) {
            $this->feedEventRepository->delete($feedEvent);

            return;
        }

        $this->feedResultRows->refresh($feedEvent, $solvingTime);
    }
}
