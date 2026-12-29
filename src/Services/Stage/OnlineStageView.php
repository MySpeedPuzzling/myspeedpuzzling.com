<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\Stage;

use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Entity\Competition;
use SpeedPuzzling\Web\Entity\OnlineStage;
use SpeedPuzzling\Web\Repository\CompetitionParticipantRepository;
use SpeedPuzzling\Web\Repository\LiveVideoHostRepository;
use SpeedPuzzling\Web\Repository\OnlineBroadcastSeatRepository;
use SpeedPuzzling\Web\Repository\OnlineStageRepository;
use SpeedPuzzling\Web\Services\LiveVideo\LiveVideoKeys;
use SpeedPuzzling\Web\Services\LiveVideo\LiveVideoSettings;
use SpeedPuzzling\Web\Services\Lounge\LoungeAccess;
use SpeedPuzzling\Web\Services\OnlineAdvance\AdvanceCamera;
use SpeedPuzzling\Web\Services\OnlineRounds\SharedAnswers;
use SpeedPuzzling\Web\Twig\ImageThumbnailTwigExtension;
use SpeedPuzzling\Web\Value\BroadcastOverlays;
use SpeedPuzzling\Web\Value\EventLogo;
use SpeedPuzzling\Web\Value\LiveVideoIdentity;
use SpeedPuzzling\Web\Value\LoungeDay;
use SpeedPuzzling\Web\Value\RoundClock;
use SpeedPuzzling\Web\Value\StageKind;
use SpeedPuzzling\Web\Value\StageOnAir;
use SpeedPuzzling\Web\Value\StageScene;
use SpeedPuzzling\Web\Value\StageSource;
use SpeedPuzzling\Web\Value\StageSourceKind;
use Symfony\Contracts\Service\ResetInterface;

/**
 * The stage of an event day as the pages see it (docs/features/online-competitions/venue-parts.md §3) -
 * `GET /api/compete/{token}/stage` (ApiStageController) and the hosts' preview. **The same answer for everybody of the
 * day**, kept TTL_SECONDS in the shared cache (SharedAnswers; forget() after every write - StageSignal), then
 * per viewer (forViewer()):
 *
 * `{id, version, label, scene, chosen, live, fallback, slide, speaker, cameras, screen, spotlight, logo, changedAtMs, changesAtMs}`:
 * - `scene`: what is shown now (StageOnAir: the fall-back, Off air) - null = nothing, the page hides the stage;
 *   `chosen`: what the hosts chose;
 * - `slide`: **only the slide on air** (Presentation, no screen shared over it) - `{id, url, width, height}` with a link of
 *   OnlineSlideFiles::URL_SECONDS. Never the next one, never a held-back one before the day's start (§3 "Secrets":
 *   SetOnlineStage refuses to put it on air, and this checks it again);
 * - `live`: on air - only then the pages hear the stage's hosts (host_voices.js). Somebody still solving gets this alone
 *   (isLive(), ApiStageController); `quiet` - the hosts' ids while off air - is for pages of the release before;
 * - `changesAtMs`: when the last host present counts as gone (StagePresence::GONE_AFTER_MS without a beat), or sooner the
 *   end of a reloading host's grace (AWAY_GRACE_MS) - nobody is left to signal it, so the pages read then; null =
 *   nothing of it depends on a host;
 * - `speaker`, `cameras`, `screen`, `spotlight`: typed references `{kind, video}` (`participant` also `id`) - `video` is
 *   the source's id in the day's hall (a host's `h:{random}`), **never a host's player id**. A host shown may carry
 *   `cameraOff` (the phones draw their initials, never a frozen picture) and `away` (their page is coming back); a guest
 *   of the Stage carries `cameraOff` while nobody may see their table (a round without the box picture that is not over,
 *   LoungeAccess::tablesKeptBackAmong()) - heard, no tile.
 *
 * Per viewer: a host the link's player blocked keeps the voice (the hall's `h:*`) but has neither name nor picture
 * here - `{kind: "host", video: null, hidden: true}`. A draft event's stage is for its team only (StageDraftTeam - an
 * organiser's test run, Jan 2026-12-25): `null` for any other link, and forPublic() never gives one.
 *
 * Without live video (LiveVideoSettings) a host has no `video` here, so pages show slides and results only.
 *
 * **Two kinds** (2026-12-24, venue-parts.md §3 "As built: A0"): every reader without a kind means the Stage (A) - its
 * `live`, `scene` and `layout` are derived (StageOnAir::forStage(): joining is going on air, a guest stands without a
 * host, a slide or a screen is the presentation, else the call); `scene` keeps the old words for the pages of the release
 * before (`host` = the call, `presentation`, null = nobody there), `layout` (`call` | `presentation`) is the new one,
 * `kind` says which. The Broadcast (B) keeps today's chosen scenes and Go live (StageOnAir::of()) and carries its
 * `overlays`; its answer is cached under a key of its own. forPublic(): the answer a page without a viewer may get - no
 * participant id, no player.
 *
 * @phpstan-type StageRef array{kind: string, id?: string, video: null|string, hidden?: bool, cameraOff?: bool, away?: bool, _player?: string}
 * @phpstan-type StageAnswer array{id: string, kind: string, version: int, label: null|string, scene: null|string, layout: null|string, chosen: string, live: bool, overlays?: array<string, mixed>, voices?: list<string>, fallback: bool, slide: null|array{id: string, url: string, width: int, height: int}, speaker: null|StageRef, cameras: list<StageRef>, screen: null|StageRef, quiet: list<string>, spotlight: list<StageRef>, guests: list<string>, _guestPlayers?: array<string, string>, logo: null|string, changedAtMs: int, changesAtMs: null|int, _hostsGoneAtMs?: null|int}
 */
final class OnlineStageView implements ResetInterface
{
    public const string KEY_PREFIX = 'online_stage.v3.';
    public const string GENERATION_KEY_PREFIX = 'online_stage_generation.';
    public const int TTL_SECONDS = 1;

    /**
     * The answers this request already has, by their key: one request sees one stage. The picture (forViewer()) and the
     * voices (ApiStageController::voicesOf()) both ask of(); a second build between them, after the answer's one second
     * passed, could give voices of a newer stage than the picture, and costs the build twice
     *
     * @var array<string, null|StageAnswer>
     */
    private array $answers = [];

    public function __construct(
        private readonly SharedAnswers $sharedAnswers,
        private readonly OnlineStageRepository $onlineStageRepository,
        private readonly LiveVideoHostRepository $liveVideoHostRepository,
        private readonly LiveVideoKeys $liveVideoKeys,
        private readonly LiveVideoSettings $liveVideoSettings,
        private readonly StagePresence $stagePresence,
        private readonly OnlineSlideFiles $slideFiles,
        private readonly StageDays $stageDays,
        private readonly AdvanceCamera $advanceCamera,
        private readonly ImageThumbnailTwigExtension $thumbnails,
        private readonly ClockInterface $clock,
        private readonly StageGuests $stageGuests,
        private readonly LoungeAccess $loungeAccess,
        private readonly CompetitionParticipantRepository $participantRepository,
        private readonly OnlineBroadcastSeatRepository $seatRepository,
    ) {
    }

    /**
     * The shared answer, cached - null: no stage that day (no host ever set it up)
     *
     * @return null|StageAnswer
     */
    public function of(LoungeDay $day, StageKind $kind = StageKind::Stage): null|array
    {
        // The day was read before the generation, so what the stage takes from it is part of the key (its rounds' clocks: a slide held
        // back until the start). Its own rows are read here for the first time in the request (ApiStageController). One
        // generation for both kinds: forget() after any write of the day
        $key = self::KEY_PREFIX . $kind->value . '.' . self::cacheKey($day->scope) . '.' . $day->stateHash();

        if (array_key_exists($key, $this->answers)) {
            return $this->answers[$key];
        }

        return $this->answers[$key] = $this->sharedAnswers->get(
            $key,
            self::TTL_SECONDS,
            [self::GENERATION_KEY_PREFIX . self::cacheKey($day->scope)],
            fn (): null|array => $this->compute($day, $kind),
        );
    }

    /**
     * The answer of a page without a viewer (the public "Watch the stage", the program page): nothing of a draft event,
     * no participant id (`guests` empty, a guest's reference only its video id) and no player - names come from
     * OnlinePeople's public forms only
     *
     * @return null|StageAnswer
     */
    public function forPublic(LoungeDay $day, Competition $competition, StageKind $kind = StageKind::Stage): null|array
    {
        if ($competition->isHiddenAsDraft()) {
            return null;
        }

        $stage = $this->of($day, $kind);

        if ($stage === null) {
            return null;
        }

        $stage = self::withoutPlayers($stage, []);
        $stage['guests'] = [];
        // No id of ours in any reference (a participant's, a lounge camera's, a seat's): the video id is all a page needs
        $withoutId = static function (array $ref): array {
            unset($ref['id']);

            return $ref;
        };
        $stage['spotlight'] = array_map($withoutId, $stage['spotlight']);
        $stage['cameras'] = array_map($withoutId, $stage['cameras']);
        $stage['speaker'] = $stage['speaker'] === null ? null : $withoutId($stage['speaker']);
        $stage['screen'] = $stage['screen'] === null ? null : $withoutId($stage['screen']);

        return $stage;
    }

    /**
     * The answer one personal link gets: nothing of a draft event unless the link is its team's (`$draftTeam`,
     * StageDraftTeam::mayHaveStage() - the test run before publishing); a host the link's player blocked without picture
     *
     * @param list<string> $blocked player ids the viewer blocked
     * @param null|\Closure(): list<string> $blockersOfViewer the players who blocked the viewer - asked only while
     *        somebody stands on the stage (one statement then, none otherwise)
     * @return null|StageAnswer
     */
    public function forViewer(LoungeDay $day, Competition $competition, array $blocked, null|\Closure $blockersOfViewer = null, bool $draftTeam = false): null|array
    {
        if ($competition->isHiddenAsDraft() && $draftTeam === false) {
            return null;
        }

        $stage = $this->of($day);

        if ($stage === null) {
            return null;
        }

        $blockedBy = $blockersOfViewer !== null && ($stage['_guestPlayers'] ?? []) !== [] ? $blockersOfViewer() : [];

        return self::withoutPlayers($stage, array_map(strtolower(...), $blocked), array_map(strtolower(...), $blockedBy));
    }

    /**
     * The hosts' own preview - fresh, everything of the shared answer, no viewer's filter but the player ids taken out
     *
     * @return null|StageAnswer
     */
    public function preview(LoungeDay $day, StageKind $kind = StageKind::Stage): null|array
    {
        $stage = $this->compute($day, $kind);

        return $stage === null ? null : self::withoutPlayers($stage, []);
    }

    /**
     * What a beat may have changed (a host came, went, or turned the camera) - StageSignal sends `online.stage` when it did
     */
    public function fingerprint(LoungeDay $day): string
    {
        $stage = $this->compute($day);

        if ($stage === null) {
            return '';
        }

        // A fresh link, and the next moment every beat moves: neither is a change
        unset($stage['slide'], $stage['changesAtMs'], $stage['_hostsGoneAtMs']);

        return sha1(json_encode($stage, JSON_THROW_ON_ERROR));
    }

    /**
     * @return null|StageAnswer
     */
    public function compute(LoungeDay $day, StageKind $kind = StageKind::Stage): null|array
    {
        $stage = $this->onlineStageRepository->ofDay($day->competitionId, StageDays::dateOf($day), kind: $kind);

        if ($stage === null) {
            return null;
        }

        $nowMs = RoundClock::milliseconds($this->clock->now());
        $present = $this->stagePresence->presentOn($day->competitionId, StageDays::dateOf($day)->format('Y-m-d'), $nowMs);
        $slide = $stage->slide;

        // A held-back slide never reaches a page before the day's start, whatever is stored
        if ($slide !== null && $slide->notBeforeStart && $this->stageDays->dayStarted($day) === false) {
            $slide = null;
        }

        $logo = EventLogo::ofCompetition($stage->competition)?->path;
        // The Broadcast (venue-parts.md §3 "As built: B"): its hosts are the Stage's hosts on air and its guests the Stage's
        // guests (one list per day), each minus whom the director hid; its own `on_air` holds the commentator seats only
        $show = BroadcastOverlays::fromStored($stage->overlays);
        $lineUp = $kind === StageKind::Broadcast ? $this->onlineStageRepository->ofDay($day->competitionId, StageDays::dateOf($day)) : $stage;
        $shown = static fn (StageSource $source): bool => !$show->isHidden($source);
        $stageSpotlight = $kind === StageKind::Broadcast ? array_values(array_filter($lineUp?->spotlight() ?? [], $shown)) : $stage->spotlight();
        // The people asked to the stage who stand on it now - the lounge's rule, read here (StageGuests: nobody solving,
        // never back by themselves after a round, not muted, taken out or gone). No statement while nobody was asked.
        $guests = $this->stageGuests->shownAmong($day, StageSpotlight::participantsOf($stageSpotlight));
        $seats = $kind === StageKind::Broadcast
            ? array_values(array_filter($stage->onAir(), static fn (StageSource $source): bool => $source->kind === StageSourceKind::Seat))
            : [];
        $hosts = $kind === StageKind::Broadcast
            ? array_values(array_filter($lineUp?->onAir() ?? [], static fn (StageSource $source): bool => $source->kind === StageSourceKind::Host && $shown($source)))
            : [];
        $onAir = $kind === StageKind::Stage
            ? StageOnAir::forStage($stage->scene === StageScene::Presentation, $slide !== null, $stage->onAir(), $stage->screen(), $present, $guests !== [])
            // Nobody hidden comes back as the fallback camera either; a hidden host's shared screen still shows
            : StageOnAir::of($stage->scene, $stage->live, $slide !== null, $hosts, $stage->screen(), array_map(
                static fn (array $presence): array => [...$presence, 'camera' => false, 'microphone' => false],
                array_filter(
                    $present,
                    static fn (int|string $playerId): bool => !$shown(StageSource::host((string) $playerId)),
                    ARRAY_FILTER_USE_KEY,
                ),
            ) + $present);
        // A broadcast with commentators alone (no host of the Stage on air): the Host scene shows the seats, never the
        // break it falls back to without a host (B3)
        if ($kind === StageKind::Broadcast && $onAir->live && $onAir->speaker === null && $seats !== [] && $onAir->scene === StageScene::Break && $stage->scene !== StageScene::Break) {
            // (the seats join the cameras below, the first one speaks)
            $onAir = new StageOnAir(StageScene::Host, $seats[0], [], null, false, true);
        }

        $live = $onAir->live;
        $shownSlide = $onAir->scene === StageScene::Presentation && $onAir->screen === null && $slide !== null ? $slide : null;
        $spotlight = array_values(array_filter(
            $stageSpotlight,
            static fn (StageSource $source): bool => $source->kind !== StageSourceKind::Participant || in_array($source->id, $guests, true),
        ));
        // What the Broadcast streams is its director's own choice, as its wall (LoungeWall)
        $keptBack = $kind === StageKind::Stage && $live ? $this->loungeAccess->tablesKeptBackAmong($day, $guests) : [];
        $players = [];

        foreach ($guests === [] ? [] : $this->participantRepository->findByIds($guests) as $id => $participant) {
            if ($participant->player !== null) {
                $players[strtolower($id)] = strtolower($participant->player->id->toString());
            }
        }

        return [
            'id' => $stage->id->toString(),
            'kind' => $stage->kind->value,
            'version' => $stage->version,
            'label' => $stage->label,
            'scene' => $onAir->scene?->value,
            'layout' => $onAir->layout,
            'chosen' => $stage->scene->value,
            'live' => $live,
            // The overlays alone - never whom the director hid (ids of ours, BroadcastOverlays::answer())
            ...($kind === StageKind::Broadcast ? ['overlays' => $show->answer()] : []),
            // Whom the program page plays (its hall key hears exact ids only, never the hall's list): while on air, the
            // Stage's hosts on air and its guests standing, each not hidden from the Broadcast, and the seats on air
            ...($kind === StageKind::Broadcast ? ['voices' => $live ? $this->voicesOf($stage, $day, [...$hosts, ...$spotlight, ...$seats]) : []] : []),
            'fallback' => $onAir->fallback,
            'slide' => $shownSlide === null ? null : [
                'id' => $shownSlide->id->toString(),
                'url' => $this->slideFiles->url($shownSlide->path),
                'width' => $shownSlide->width,
                'height' => $shownSlide->height,
            ],
            'speaker' => $onAir->speaker === null ? null : $this->shownRef($stage, $day, $onAir->speaker, $present),
            // The Broadcast's commentator seats on air after its hosts, while it is on air (a seat has no stage presence)
            'cameras' => array_map(fn (StageSource $source): array => $this->shownRef($stage, $day, $source, $present), [...$onAir->cameras, ...($live ? $seats : [])]),
            'screen' => $onAir->screen === null ? null : $this->ref($stage, $day, $onAir->screen),
            // Off air: the stage's hosts are not heard on any page (their hall ids - a random `h:*`, never a name)
            'quiet' => $this->quietOf($stage, $live),
            'spotlight' => $live ? array_map(fn (StageSource $source): array => [
                ...$this->ref($stage, $day, $source, $players),
                ...(isset($keptBack[strtolower($source->id)]) ? ['cameraOff' => true] : []),
            ], $spotlight) : [],
            // Who stands on the stage, also while it is off air - a page knows by it that its own person does (ids only)
            'guests' => $guests,
            // Their players, for the viewer's blocks - never leaves the server (withoutPlayers())
            '_guestPlayers' => $players,
            'logo' => $logo === null ? null : $this->thumbnails->thumbnailUrl($logo, 'puzzle_small'),
            'changedAtMs' => RoundClock::milliseconds($stage->changedAt),
            // The Stage's `live` is derived: it ends by itself when its last host counts as gone - the same moment
            'changesAtMs' => $live ? self::changesAtMs($present) : null,
            // Never leaves the server as it is (withoutPlayers()): hostsGoneAtMs()
            '_hostsGoneAtMs' => $kind === StageKind::Stage ? self::lastGoneAtMs($onAir->cameras, $present) : null,
        ];
    }

    /**
     * When the last host standing on the Stage counts as gone, with nobody left to signal it - all that somebody without
     * the stage (still solving, a draft's link outside its team) learns of its moments: never `changesAtMs`, which comes
     * sooner for a host who reloads, or later for one whose page is open off the Stage. Null = no host stands there
     */
    public function hostsGoneAtMs(LoungeDay $day): null|int
    {
        return $this->of($day)['_hostsGoneAtMs'] ?? null;
    }

    /**
     * @param list<StageSource> $hosts
     * @param array<string, array{goneAtMs: int, ...}> $present
     */
    private static function lastGoneAtMs(array $hosts, array $present): null|int
    {
        $moments = array_values(array_filter(array_map(static fn (StageSource $host): null|int => $present[$host->id]['goneAtMs'] ?? null, $hosts), is_int(...)));

        return $moments === [] ? null : max($moments);
    }

    /**
     * The video ids of these sources in the day's hall, each once - a source without one (no live video yet) is left out
     *
     * @param list<StageSource> $sources
     * @return list<string>
     */
    private function voicesOf(OnlineStage $stage, LoungeDay $day, array $sources): array
    {
        $voices = [];

        foreach ($sources as $source) {
            $video = $this->ref($stage, $day, $source)['video'];

            if (is_string($video) && $video !== '') {
                $voices[$video] = true;
            }
        }

        return array_keys($voices);
    }

    /**
     * When what is shown changes by itself, with nobody left to signal it: a host coming back after a reload whose grace
     * ends (StagePresence::AWAY_GRACE_MS) - the soonest of them; else the moment the last host present counts as gone
     *
     * @param array<string, array{goneAtMs: int, away: bool, ...}> $present
     */
    private static function changesAtMs(array $present): null|int
    {
        if ($present === []) {
            return null;
        }

        $away = array_column(array_filter($present, static fn (array $presence): bool => $presence['away']), 'goneAtMs');

        return $away !== [] ? min($away) : max(array_column($present, 'goneAtMs'));
    }

    /**
     * A host shown on the stage, with what the phones draw instead of a picture: `cameraOff` (their initials - the camera
     * is off, the voice may go on) and `away` (their page went, they come back in a moment - StagePresence)
     *
     * @param array<string, array{camera: bool, away: bool, ...}> $present
     * @return StageRef
     */
    private function shownRef(OnlineStage $stage, LoungeDay $day, StageSource $source, array $present): array
    {
        $ref = $this->ref($stage, $day, $source);
        $presence = $source->kind === StageSourceKind::Host ? ($present[$source->id] ?? null) : null;

        if ($presence !== null && $presence['camera'] === false) {
            $ref['cameraOff'] = true;
        }

        if ($presence !== null && $presence['away']) {
            $ref['away'] = true;
        }

        return $ref;
    }

    /**
     * Are the stage's hosts on air for this link? All that somebody still solving learns of the stage (§3: no picture; the
     * sound of the hosts, lounge_talk_panel.js) - of a draft only for its team (`$draftTeam`, as forViewer())
     */
    public function isLive(LoungeDay $day, Competition $competition, bool $draftTeam = false): bool
    {
        return ($competition->isHiddenAsDraft() === false || $draftTeam) && ($this->of($day)['live'] ?? false);
    }

    public function forget(string $scope): void
    {
        $this->answers = [];
        $this->sharedAnswers->changed(self::GENERATION_KEY_PREFIX . self::cacheKey($scope));
    }

    public function reset(): void
    {
        $this->answers = [];
    }

    /**
     * @return list<string>
     */
    private function quietOf(OnlineStage $stage, bool $live): array
    {
        return $live ? [] : array_values(array_filter(array_map(
            fn (StageSource $source): null|string => $source->kind === StageSourceKind::Host ? $this->hostVideo($stage, $source->id) : null,
            $stage->onAir(),
        )));
    }

    /**
     * @param array<string, string> $players a guest's participant id → their player id (lower case)
     * @return StageRef
     */
    private function ref(OnlineStage $stage, LoungeDay $day, StageSource $source, array $players = []): array
    {
        return match ($source->kind) {
            StageSourceKind::Host => ['kind' => $source->kind->value, 'video' => $this->hostVideo($stage, $source->id), '_player' => $source->id],
            StageSourceKind::Participant => [
                'kind' => $source->kind->value,
                'id' => $source->id,
                'video' => $this->advanceCamera->staysOffNowFor($source->id) === null ? $this->liveVideoKeys->identityOf($day->firstRound(), $source->id) : null,
                // Whose player it is - a guest the viewer blocked leaves the answer entirely (withoutPlayers())
                ...(isset($players[$source->id]) ? ['_player' => $players[$source->id]] : []),
            ],
            // Reserved (§3 "Keep the door open"): a venue camera - no room id yet
            StageSourceKind::Camera => ['kind' => $source->kind->value, 'id' => $source->id, 'video' => null],
            // A commentator seat (the Broadcast's only): its `k:` id in the hall, none once removed
            StageSourceKind::Seat => ['kind' => $source->kind->value, 'id' => $source->id, 'video' => $this->seatVideo($stage, $source->id)],
        };
    }

    /**
     * A host's id in the day's hall - their `h:{random}` (LiveVideoHost, made with their first key). Null before it, and
     * without live video
     */
    private function hostVideo(OnlineStage $stage, string $playerId): null|string
    {
        if ($this->liveVideoSettings->isAvailable() === false) {
            return null;
        }

        $host = $this->liveVideoHostRepository->of($stage->competition->id->toString(), $playerId);

        return $host === null ? null : LiveVideoIdentity::host($host->publicId);
    }

    private function seatVideo(OnlineStage $stage, string $seatId): null|string
    {
        if ($this->liveVideoSettings->isAvailable() === false) {
            return null;
        }

        $seat = $this->seatRepository->activeOfCompetition($stage->competition->id->toString(), $seatId);

        return $seat === null ? null : LiveVideoIdentity::commentator($seat->publicId);
    }

    /**
     * The player ids leave the answer here - a host blocked by the viewer loses the picture
     *
     * @param StageAnswer $stage
     * @param list<string> $blocked
     * @param list<string> $blockedBy players who blocked the viewer - their guests leave too (hosts stay)
     * @return StageAnswer
     */
    private static function withoutPlayers(array $stage, array $blocked, array $blockedBy = []): array
    {
        if ($stage['speaker'] !== null) {
            $stage['speaker'] = self::strip($stage['speaker'], $blocked);
        }

        if ($stage['screen'] !== null) {
            $stage['screen'] = self::strip($stage['screen'], $blocked);
        }

        $stage['cameras'] = array_map(static fn (array $ref): array => self::strip($ref, $blocked), $stage['cameras']);

        // A guest the viewer blocked, or who blocked the viewer (as the lounge hides a camera from its blockers), is not on
        // their stage at all - no picture, no id (a host keeps the voice: it speaks for the event). Their voice in the
        // lounge is the lounge's (LoungeVenue::forViewer() leaves it out)
        $notGuests = [...$blocked, ...$blockedBy];
        $spotlight = [];

        foreach ($stage['spotlight'] as $ref) {
            if ($ref['kind'] === StageSourceKind::Participant->value && isset($ref['_player']) && in_array($ref['_player'], $notGuests, true)) {
                continue;
            }

            $spotlight[] = self::strip($ref, $blocked);
        }

        $stage['spotlight'] = $spotlight;
        $players = $stage['_guestPlayers'] ?? [];
        unset($stage['_guestPlayers'], $stage['_hostsGoneAtMs']);
        $stage['guests'] = array_values(array_filter(
            $stage['guests'],
            static fn (string $guest): bool => !isset($players[$guest]) || !in_array($players[$guest], $notGuests, true),
        ));

        return $stage;
    }

    /**
     * @param StageRef $ref
     * @param list<string> $blocked
     * @return StageRef
     */
    private static function strip(array $ref, array $blocked): array
    {
        $player = $ref['_player'] ?? null;
        unset($ref['_player']);

        if ($player !== null && in_array($player, $blocked, true)) {
            return ['kind' => StageSourceKind::Host->value, 'video' => null, 'hidden' => true];
        }

        return $ref;
    }

    /**
     * A cache key may not hold `:` (PSR-6's reserved characters)
     */
    private static function cacheKey(string $scope): string
    {
        return str_replace(':', '.', strtolower($scope));
    }
}
