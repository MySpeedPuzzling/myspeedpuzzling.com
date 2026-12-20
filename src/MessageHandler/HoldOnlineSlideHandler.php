<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use SpeedPuzzling\Web\Message\HoldOnlineSlide;
use SpeedPuzzling\Web\Repository\OnlineSlideRepository;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * One slide's "Not before the start" set to what the host asked (venue-parts.md §3). The stage's read leaves a held
 * slide out until every round of the day started (OnlineStageView), so holding a slide that is on air takes it off the
 * participants' screens at once. An unknown id or another event's slide: nothing happens.
 */
#[AsMessageHandler]
readonly final class HoldOnlineSlideHandler
{
    public function __construct(
        private OnlineSlideRepository $onlineSlideRepository,
    ) {
    }

    public function __invoke(HoldOnlineSlide $message): void
    {
        $slide = $this->onlineSlideRepository->ofCompetitionById($message->competitionId, $message->slideId);

        if ($slide !== null) {
            $slide->notBeforeStart = $message->held;
        }
    }
}
