<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use SpeedPuzzling\Web\Message\DeleteOnlineSlidesOfCompetitions;
use SpeedPuzzling\Web\Repository\OnlineSlideRepository;
use SpeedPuzzling\Web\Repository\OnlineStageRepository;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * The stages and slides of events over for good go (venue-parts.md §3 "Data") - at most 60 slides and a stage per day
 * of each, loaded and removed one by one. Returns how many slides went.
 */
#[AsMessageHandler]
readonly final class DeleteOnlineSlidesOfCompetitionsHandler
{
    public function __construct(
        private OnlineSlideRepository $onlineSlideRepository,
        private OnlineStageRepository $onlineStageRepository,
    ) {
    }

    public function __invoke(DeleteOnlineSlidesOfCompetitions $message): int
    {
        $slides = 0;

        foreach ($message->competitionIds as $competitionId) {
            foreach ($this->onlineStageRepository->ofCompetition($competitionId) as $stage) {
                $this->onlineStageRepository->delete($stage);
            }

            foreach ($this->onlineSlideRepository->ofCompetition($competitionId) as $slide) {
                $this->onlineSlideRepository->delete($slide);
                $slides++;
            }
        }

        return $slides;
    }
}
