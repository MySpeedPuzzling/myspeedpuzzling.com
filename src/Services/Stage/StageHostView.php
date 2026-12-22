<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\Stage;

use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Entity\OnlineSlide;
use SpeedPuzzling\Web\Repository\LiveVideoHostRepository;
use SpeedPuzzling\Web\Repository\OnlineRoundRepository;
use SpeedPuzzling\Web\Repository\OnlineSlideRepository;
use SpeedPuzzling\Web\Repository\OnlineStageRepository;
use SpeedPuzzling\Web\Services\LiveVideo\LiveVideoSettings;
use SpeedPuzzling\Web\Services\Lounge\LoungeVenue;
use SpeedPuzzling\Web\Services\Lounge\LoungeWall;
use SpeedPuzzling\Web\Services\OnlineRounds\OnlineBoard;
use SpeedPuzzling\Web\Value\LiveVideoIdentity;
use SpeedPuzzling\Web\Value\LoungeDay;
use SpeedPuzzling\Web\Value\RoundClock;
use SpeedPuzzling\Web\Value\StageScene;
use SpeedPuzzling\Web\Value\StageSource;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

/**
 * What a host's stage page reads (`online_stage_state`, venue-parts.md §3): the day's stage as the pages see it (the
 * preview - OnlineStageView), the number of the state a click is made on, the whole deck of slides (held-back ones too -
 * hosts only), whether every round of the day started, and the host's own place: their id in the hall, on air, sharing.
 *
 * @phpstan-import-type StageAnswer from OnlineStageView
 * @phpstan-import-type OnlineBoardAnswer from OnlineBoard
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
        private LoungeVenue $loungeVenue,
        private OnlineBoard $onlineBoard,
        private LoungeWall $loungeWall,
        private OnlineRoundRepository $onlineRoundRepository,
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
        $venue = $this->loungeVenue->of($day);
        $preview = $this->onlineStageView->preview($day);

        return [
            'serverNowMs' => RoundClock::milliseconds($this->clock->now()),
            'day' => $day->scope,
            'days' => array_values(array_map(static fn (LoungeDay $one): array => [
                'scope' => $one->scope,
                'date' => StageDays::dateOf($one)->format('Y-m-d'),
                'rounds' => array_map(static fn ($round): string => $round->name, $one->rounds),
            ], $days)),
            'version' => $stage === null ? 0 : $stage->version,
            'stage' => $preview,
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
            // Whom a host's page may play (assets/online/lounge_sound.js): the same list every phone in the lounge gets, and
            // how long ago it was built - the page plays nobody by one too old
            'lounge' => ['open' => $venue['open'], 'heard' => $venue['heard'], 'ageMs' => max(0, RoundClock::milliseconds($this->clock->now()) - $venue['builtAtMs'])],
            'results' => in_array($preview['scene'] ?? null, [StageScene::Results->value, StageScene::Live->value], true) ? $this->results($day) : null,
            // The Live scene's puzzle cameras as a finisher's phone has them (LoungeWall) - ids only, the page's `people` gives
            // the video ids; none in any other scene. Off air too, though the phones get none then: a host checks Live before
            // going on air (the page says Off air; these cameras are the control room's anyway)
            'wall' => ($preview['scene'] ?? null) === StageScene::Live->value ? $this->wall($day) : [],
            // The scene a host most likely wants now - one obvious button on the page, never switched by itself: Host before
            // the start, Live while a round runs, Results once one ended
            'suggested' => $this->suggested($day)->value,
            'tokenUrl' => $this->urlGenerator->generate('online_video_token', ['roundId' => $day->firstRound()->id->toString()]),
        ];
    }

    /**
     * What the phones show in the scene "Results": the live board of their own round - here the round running, else the last
     * started one, named where the day has several
     *
     * @return null|array{round: null|string, board: OnlineBoardAnswer}
     */
    private function results(LoungeDay $day): null|array
    {
        $round = $day->roundNow($this->clock->now());
        $board = $this->onlineBoard->of($round->id->toString());

        return $board === null ? null : ['round' => count($day->rounds) > 1 ? $round->name : null, 'board' => OnlineBoard::forPages($board)];
    }

    /**
     * @return list<array{kind: string, id: string}>
     */
    private function wall(LoungeDay $day): array
    {
        $round = $day->roundNow($this->clock->now());

        return $this->loungeWall->forHosts($round, $this->onlineRoundRepository->ofRound($round->id->toString()));
    }

    private function suggested(LoungeDay $day): StageScene
    {
        $now = $this->clock->now();
        $ended = false;

        foreach ($day->rounds as $round) {
            $status = RoundClock::fromRound($round, $now)->status;

            if ($status === RoundClock::RUNNING) {
                return StageScene::Live;
            }

            $ended = $ended || $status === RoundClock::ENDED;
        }

        return $ended ? StageScene::Results : StageScene::Host;
    }
}
