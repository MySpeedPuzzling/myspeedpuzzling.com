<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\Broadcast;

use SpeedPuzzling\Web\Services\OnlineRounds\OnlinePeopleDirectory;
use SpeedPuzzling\Web\Repository\OnlineBroadcastSeatRepository;
use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Entity\OnlineSlide;
use SpeedPuzzling\Web\Query\GetBroadcastWallConsents;
use SpeedPuzzling\Web\Repository\CompetitionParticipantRepository;
use SpeedPuzzling\Web\Repository\LiveVideoHostRepository;
use SpeedPuzzling\Web\Repository\OnlineRoundRepository;
use SpeedPuzzling\Web\Repository\OnlineSlideRepository;
use SpeedPuzzling\Web\Repository\OnlineStageRepository;
use SpeedPuzzling\Web\Repository\OnlineStageSettingsRepository;
use SpeedPuzzling\Web\Repository\PlayerRepository;
use SpeedPuzzling\Web\Services\LiveVideo\LiveVideoSettings;
use SpeedPuzzling\Web\Services\Lounge\LoungeWall;
use SpeedPuzzling\Web\Services\OnlineRounds\OnlineBoard;
use SpeedPuzzling\Web\Services\Stage\OnlineSlideFiles;
use SpeedPuzzling\Web\Services\Stage\OnlineStageView;
use SpeedPuzzling\Web\Services\Stage\StageDays;
use SpeedPuzzling\Web\Value\BroadcastOverlays;
use SpeedPuzzling\Web\Value\LiveVideoIdentity;
use SpeedPuzzling\Web\Value\LoungeDay;
use SpeedPuzzling\Web\Value\PlayerDisplayName;
use SpeedPuzzling\Web\Value\RoundClock;
use SpeedPuzzling\Web\Value\StageKind;
use SpeedPuzzling\Web\Value\StageScene;
use SpeedPuzzling\Web\Value\StageSource;
use SpeedPuzzling\Web\Value\StageSourceKind;
use SpeedPuzzling\Web\Value\YoutubeVideoId;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

/**
 * What the Broadcast's director page reads (`online_broadcast_state`, venue-parts.md §3 "As built: B"): the day's
 * broadcast as the program shows it (OnlineStageView with the kind `broadcast` - fresh), the number a click is made on
 * (the broadcast row's own, never the Stage's), the chosen scene, the deck of slides (the Stage's one deck), the
 * overlays, the Live wall's puzzle cameras (ids only, the page's `people` names them), the results of the round now,
 * the scene a director most likely wants, and the **line-up**: the hosts who joined the Stage and the guests standing
 * there, each with "Hide from the broadcast" (`hidden`). The director's own id in the hall: they may share a screen
 * from this page, nothing else (no camera, no microphone). The program page's card (`program`): never its link. The
 * YouTube stream's card (`youtube`).
 *
 * @phpstan-import-type OnlineBoardAnswer from OnlineBoard
 */
final readonly class BroadcastHostView
{
    public function __construct(
        private OnlineStageView $onlineStageView,
        private OnlineStageRepository $onlineStageRepository,
        private OnlineStageSettingsRepository $settingsRepository,
        private OnlineSlideRepository $onlineSlideRepository,
        private OnlineSlideFiles $slideFiles,
        private LiveVideoHostRepository $liveVideoHostRepository,
        private LiveVideoSettings $liveVideoSettings,
        private PlayerRepository $playerRepository,
        private CompetitionParticipantRepository $participantRepository,
        private StageDays $stageDays,
        private OnlineBoard $onlineBoard,
        private LoungeWall $loungeWall,
        private OnlineRoundRepository $onlineRoundRepository,
        private UrlGeneratorInterface $urlGenerator,
        private ClockInterface $clock,
        private ProgramKeys $programKeys,
        private GetBroadcastWallConsents $wallConsents,
        private OnlineBroadcastSeatRepository $seatRepository,
        private OnlinePeopleDirectory $peopleDirectory,
    ) {
    }

    /**
     * @param array<string, LoungeDay> $days
     * @return array<string, mixed>
     */
    public function of(LoungeDay $day, array $days, string $playerId): array
    {
        $competitionId = $day->competitionId;
        $date = StageDays::dateOf($day);
        $broadcast = $this->onlineStageRepository->ofDay($competitionId, $date, kind: StageKind::Broadcast);
        $stage = $this->onlineStageRepository->ofDay($competitionId, $date);
        $preview = $this->onlineStageView->preview($day, StageKind::Broadcast);
        $stagePreview = $this->onlineStageView->preview($day);
        $show = BroadcastOverlays::fromStored($broadcast === null ? [] : $broadcast->overlays);
        $me = StageSource::host($playerId);
        $host = $this->liveVideoSettings->isAvailable() ? $this->liveVideoHostRepository->of($competitionId, $playerId) : null;
        $scene = $preview['scene'] ?? null;

        return [
            'serverNowMs' => RoundClock::milliseconds($this->clock->now()),
            'day' => $day->scope,
            'days' => array_values(array_map(static fn (LoungeDay $one): array => [
                'scope' => $one->scope,
                'date' => StageDays::dateOf($one)->format('Y-m-d'),
            ], $days)),
            'enabled' => $this->settingsRepository->switchesOf($competitionId)->broadcastEnabled,
            'version' => $broadcast === null ? 0 : $broadcast->version,
            'stage' => $preview,
            'live' => ($preview['live'] ?? false) === true,
            // What the director chose: before the first click the Host scene, off air
            'scene' => $broadcast === null ? StageScene::Host->value : $broadcast->scene->value,
            'slideId' => $broadcast?->slide?->id->toString(),
            'started' => $this->stageDays->dayStarted($day),
            'slides' => array_map(fn (OnlineSlide $slide): array => [
                'id' => $slide->id->toString(),
                'url' => $this->slideFiles->url($slide->path),
                'width' => $slide->width,
                'height' => $slide->height,
                'notBeforeStart' => $slide->notBeforeStart,
            ], $this->onlineSlideRepository->ofCompetition($competitionId)),
            'overlays' => $show->answer(),
            'me' => [
                'video' => $host === null ? null : LiveVideoIdentity::host($host->publicId),
                'sharing' => $broadcast?->screen()?->equals($me) === true,
            ],
            'screenTaken' => $broadcast?->screen() !== null && $broadcast->screen()->equals($me) === false,
            'lineUp' => $this->lineUp($competitionId, $stage?->onAir() ?? [], $stagePreview['guests'] ?? [], $show),
            // The board of the round now for the scenes that show it and for the results strip
            'results' => in_array($scene, [StageScene::Results->value, StageScene::Live->value], true) || $show->isOn('results') ? $this->results($day) : null,
            'wall' => $scene === StageScene::Live->value ? $this->wall($day) : [],
            'clock' => $this->clockNow($day),
            'suggested' => $this->suggested($day)->value,
            // The round now (StageHostView)
            'tokenUrl' => $this->urlGenerator->generate('online_video_token', ['roundId' => $day->roundNow($this->clock->now())->id->toString()]),
            'program' => $this->program($day),
            'youtube' => $this->youtube($competitionId),
            'seats' => $this->seats($day, $broadcast?->onAir() ?? [], $playerId),
        ];
    }

    /**
     * The YouTube stream's card: the organiser's watch link and, while the Broadcast is on with one, the address of
     * "Watch the broadcast" (`online_broadcast_watch`) - null for either when there is none; `embeddable` = YouTube's
     * verdict when the link was saved (false = "Allow embedding" is off: the card says how to turn it on), null = none
     *
     * @return array{url: null|string, watchUrl: null|string, embeddable: null|bool}
     */
    public function youtube(string $competitionId): array
    {
        $settings = $this->settingsRepository->ofCompetition($competitionId);
        $video = YoutubeVideoId::fromLink($settings?->youtubeUrl);

        return [
            'url' => $video?->watchUrl(),
            'watchUrl' => $video !== null && $settings?->broadcastEnabled === true
                ? $this->urlGenerator->generate('online_broadcast_watch', ['competitionId' => $competitionId])
                : null,
            'embeddable' => $video !== null ? $settings?->youtubeEmbeddable : null,
        ];
    }

    /**
     * The Stage's hosts who joined it and its guests standing now, in that order - `id` is the host's player or the
     * guest's participant (the director's act names it), the name the organiser's
     *
     * @param list<StageSource> $onAir
     * @param list<string> $guests
     * @return list<array{kind: string, id: string, name: string, video: null|string, hidden: bool}>
     */
    private function lineUp(string $competitionId, array $onAir, array $guests, BroadcastOverlays $show): array
    {
        $lineUp = [];

        foreach ($onAir as $source) {
            if ($source->kind !== StageSourceKind::Host) {
                continue;
            }

            $player = $this->playerRepository->get($source->id);
            $host = $this->liveVideoSettings->isAvailable() ? $this->liveVideoHostRepository->of($competitionId, $source->id) : null;
            $lineUp[] = [
                'kind' => StageSourceKind::Host->value,
                'id' => $source->id,
                'name' => PlayerDisplayName::of($player->name, $player->code),
                'video' => $host === null ? null : LiveVideoIdentity::host($host->publicId),
                'hidden' => $show->isHidden($source),
            ];
        }

        foreach ($guests === [] ? [] : $this->participantRepository->findByIds($guests) as $id => $participant) {
            $source = StageSource::participant((string) $id);
            $lineUp[] = [
                'kind' => StageSourceKind::Participant->value,
                'id' => $source->id,
                'name' => $participant->name,
                'video' => null,
                'hidden' => $show->isHidden($source),
            ];
        }

        return $lineUp;
    }

    /**
     * The program page's card: whether a link exists (never the link - shown once, OnlineBroadcastProgramLinkController),
     * how many of its pages read their state lately ("Program pages connected: N" - a second one stands out) and whose
     * puzzle camera the program may show in the round now ("87 of 150": GetBroadcastWallConsents of the round's entries)
     *
     * @return array{hasLink: bool, connected: int, cameras: null|array{count: int, total: int}}
     */
    private function program(LoungeDay $day): array
    {
        $settings = $this->settingsRepository->ofCompetition($day->competitionId);
        $hash = $settings?->programTokenHash;
        $now = $this->clock->now();
        $round = $day->roundNow($now);
        $board = $this->onlineBoard->of($round->id->toString());
        $cameras = null;

        if ($settings?->broadcastEnabledAt !== null && $board !== null) {
            $mayBeShown = $this->wallConsents->ofRound($round->id->toString(), $settings->broadcastEnabledAt, $now);
            $cameras = [
                'count' => count($this->loungeWall->withoutThoseForTheHostsOnly($mayBeShown, $round, $this->onlineRoundRepository->ofRound($round->id->toString()))),
                'total' => $board['counts']['total'],
            ];
        }

        return [
            'hasLink' => $hash !== null,
            'connected' => $this->programKeys->connected($day->competitionId, $hash, RoundClock::milliseconds($now)),
            'cameras' => $cameras,
        ];
    }

    /**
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

    /**
     * The clock overlay's round: the round now and its clock as every page of the round has it (extra time included) -
     * the program page's too (ProgramState)
     *
     * @return array{round: string, clock: array<string, mixed>}
     */
    public function clockNow(LoungeDay $day): array
    {
        $now = $this->clock->now();
        $round = $day->roundNow($now);
        $onlineRound = $this->onlineRoundRepository->ofRound($round->id->toString());

        return [
            'round' => $round->name,
            'clock' => ($onlineRound === null ? RoundClock::fromRound($round, $now) : RoundClock::ofOnlineRound($onlineRound, $now))->toArray(),
        ];
    }

    /**
     * Host before the start, Live while a round runs - its extra time too (extra-time.md: people still puzzle) -, Results
     * once one is over for everybody - one obvious button, never switched by itself
     */
    private function suggested(LoungeDay $day): StageScene
    {
        $now = $this->clock->now();
        $ended = false;

        foreach ($day->rounds as $round) {
            $onlineRound = $this->onlineRoundRepository->ofRound($round->id->toString());
            $clock = $onlineRound === null ? RoundClock::fromRound($round, $now) : RoundClock::ofOnlineRound($onlineRound, $now);

            if ($clock->status === RoundClock::RUNNING || $clock->isInExtraTime()) {
                return StageScene::Live;
            }

            $ended = $ended || $clock->hasEnded();
        }

        return $ended ? StageScene::Results : StageScene::Host;
    }

    /**
     * The Commentators card (B3): the day's seats (`kind` host / link, on air or not; a host's own seat links its page),
     * the event's hosts who may get one (OnlinePeopleDirectory's `hosts` without a seat that day; a private profile's
     * name is the director's own business here, as on every host page) and the day's limit
     *
     * @param list<StageSource> $onAir the broadcast row's
     * @return array{list: list<array{id: string, label: string, kind: string, onAir: bool, video: string, mine: bool}>, hosts: list<array{id: string, name: string, isPrivate: bool}>, max: int, mySeatUrl: null|string}
     */
    private function seats(LoungeDay $day, array $onAir, string $playerId): array
    {
        $seats = $this->seatRepository->activeOfDay($day->competitionId, StageDays::dateOf($day));
        $onAirIds = array_map(static fn (StageSource $source): string => $source->id, array_values(array_filter($onAir, static fn (StageSource $source): bool => $source->kind === StageSourceKind::Seat)));
        $seated = [];
        $list = [];
        $mine = false;

        foreach ($seats as $seat) {
            $hostId = $seat->host === null ? null : strtolower($seat->host->id->toString());

            if ($hostId !== null) {
                $seated[$hostId] = true;
            }

            $mine = $mine || $hostId === strtolower($playerId);
            $list[] = [
                'id' => strtolower($seat->id->toString()),
                'label' => $seat->label,
                'kind' => $hostId === null ? 'link' : 'host',
                'onAir' => in_array(strtolower($seat->id->toString()), $onAirIds, true),
                'video' => LiveVideoIdentity::commentator($seat->publicId),
                'mine' => $hostId === strtolower($playerId),
            ];
        }

        $hosts = [];

        foreach ($this->peopleDirectory->of($day->competitionId)['hosts'] as $host) {
            if (!isset($seated[$host['playerId']])) {
                $hosts[] = ['id' => $host['playerId'], 'name' => PlayerDisplayName::of($host['playerName'], $host['playerCode']), 'isPrivate' => $host['isPrivate']];
            }
        }

        return [
            'list' => $list,
            'hosts' => $hosts,
            'max' => OnlineBroadcastSeatRepository::MAX_SEATS_A_DAY,
            'mySeatUrl' => $mine ? $this->urlGenerator->generate('online_broadcast_host_seat', ['competitionId' => $day->competitionId, 'day' => $day->scope]) : null,
        ];
    }
}
