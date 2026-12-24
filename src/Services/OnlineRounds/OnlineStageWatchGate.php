<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\OnlineRounds;

use SpeedPuzzling\Web\Exceptions\CompetitionNotFound;
use SpeedPuzzling\Web\Exceptions\DraftNotVisible;
use SpeedPuzzling\Web\Exceptions\StageWatchDayNotFound;
use SpeedPuzzling\Web\Repository\CompetitionRepository;
use SpeedPuzzling\Web\Repository\OnlineRoundRepository;
use SpeedPuzzling\Web\Repository\OnlineStageSettingsRepository;
use SpeedPuzzling\Web\Results\OnlineStageWatchDay;
use SpeedPuzzling\Web\Security\CompetitionEditVoter;
use SpeedPuzzling\Web\Services\LiveVideo\LiveVideoSettings;
use SpeedPuzzling\Web\Services\Stage\StageDays;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;

/**
 * Who may watch an event day's Stage - the one rule of "Watch the stage" (`online_stage_watch`) and its state, people and
 * token endpoints (docs/features/online-competitions/venue-parts.md §3 "As built: S - Spectators"):
 * - an event that is publicly visible (Competition::isPubliclyVisible()): anybody, signed in or not;
 * - a draft, an event waiting for approval or a rejected one: only whoever may edit it (COMPETITION_EDIT) - a 404 for
 *   everybody else (DraftNotVisible). The voter is asked only then, so a public page costs no statement for it;
 * - an event without an online round has no Stage (StageWatchDayNotFound);
 * - the day: the one asked for (`?day=` = its hall scope), else the first that is not over yet, else the last
 *   (StageDays::pick(), as the hosts' Stage page);
 * - **"Allow spectators" off (the default) = no public page at all** - the caller answers 404 then
 *   (OnlineStageWatchDay::isOpen()), also for the event's hosts: what they see is what everybody would.
 */
final readonly class OnlineStageWatchGate
{
    public function __construct(
        private CompetitionRepository $competitionRepository,
        private StageDays $stageDays,
        private OnlineRoundRepository $onlineRoundRepository,
        private OnlineStageSettingsRepository $settingsRepository,
        private AuthorizationCheckerInterface $authorizationChecker,
        private LiveVideoSettings $liveVideoSettings,
    ) {
    }

    /**
     * @throws CompetitionNotFound
     * @throws DraftNotVisible
     * @throws StageWatchDayNotFound
     */
    public function open(string $competitionId, null|string $scope = null): OnlineStageWatchDay
    {
        $competition = $this->competitionRepository->get($competitionId);
        $competitionId = $competition->id->toString();
        $isPublic = $competition->isPubliclyVisible();

        if ($isPublic === false && $this->authorizationChecker->isGranted(CompetitionEditVoter::COMPETITION_EDIT, $competitionId) === false) {
            throw new DraftNotVisible();
        }

        $day = $this->stageDays->pick($competitionId, $scope === '' ? null : $scope) ?? throw new StageWatchDayNotFound();
        $spectatorsAllowed = $this->settingsRepository->switchesOf($competitionId)->spectatorsAllowed;
        $videoAvailable = false;

        if ($spectatorsAllowed && $this->liveVideoSettings->isAvailable()) {
            foreach ($this->onlineRoundRepository->ofRounds($day->roundIds()) as $onlineRound) {
                // A day with a hall: puzzle cameras or a simple timer's talking cameras (OnlineRound::hasHall(), A4)
                $videoAvailable = $videoAvailable || $onlineRound->hasHall();
            }
        }

        return new OnlineStageWatchDay(
            competition: $competition,
            day: $day,
            isPublic: $isPublic,
            spectatorsAllowed: $spectatorsAllowed,
            videoAvailable: $videoAvailable,
        );
    }
}
