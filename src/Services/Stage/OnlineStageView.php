<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\Stage;

use DateTimeImmutable;
use Psr\Clock\ClockInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\Competition;
use SpeedPuzzling\Web\Entity\CompetitionRound;
use SpeedPuzzling\Web\Entity\OnlineStage;
use SpeedPuzzling\Web\Repository\LiveVideoHostRepository;
use SpeedPuzzling\Web\Repository\OnlineStageRepository;
use SpeedPuzzling\Web\Services\LiveVideo\LiveVideoKeys;
use SpeedPuzzling\Web\Services\LiveVideo\LiveVideoSettings;
use SpeedPuzzling\Web\Twig\ImageThumbnailTwigExtension;
use SpeedPuzzling\Web\Value\EventLogo;
use SpeedPuzzling\Web\Value\LiveVideoIdentity;
use SpeedPuzzling\Web\Value\LiveVideoScope;
use SpeedPuzzling\Web\Value\LoungeDay;
use SpeedPuzzling\Web\Value\RoundClock;
use SpeedPuzzling\Web\Value\StageOnAir;
use SpeedPuzzling\Web\Value\StageScene;
use SpeedPuzzling\Web\Value\StageSource;
use SpeedPuzzling\Web\Value\StageSourceKind;
use Symfony\Contracts\Cache\CacheInterface;
use Symfony\Contracts\Cache\ItemInterface;

/**
 * The stage of an event day as the pages see it (docs/features/online-competitions/venue-parts.md §3) -
 * `GET /api/compete/{token}/stage` (ApiStageController) and the hosts' preview. **The same answer for everybody of the
 * day**, kept TTL_SECONDS in the shared cache with a generation (forget() after every write - StageSignal), then
 * per viewer (forViewer()):
 *
 * `{id, version, label, scene, chosen, live, fallback, slide, speaker, cameras, screen, spotlight, logo, changedAtMs, changesAtMs}`:
 * - `scene`: what is shown now (StageOnAir: the fall-back, Off air) - null = nothing, the page hides the stage;
 *   `chosen`: what the hosts chose;
 * - `slide`: **only the slide on air** (Presentation, no screen shared over it) - `{id, url, width, height}` with a link of
 *   OnlineSlideFiles::URL_SECONDS. Never the next one, never a held-back one before the day's start (§3 "Secrets":
 *   SetOnlineStage refuses to put it on air, and this checks it again);
 * - `quiet`: Off air - the hall ids of the stage's hosts, not heard on any page at once (stage_panel.js);
 * - `changesAtMs`: when the last host present counts as gone (StagePresence::GONE_AFTER_MS without a beat) - nobody is left
 *   to signal it, so the pages read then; null = nothing of it depends on a host;
 * - `speaker`, `cameras`, `screen`, `spotlight`: typed references `{kind, video}` (`participant` also `id`) - `video` is
 *   the source's id in the day's hall (RealtimeKit: a host's `h:{random}`), **never a host's player id**.
 *
 * Per viewer: a host the link's player blocked keeps the voice (the hall's `h:*`) but has neither name nor picture
 * here - `{kind: "host", video: null, hidden: true}`. A draft event's stage is for its hosts only: `null`.
 *
 * Built for RealtimeKit (Jan, 2026-12-19): with LiveKit a host has no `video` here, so pages show slides and results
 * only. LiveKit: removed with the provider (Jan 2026-12-19).
 *
 * @phpstan-type StageRef array{kind: string, id?: string, video: null|string, hidden?: bool, _player?: string}
 * @phpstan-type StageAnswer array{id: string, version: int, label: null|string, scene: null|string, chosen: string, live: bool, fallback: bool, slide: null|array{id: string, url: string, width: int, height: int}, speaker: null|StageRef, cameras: list<StageRef>, screen: null|StageRef, quiet: list<string>, spotlight: list<StageRef>, logo: null|string, changedAtMs: int, changesAtMs: null|int}
 */
final readonly class OnlineStageView
{
    public const string KEY_PREFIX = 'online_stage.v1.';
    public const string GENERATION_KEY_PREFIX = 'online_stage_generation.';
    public const int TTL_SECONDS = 1;
    public const int GENERATION_TTL_SECONDS = 60;

    public function __construct(
        private CacheInterface $cache,
        private OnlineStageRepository $onlineStageRepository,
        private LiveVideoHostRepository $liveVideoHostRepository,
        private LiveVideoKeys $liveVideoKeys,
        private LiveVideoSettings $liveVideoSettings,
        private StagePresence $stagePresence,
        private OnlineSlideFiles $slideFiles,
        private StageDays $stageDays,
        private ImageThumbnailTwigExtension $thumbnails,
        private ClockInterface $clock,
    ) {
    }

    /**
     * The shared answer, cached - null: no stage that day (no host ever set it up)
     *
     * @return null|StageAnswer
     */
    public function of(LoungeDay $day): null|array
    {
        $key = self::KEY_PREFIX . self::cacheKey($day->scope);
        $generation = $this->generation($day->scope);
        $compute = function (ItemInterface $item) use ($day, $generation): array {
            $item->expiresAfter(self::TTL_SECONDS);

            return ['generation' => $generation, 'stage' => $this->compute($day)];
        };

        /** @var array{generation: null|string, stage: null|StageAnswer} $cached */
        $cached = $this->cache->get($key, $compute);

        if ($cached['generation'] !== $generation) {
            $this->cache->delete($key);
            /** @var array{generation: null|string, stage: null|StageAnswer} $cached */
            $cached = $this->cache->get($key, $compute);
        }

        return $cached['stage'];
    }

    /**
     * The answer one personal link gets: nothing of a draft event; a host the link's player blocked without picture
     *
     * @param list<string> $blocked player ids the viewer blocked
     * @return null|StageAnswer
     */
    public function forViewer(LoungeDay $day, Competition $competition, array $blocked): null|array
    {
        if ($competition->isHiddenAsDraft()) {
            return null;
        }

        $stage = $this->of($day);

        return $stage === null ? null : self::withoutPlayers($stage, array_map(strtolower(...), $blocked));
    }

    /**
     * The hosts' own preview - fresh, everything of the shared answer, no viewer's filter but the player ids taken out
     *
     * @return null|StageAnswer
     */
    public function preview(LoungeDay $day): null|array
    {
        $stage = $this->compute($day);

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
        unset($stage['slide'], $stage['changesAtMs']);

        return sha1(json_encode($stage, JSON_THROW_ON_ERROR));
    }

    /**
     * @return null|StageAnswer
     */
    public function compute(LoungeDay $day): null|array
    {
        $stage = $this->onlineStageRepository->ofDay($day->competitionId, StageDays::dateOf($day));

        if ($stage === null) {
            return null;
        }

        $nowMs = RoundClock::milliseconds($this->clock->now());
        $present = $this->stagePresence->presentOn($day->competitionId, StageDays::dateOf($day)->format('Y-m-d'), $nowMs);
        $slide = $stage->slide;

        // A held-back slide never reaches a page before the day's start, whatever is stored
        if ($slide !== null && $slide->notBeforeStart && $this->stageDays->everyRoundStarted($day) === false) {
            $slide = null;
        }

        $onAir = StageOnAir::of($stage->scene, $stage->live, $slide !== null, $stage->onAir(), $stage->screen(), $present);
        $shownSlide = $onAir->scene === StageScene::Presentation && $onAir->screen === null && $slide !== null ? $slide : null;
        $logo = EventLogo::ofCompetition($stage->competition)?->path;

        return [
            'id' => $stage->id->toString(),
            'version' => $stage->version,
            'label' => $stage->label,
            'scene' => $onAir->scene?->value,
            'chosen' => $stage->scene->value,
            'live' => $stage->live,
            'fallback' => $onAir->fallback,
            'slide' => $shownSlide === null ? null : [
                'id' => $shownSlide->id->toString(),
                'url' => $this->slideFiles->url($shownSlide->path),
                'width' => $shownSlide->width,
                'height' => $shownSlide->height,
            ],
            'speaker' => $onAir->speaker === null ? null : $this->ref($stage, $day, $onAir->speaker),
            'cameras' => array_map(fn (StageSource $source): array => $this->ref($stage, $day, $source), $onAir->cameras),
            'screen' => $onAir->screen === null ? null : $this->ref($stage, $day, $onAir->screen),
            // Off air: the stage's hosts are not heard on any page (their hall ids - a random `h:*`, never a name)
            'quiet' => $this->quietOf($stage),
            'spotlight' => $stage->live ? array_map(fn (StageSource $source): array => $this->ref($stage, $day, $source), $stage->spotlight()) : [],
            'logo' => $logo === null ? null : $this->thumbnails->thumbnailUrl($logo, 'puzzle_small'),
            'changedAtMs' => RoundClock::milliseconds($stage->changedAt),
            'changesAtMs' => $stage->live && $present !== [] ? max(array_column($present, 'seenMs')) + StagePresence::GONE_AFTER_MS : null,
        ];
    }

    /**
     * The hosts of the round's day nobody hears now (`quiet`), for the control room's console: on the stage while it is off
     * air. One statement (and one per such host), nothing of it without RealtimeKit.
     *
     * @return list<string>
     */
    public function quietHostsOf(CompetitionRound $round): array
    {
        if ($this->liveVideoSettings->isRealtimeKit() === false) {
            return [];
        }

        $stage = $this->onlineStageRepository->ofDay($round->competition->id->toString(), new DateTimeImmutable(LiveVideoScope::day($round)));

        return $stage === null ? [] : $this->quietOf($stage);
    }

    public function forget(string $scope): void
    {
        $generationKey = self::GENERATION_KEY_PREFIX . self::cacheKey($scope);
        $generation = Uuid::uuid7()->toString();

        $this->cache->delete($generationKey);
        $this->cache->get($generationKey, static function (ItemInterface $item) use ($generation): string {
            $item->expiresAfter(self::GENERATION_TTL_SECONDS);

            return $generation;
        });
        $this->cache->delete(self::KEY_PREFIX . self::cacheKey($scope));
    }

    /**
     * @return list<string>
     */
    private function quietOf(OnlineStage $stage): array
    {
        return $stage->live ? [] : array_values(array_filter(array_map(
            fn (StageSource $source): null|string => $source->kind === StageSourceKind::Host ? $this->hostVideo($stage, $source->id) : null,
            $stage->onAir(),
        )));
    }

    /**
     * @return StageRef
     */
    private function ref(OnlineStage $stage, LoungeDay $day, StageSource $source): array
    {
        return match ($source->kind) {
            StageSourceKind::Host => ['kind' => $source->kind->value, 'video' => $this->hostVideo($stage, $source->id), '_player' => $source->id],
            StageSourceKind::Participant => ['kind' => $source->kind->value, 'id' => $source->id, 'video' => $this->liveVideoKeys->identityOf($day->firstRound(), $source->id)],
            // Reserved (§3 "Keep the door open"): a venue camera - no room id yet
            StageSourceKind::Camera => ['kind' => $source->kind->value, 'id' => $source->id, 'video' => null],
        };
    }

    /**
     * A host's id in the day's hall - their `h:{random}` (LiveVideoHost, made with their first key). Null before it, and
     * with LiveKit (LiveKit: removed with the provider (Jan 2026-12-19))
     */
    private function hostVideo(OnlineStage $stage, string $playerId): null|string
    {
        if ($this->liveVideoSettings->isRealtimeKit() === false) {
            return null;
        }

        $host = $this->liveVideoHostRepository->of($stage->competition->id->toString(), $playerId);

        return $host === null ? null : LiveVideoIdentity::host($host->publicId);
    }

    /**
     * The player ids leave the answer here - a host blocked by the viewer loses the picture
     *
     * @param StageAnswer $stage
     * @param list<string> $blocked
     * @return StageAnswer
     */
    private static function withoutPlayers(array $stage, array $blocked): array
    {
        if ($stage['speaker'] !== null) {
            $stage['speaker'] = self::strip($stage['speaker'], $blocked);
        }

        if ($stage['screen'] !== null) {
            $stage['screen'] = self::strip($stage['screen'], $blocked);
        }

        $stage['cameras'] = array_map(static fn (array $ref): array => self::strip($ref, $blocked), $stage['cameras']);
        $stage['spotlight'] = array_map(static fn (array $ref): array => self::strip($ref, $blocked), $stage['spotlight']);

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

    private function generation(string $scope): null|string
    {
        /** @var mixed $generation */
        $generation = $this->cache->get(
            self::GENERATION_KEY_PREFIX . self::cacheKey($scope),
            static function (ItemInterface $item, bool &$save): null {
                $save = false;

                return null;
            },
        );

        return is_string($generation) ? $generation : null;
    }

    /**
     * A cache key may not hold `:` (PSR-6's reserved characters)
     */
    private static function cacheKey(string $scope): string
    {
        return str_replace(':', '.', strtolower($scope));
    }
}
