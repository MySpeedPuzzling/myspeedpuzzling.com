<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\Stage;

use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Entity\OnlineSlide;
use SpeedPuzzling\Web\Repository\LiveVideoHostRepository;
use SpeedPuzzling\Web\Repository\OnlineSlideRepository;
use SpeedPuzzling\Web\Repository\OnlineStageRepository;
use SpeedPuzzling\Web\Services\LiveVideo\LiveVideoSettings;
use SpeedPuzzling\Web\Value\LiveVideoIdentity;
use SpeedPuzzling\Web\Value\LoungeDay;
use SpeedPuzzling\Web\Value\RoundClock;
use SpeedPuzzling\Web\Value\StageSource;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

/**
 * What a host's stage page reads (`online_stage_state`, venue-parts.md §3): the day's stage as the pages see it (the
 * preview - OnlineStageView), the number of the state a click is made on, the whole deck of slides (held-back ones too -
 * hosts only), whether every round of the day started, and the host's own place: their id in the hall, on air, sharing.
 *
 * @phpstan-import-type StageAnswer from OnlineStageView
 */
final readonly class StageHostView
{
    public function __construct(
        private OnlineStageView $onlineStageView,
        private OnlineStageRepository $onlineStageRepository,
        private OnlineSlideRepository $onlineSlideRepository,
        private LiveVideoHostRepository $liveVideoHostRepository,
        private LiveVideoSettings $liveVideoSettings,
        private OnlineSlideFiles $slideFiles,
        private StageDays $stageDays,
        private UrlGeneratorInterface $urlGenerator,
        private ClockInterface $clock,
    ) {
    }

    /**
     * @param array<string, LoungeDay> $days
     * @return array<string, mixed>
     */
    public function of(LoungeDay $day, array $days, string $playerId): array
    {
        $competitionId = $day->competitionId;
        $stage = $this->onlineStageRepository->ofDay($competitionId, StageDays::dateOf($day));
        $me = StageSource::host($playerId);
        $host = $this->liveVideoSettings->isAvailable() ? $this->liveVideoHostRepository->of($competitionId, $playerId) : null;
        $onAir = $stage === null ? [] : $stage->onAir();

        return [
            'serverNowMs' => RoundClock::milliseconds($this->clock->now()),
            'day' => $day->scope,
            'days' => array_values(array_map(static fn (LoungeDay $one): array => [
                'scope' => $one->scope,
                'date' => StageDays::dateOf($one)->format('Y-m-d'),
                'rounds' => array_map(static fn ($round): string => $round->name, $one->rounds),
            ], $days)),
            'version' => $stage === null ? 0 : $stage->version,
            'stage' => $this->onlineStageView->preview($day),
            'live' => $stage !== null && $stage->live,
            'scene' => $stage?->scene->value,
            'slideId' => $stage?->slide?->id->toString(),
            'started' => $this->stageDays->everyRoundStarted($day),
            'slides' => array_map(fn (OnlineSlide $slide): array => [
                'id' => $slide->id->toString(),
                'url' => $this->slideFiles->url($slide->path),
                'width' => $slide->width,
                'height' => $slide->height,
                'notBeforeStart' => $slide->notBeforeStart,
            ], $this->onlineSlideRepository->ofCompetition($competitionId)),
            'me' => [
                // Their id in the day's hall - null before their first key, and without live video
                'video' => $host === null ? null : LiveVideoIdentity::host($host->publicId),
                'onAir' => array_filter($onAir, static fn (StageSource $source): bool => $source->equals($me)) !== [],
                'sharing' => $stage?->screen()?->equals($me) === true,
            ],
            'screenTaken' => $stage?->screen() !== null && $stage->screen()->equals($me) === false,
            'hostsOnAir' => count($onAir),
            'tokenUrl' => $this->urlGenerator->generate('online_video_token', ['roundId' => $day->firstRound()->id->toString()]),
        ];
    }
}
