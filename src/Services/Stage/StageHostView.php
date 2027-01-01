<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\Stage;

use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Entity\OnlineSlide;
use SpeedPuzzling\Web\Repository\LiveVideoHostRepository;
use SpeedPuzzling\Web\Repository\OnlineRoundRepository;
use SpeedPuzzling\Web\Repository\OnlineSlideRepository;
use SpeedPuzzling\Web\Repository\OnlineStageRepository;
use SpeedPuzzling\Web\Repository\OnlineStageSettingsRepository;
use SpeedPuzzling\Web\Repository\StudioInviteRepository;
use SpeedPuzzling\Web\Services\LiveVideo\LiveVideoSettings;
use SpeedPuzzling\Web\Services\Lounge\LoungeVenue;
use SpeedPuzzling\Web\Services\Lounge\LoungeWall;
use SpeedPuzzling\Web\Services\OnlineRounds\OnlineBoard;
use SpeedPuzzling\Web\Services\OnlineRounds\OnlineRoundPuzzle;
use SpeedPuzzling\Web\Services\OnlineRounds\OnlineRoundPuzzleWire;
use SpeedPuzzling\Web\Value\LiveVideoIdentity;
use SpeedPuzzling\Web\Value\LoungeDay;
use SpeedPuzzling\Web\Value\RoundClock;
use SpeedPuzzling\Web\Value\StageOnAir;
use SpeedPuzzling\Web\Value\StageScene;
use SpeedPuzzling\Web\Value\StageSource;
use SpeedPuzzling\Web\Value\StageSourceKind;
use SpeedPuzzling\Web\Value\StudioInviteStatus;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * What a host's stage page reads (`online_stage_state`, venue-parts.md §3): the day's stage as the pages see it (the
 * preview - OnlineStageView), the number of the state a click is made on, the whole deck of slides (held-back ones too -
 * hosts only), whether the day's first round started, and the host's own place: their id in the hall, on air, sharing.
 *
 * @phpstan-import-type StageAnswer from OnlineStageView
 * @phpstan-import-type OnlineBoardAnswer from OnlineBoard
 */
final readonly class StageHostView
{
    public const string SIGN_OFF = 'off';
    public const string SIGN_LIVE = 'live';
    public const string SIGN_MUTED = 'muted';
    public const string SIGN_AWAY = 'away';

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
        private OnlineRoundPuzzle $onlineRoundPuzzle,
        private UrlGeneratorInterface $urlGenerator,
        private ClockInterface $clock,
        private StudioInviteRepository $studioInviteRepository,
        private TranslatorInterface $translator,
        private OnlineStageSettingsRepository $stageSettingsRepository,
        private StageAudience $stageAudience,
        private StageMutedGuests $stageMutedGuests,
        private StagePresence $stagePresence,
        private StageHearing $stageHearing,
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
        $muted = array_fill_keys($this->stageMutedGuests->among($day, $preview['guests'] ?? []), true);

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
            // On air as the pages see it: the Stage's is derived (joined and there), the Broadcast's its Go live (OnlineStageView)
            'live' => ($preview['live'] ?? false) === true,
            'scene' => $stage?->scene->value,
            'slideId' => $stage?->slide?->id->toString(),
            'started' => $this->stageDays->dayStarted($day),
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
                ...$this->signOf($day, $playerId, $onAir, $me),
            ],
            // Whose page waits for a tap before it plays the hosts ("6 may not hear you") - a number, never who
            // (this page is shared on a screen; the names are in the control room)
            'mayNotHear' => $this->stageHearing->waiting($day->roundNow($this->clock->now())->id->toString()),
            'screenTaken' => $stage?->screen() !== null && $stage->screen()->equals($me) === false,
            // "Screen share on the stage" (the event's switch, venue-parts.md §3 "As built: A0"): off = no Share button
            'screenShare' => $this->stageSettingsRepository->switchesOf($competitionId)->stageScreenShare,
            'hostsOnAir' => count($onAir),
            // The Stage's voices: played on the hosts' page always - "Listen to the Lounge" is the Lounge's alone (lounge_sound.js)
            // A guest's own microphone off: not heard, "Muted" in the guests' list (StageMutedGuests)
            'voices' => self::voicesOf($preview, $muted),
            // Whom a host's page may play (assets/online/lounge_sound.js): the same list every phone in the lounge gets, and
            // how long ago it was built - the page plays nobody by one too old
            'lounge' => ['open' => $venue['open'], 'heard' => $venue['heard'], 'ageMs' => max(0, RoundClock::milliseconds($this->clock->now()) - $venue['builtAtMs'])],
            // The Stage's call shows the live results beside the cameras (§4.1 "What it shows"), as the phones draw it
            'results' => in_array($preview['scene'] ?? null, [StageScene::Results->value, StageScene::Live->value], true) || ($preview['layout'] ?? null) === StageOnAir::LAYOUT_CALL ? $this->results($day) : null,
            // The Live scene's puzzle cameras as a finisher's phone has them (LoungeWall) - ids only, the page's `people` gives
            // the video ids; none in any other scene. Off air too, though the phones get none then: a host checks Live before
            // going on air (the page says Off air; these cameras are the control room's anyway)
            'wall' => ($preview['scene'] ?? null) === StageScene::Live->value ? $this->wall($day) : [],
            // The scene a host most likely wants now - one obvious button on the page, never switched by itself: Host before
            // the start, Live while a round runs, Results once one ended
            'suggested' => $this->suggested($day)->value,
            'counts' => $this->countsOf($day),
            'guests' => $this->guests($day, $preview['guests'] ?? [], $muted),
            'maxGuests' => StageGuests::MAX,
            // The puzzle card of the day's round now (LoungeDay::roundNow(): running, else the last started, else the first) as its puzzlers see it -
            // the public rule (OnlineRoundPuzzle, OnlineRoundPuzzleWire::card()), never more because a host asks: the
            // host may share this page's screen. Its `roundId` lets the page tell a round's change, `zone` is that round's
            // (the reveal line names the viewer's zone when it differs). Read only where the page shows the card - with live
            // video (OnlineStageController `video`); kept in no shared cache: nothing tells it of a reveal or a swap, and a
            // scheduled reveal is a moment of the clock an answer kept a few seconds would outlive
            'puzzle' => $this->liveVideoSettings->isAvailable() ? $this->puzzle($day) : null,
            // The round now, not the day's first: its end decides how long the key lasts (RealtimeKitKeys::expiryFor()). The
            // hall is the day's either way
            'tokenUrl' => $this->urlGenerator->generate('online_video_token', ['roundId' => $day->roundNow($this->clock->now())->id->toString()]),
        ];
    }

    /**
     * What the control room's sign says about this host (venue-parts.md §3 "As built: one live sign"): `live`, `muted` = live
     * with their own microphone off, `away` = their page is loading again, `off`. From what their Stage page last said -
     * the Stage page itself knows sooner and never asks. A page of the release before says nothing of its mute: `live`
     *
     * `camera`: whether anybody gets their picture (a tablet's camera stops while its host looks at the control room)
     *
     * @param list<StageSource> $onAir
     * @return array{sign: string, camera: bool}
     */
    private function signOf(LoungeDay $day, string $playerId, array $onAir, StageSource $me): array
    {
        $present = $this->stagePresence->presentOn($day->competitionId, StageDays::dateOf($day)->format('Y-m-d'), RoundClock::milliseconds($this->clock->now()))[strtolower($playerId)] ?? null;

        if ($present === null || ($present['camera'] === false && $present['microphone'] === false) || array_filter($onAir, static fn (StageSource $source): bool => $source->equals($me)) === []) {
            return ['sign' => self::SIGN_OFF, 'camera' => false];
        }

        if ($present['away']) {
            return ['sign' => self::SIGN_AWAY, 'camera' => false];
        }

        // The camera alone: seen, and nobody hears them
        return [
            'sign' => $present['microphone'] === false || $present['muted'] === true ? self::SIGN_MUTED : self::SIGN_LIVE,
            'camera' => $present['camera'],
        ];
    }

    /**
     * The people asked to the stage and those on it (§3 "People on the stage"): asked = waiting for their answer (with
     * when the two minutes end), on the stage = shown now (StageGuests, the preview's list). A joined one no longer
     * shown is left out - the next ask or answer ends it. Names are the organiser's, as on the moderation page.
     *
     * @param list<string> $shown
     * @param array<string, true> $muted
     * @return list<array{inviteId: string, participantId: string, name: string, onStage: bool, muted: bool, expiresAtMs: null|int}>
     */
    private function guests(LoungeDay $day, array $shown, array $muted): array
    {
        $now = $this->clock->now();
        $guests = [];

        foreach ($this->studioInviteRepository->openOnStage($day->roundIds()) as $invite) {
            $participantId = $invite->participant->id->toString();
            $status = $invite->statusAt($now);
            $onStage = $status === StudioInviteStatus::Joined && in_array($participantId, $shown, true);

            if ($status !== StudioInviteStatus::Invited && $onStage === false) {
                continue;
            }

            $guests[] = [
                'inviteId' => $invite->id->toString(),
                'participantId' => $participantId,
                'name' => $invite->participant->name,
                'onStage' => $onStage,
                'muted' => $onStage && isset($muted[strtolower($participantId)]),
                'expiresAtMs' => $onStage ? null : RoundClock::milliseconds($invite->expiresAt()),
            ];
        }

        return $guests;
    }

    /**
     * Counts of the round that runs, else the last one started (§3 "Who sees what": "counts (ready, solving, finished)"),
     * from its live board's `counts` - the same shared answer every phone reads (2 s): warm it costs a host's read no
     * statement, cold its build (2 statements, measured 2026-12-21), which then serves every phone of the round. One line, worded on the server: before the start who is ready, while it runs who solves and
     * who finished, after it who finished. Named after the round when the day has several. Null without a board.
     */
    public function countsOf(LoungeDay $day): null|string
    {
        $round = $day->roundNow($this->clock->now());
        $board = $this->onlineBoard->of($round->id->toString());

        if ($board === null) {
            return null;
        }

        $counts = $board['counts'];
        $finished = $counts['finished'] + $counts['unfinished'];
        $line = match ($board['status']) {
            RoundClock::RUNNING => $this->translator->trans('online_stage.counts.running', ['%solving%' => $counts['puzzling'], '%finished%' => $finished, '%total%' => $counts['total']]),
            RoundClock::ENDED => $this->translator->trans('online_stage.counts.ended', ['%finished%' => $finished, '%total%' => $counts['total']]),
            default => $this->translator->trans('online_stage.counts.before', ['%ready%' => $counts['ready'], '%total%' => $counts['total']]),
        };
        $line = count($day->rounds) > 1 ? $this->translator->trans('online_stage.counts.of_round', ['%round%' => $round->name, '%line%' => $line]) : $line;

        // "23 watching" - the same number the guest's prompt says (StageAudience; the participants' words, one plural
        // message for both: compete.stage.watching)
        return $line . ' · ' . $this->translator->trans('compete.stage.watching', ['%count%' => $this->stageAudience->count($day, RoundClock::milliseconds($this->clock->now()))]);
    }

    /**
     * Whose microphones a host's page plays of the Stage, whatever "Listen to the Lounge" says (venue-parts.md §3 "As
     * built: A - Stage"): the hosts on it and the guests standing - their hall ids, as every phone's `voices` (a guest's
     * own microphone off: not heard)
     *
     * @param null|StageAnswer $preview
     * @param array<string, true> $muted
     * @return list<string>
     */
    private static function voicesOf(null|array $preview, array $muted): array
    {
        if ($preview === null || $preview['live'] !== true) {
            return [];
        }

        $voices = [];

        foreach ([...$preview['cameras'], ...$preview['spotlight']] as $ref) {
            if ($ref['kind'] === StageSourceKind::Participant->value && isset($muted[strtolower($ref['id'] ?? '')])) {
                continue;
            }

            if (in_array($ref['kind'], [StageSourceKind::Host->value, StageSourceKind::Participant->value], true) && is_string($ref['video'])) {
                $voices[] = $ref['video'];
            }
        }

        return array_values(array_unique($voices));
    }

    /**
     * @return array{roundId: string, zone: string, round: array{puzzle: null|array{name: string, brand: null|string, pieces: int, imageUrl: null|string}, puzzleReveal: null|array{held: string, atMs: null|int, atGo: bool, pieces: null|int}, startedAtMs: null|int}}
     */
    private function puzzle(LoungeDay $day): array
    {
        $now = $this->clock->now();
        $round = $day->roundNow($now);
        $clock = RoundClock::fromRound($round, $now);

        return [
            'roundId' => $round->id->toString(),
            'zone' => $round->displayTimezone(),
            'round' => OnlineRoundPuzzleWire::card($round, $this->onlineRoundPuzzle->forRound($round->id->toString(), $now), $clock->startedAtMs),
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

        return $this->loungeWall->forStagePreview($day, $round, $this->onlineRoundRepository->ofRound($round->id->toString()));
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
