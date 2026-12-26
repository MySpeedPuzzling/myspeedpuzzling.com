<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\Broadcast;

use SpeedPuzzling\Web\Exceptions\CompetitionNotFound;
use SpeedPuzzling\Web\Exceptions\DraftNotVisible;
use SpeedPuzzling\Web\Exceptions\StageWatchDayNotFound;
use SpeedPuzzling\Web\Repository\CompetitionRepository;
use SpeedPuzzling\Web\Repository\OnlineStageSettingsRepository;
use SpeedPuzzling\Web\Results\BroadcastWatchDay;
use SpeedPuzzling\Web\Security\CompetitionEditVoter;
use SpeedPuzzling\Web\Services\Stage\StageDays;
use SpeedPuzzling\Web\Value\YoutubeVideoId;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;

/**
 * Who may watch an event day's broadcast - the one rule of "Watch the broadcast" (`online_broadcast_watch` and its
 * state, venue-parts.md §3 "As built: B", design §6.4). The visibility part is "Watch the stage"'s
 * (OnlineStageWatchGate): anybody for a public event, its editors for a draft / pending / rejected one (DraftNotVisible
 * for everybody else, the voter asked only then), an event without an online round has no day (StageWatchDayNotFound),
 * the day = `?day=` or StageDays::pick(). Then: **the page exists only while the event's Broadcast is on and has a
 * YouTube stream** - the caller answers 404 otherwise (BroadcastWatchDay::isOpen()). "Allow spectators" plays no part:
 * the stream is the organiser's own on YouTube, this page shows nothing of our meetings. A stream whose owner turned off
 * "Allow embedding" (`embeddable` false, YouTube's oEmbed when the link was saved) is still a page: it links out.
 */
final readonly class BroadcastWatchGate
{
    public function __construct(
        private CompetitionRepository $competitionRepository,
        private StageDays $stageDays,
        private OnlineStageSettingsRepository $settingsRepository,
        private AuthorizationCheckerInterface $authorizationChecker,
    ) {
    }

    /**
     * @throws CompetitionNotFound
     * @throws DraftNotVisible
     * @throws StageWatchDayNotFound
     */
    public function open(string $competitionId, null|string $scope = null): BroadcastWatchDay
    {
        $competition = $this->competitionRepository->get($competitionId);
        $competitionId = $competition->id->toString();
        $isPublic = $competition->isPubliclyVisible();

        if ($isPublic === false && $this->authorizationChecker->isGranted(CompetitionEditVoter::COMPETITION_EDIT, $competitionId) === false) {
            throw new DraftNotVisible();
        }

        $day = $this->stageDays->pick($competitionId, $scope === '' ? null : $scope) ?? throw new StageWatchDayNotFound();
        $settings = $this->settingsRepository->ofCompetition($competitionId);
        $video = $settings !== null && $settings->broadcastEnabled ? YoutubeVideoId::fromLink($settings->youtubeUrl) : null;

        return new BroadcastWatchDay(
            competition: $competition,
            day: $day,
            isPublic: $isPublic,
            video: $video,
            embeddable: $video === null || $settings->youtubeEmbeddable !== false,
        );
    }
}
