<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\Stage;

use SpeedPuzzling\Web\Repository\OnlineStageRepository;
use SpeedPuzzling\Web\Value\LoungeDay;

/**
 * Who stands on the day's Stage now (StageGuests) - read before voices of the lounge go: the Stage is a room of its own, so
 * its guests keep theirs (ChangeOnlineLoungeHandler, ChangeLoungeOpensHandler)
 */
final readonly class StageGuestsStanding
{
    public function __construct(
        private OnlineStageRepository $onlineStageRepository,
        private StageGuests $stageGuests,
    ) {
    }

    /**
     * Two statements at most - one while nobody was asked to the stage
     *
     * @return list<string> lower-case participant ids
     */
    public function of(LoungeDay $day): array
    {
        $stage = $this->onlineStageRepository->ofDay($day->competitionId, StageDays::dateOf($day));
        $asked = $stage === null ? [] : StageSpotlight::participantsOf($stage->spotlight());

        return $asked === [] ? [] : $this->stageGuests->shownAmong($day, $asked);
    }
}
