<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Message\RemoveOnlineSlide;
use SpeedPuzzling\Web\Repository\OnlineSlideRepository;
use SpeedPuzzling\Web\Repository\OnlineStageRepository;
use SpeedPuzzling\Web\Repository\PlayerRepository;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * A slide deleted (venue-parts.md §3): off every stage of the event at once (a new number there), the row gone; its file
 * is swept by the daily PruneOnlineSlides - deleting it here would lose the picture of a row a rollback keeps.
 * An unknown id or another event's slide: nothing happens.
 */
#[AsMessageHandler]
readonly final class RemoveOnlineSlideHandler
{
    public function __construct(
        private OnlineSlideRepository $onlineSlideRepository,
        private PlayerRepository $playerRepository,
        private OnlineStageRepository $onlineStageRepository,
        private ClockInterface $clock,
    ) {
    }

    public function __invoke(RemoveOnlineSlide $message): void
    {
        $slide = $this->onlineSlideRepository->ofCompetitionById($message->competitionId, $message->slideId);

        if ($slide === null) {
            return;
        }

        $stages = $this->onlineStageRepository->showingSlide($slide);
        $player = $this->playerRepository->get($message->playerId);

        foreach ($stages as $stage) {
            $stage->slide = null;
            $stage->changed($player, $this->clock->now());
        }

        $this->onlineSlideRepository->delete($slide);
    }
}
