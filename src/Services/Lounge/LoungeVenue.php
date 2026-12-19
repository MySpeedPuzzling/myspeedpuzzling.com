<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\Lounge;

use SpeedPuzzling\Web\Value\LoungeDay;
use Psr\Clock\ClockInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\CompetitionParticipant;
use SpeedPuzzling\Web\Entity\CompetitionRound;
use SpeedPuzzling\Web\Entity\OnlineLoungeCamera;
use SpeedPuzzling\Web\Repository\CompetitionRoundPuzzleRepository;
use SpeedPuzzling\Web\Repository\OnlineLoungeCameraRepository;
use SpeedPuzzling\Web\Services\OnlineRounds\OnlinePeople;
use SpeedPuzzling\Web\Services\OnlineRounds\OnlinePeopleDirectory;
use SpeedPuzzling\Web\Entity\OnlineRaisedHand;
use SpeedPuzzling\Web\Repository\OnlineRaisedHandRepository;
use SpeedPuzzling\Web\Services\LiveVideo\LiveVideoVoices;
use SpeedPuzzling\Web\Value\LiveVideoScope;
use SpeedPuzzling\Web\Value\RoundClock;
use Symfony\Contracts\Cache\CacheInterface;
use Symfony\Contracts\Cache\ItemInterface;

/**
 * The lounge of an event day as every page sees it (docs/features/online-competitions/venue-parts.md §0 "New reads",
 * §4) - `GET /api/compete/{token}/venue`, **the same answer for everybody of the day**, kept TTL_SECONDS in the shared
 * cache with a generation (forget() after every write - LoungeSignal - so an answer computed before a commit is not
 * believed after it):
 *
 * `{open, opensAtMs, closesAtMs, chat, handsForced, maxVoices, voices, hands, heard, cameras, seen}`:
 * - `voices`: the participant ids whose microphone is open, the first opened first; `hands`: those in line, the first
 *   raised first - **participant ids only, never a name** (names come from each viewer's `people`, which leaves out whom
 *   the viewer blocked);
 * - `heard`: the hall's voices list for the video (LiveVideoVoices::of(): `h:*` and the numbers of the open voices) -
 *   the page hands it to its session's setVoices(), the server's decision of who may be heard;
 * - `cameras` (F2): whose camera the lounge may see, the first shown first - **typed source references**
 *   `{kind: "participant", id, round}` (venue-parts.md §3 "Keep the door open": never bare ids in a "who is shown" list;
 *   `round` = the round of their link when they turned it on - the page shows that round's puzzle picture only when it is
 *   its own round); `seen`: the same as ids of the day's video rooms (`h:*` first - hosts' cameras) for the session's
 *   setCameras(): a camera not on it is neither subscribed nor drawn.
 * Tables (F3) and the stage (E) come here too.
 *
 * **Per viewer** (forViewer()): whom they blocked is left out of everything, and a camera that might show a puzzle the
 * viewer has still to solve today is left out of `cameras` and `seen` (cameraHidesASecret()).
 *
 * @phpstan-type LoungeCameraRef array{kind: string, id: string, round: null|string}
 * @phpstan-type LoungeVenueAnswer array{open: bool, opensAtMs: int, closesAtMs: int, chat: string, handsForced: bool, maxVoices: int, voices: list<string>, hands: list<string>, heard: list<string>, cameras: list<LoungeCameraRef>, seen: list<string>}
 * @phpstan-type LoungeRoundFacts array<string, array{started: bool, puzzles: list<string>}>
 */
final readonly class LoungeVenue
{
    // v2: cameras (F2) - never read an answer of the release before
    public const string KEY_PREFIX = 'online_lounge.v2.';
    public const string GENERATION_KEY_PREFIX = 'online_lounge_generation.';
    public const int TTL_SECONDS = 1;
    public const int GENERATION_TTL_SECONDS = 60;

    public function __construct(
        private CacheInterface $cache,
        private LiveVideoVoices $liveVideoVoices,
        private OnlineRaisedHandRepository $onlineRaisedHandRepository,
        private OnlineLoungeCameraRepository $onlineLoungeCameraRepository,
        private CompetitionRoundPuzzleRepository $competitionRoundPuzzleRepository,
        private OnlinePeopleDirectory $onlinePeopleDirectory,
        private ClockInterface $clock,
    ) {
    }

    /**
     * @return LoungeVenueAnswer
     */
    public function of(LoungeDay $day): array
    {
        return $this->cached($day)['venue'];
    }

    /**
     * The shared answer and what the viewers' filter needs of the day's rounds (never sent): started or not, their puzzles
     *
     * @return array{generation: null|string, venue: LoungeVenueAnswer, rounds: LoungeRoundFacts}
     */
    private function cached(LoungeDay $day): array
    {
        $key = self::KEY_PREFIX . self::cacheKey($day->scope);
        $generation = $this->generation($day->scope);
        $compute = function (ItemInterface $item) use ($day, $generation): array {
            $item->expiresAfter(self::TTL_SECONDS);

            return ['generation' => $generation, 'venue' => $this->compute($day), 'rounds' => $this->roundFacts($day)];
        };

        /** @var array{generation: null|string, venue: LoungeVenueAnswer, rounds: LoungeRoundFacts} $cached */
        $cached = $this->cache->get($key, $compute);

        if ($cached['generation'] !== $generation) {
            $this->cache->delete($key);
            /** @var array{generation: null|string, venue: LoungeVenueAnswer, rounds: LoungeRoundFacts} $cached */
            $cached = $this->cache->get($key, $compute);
        }

        return $cached;
    }

    /**
     * The shared answer as one viewer may have it:
     * - **a voice, hand or camera of somebody whose player the viewer blocked is left out** - neither listed nor in `heard`
     *   / `seen`, so the blocker's page never subscribes to their microphone or camera (venue-parts.md §4 "Chat": "a
     *   blocked person is neither seen nor heard"); a camera of the rest of their pair or team in the viewer's round too
     *   (one camera shows both - OnlinePeople::hiddenParticipants()). They are never told;
     * - **no camera that might show a puzzle the viewer has still to solve** (cameraHidesASecret()).
     *
     * @param list<string> $blocked player ids the viewer blocked
     * @param null|string $viewerParticipantId the link's participant (null: only the blocks count)
     * @return LoungeVenueAnswer
     */
    public function forViewer(
        LoungeDay $day,
        array $blocked,
        null|string $viewerParticipantId = null,
        null|CompetitionRound $viewerRound = null,
        null|string $viewerPlayerId = null,
    ): array {
        $cached = $this->cached($day);
        $venue = $cached['venue'];
        $blocked = array_map(strtolower(...), $blocked);

        if ($blocked !== []) {
            $venue = $this->withoutBlocked($day, $venue, $blocked, $viewerRound, $viewerPlayerId === null ? null : strtolower($viewerPlayerId));
        }

        if ($viewerParticipantId !== null && $venue['cameras'] !== []) {
            $venue = $this->withoutSecrets($day, $venue, $cached['rounds'], strtolower($viewerParticipantId));
        }

        return $venue;
    }

    /**
     * @param LoungeVenueAnswer $venue
     * @param list<string> $blocked
     * @return LoungeVenueAnswer
     */
    private function withoutBlocked(LoungeDay $day, array $venue, array $blocked, null|CompetitionRound $viewerRound, null|string $viewerPlayerId): array
    {
        $isBlocked = static fn (null|CompetitionParticipant $participant): bool => $participant?->player !== null
            && in_array(strtolower($participant->player->id->toString()), $blocked, true);
        $participants = [];
        $identities = [];

        foreach ($this->liveVideoVoices->open($day->scope) as $voice) {
            if ($isBlocked($voice->participant)) {
                $identities[] = $voice->customParticipantId;
                $participants[] = strtolower((string) $voice->participant?->id->toString());
            }
        }

        foreach ($this->onlineRaisedHandRepository->inLine($day->scope) as $hand) {
            if ($isBlocked($hand->participant)) {
                $participants[] = strtolower($hand->participant->id->toString());
            }
        }

        if ($participants !== []) {
            $venue['voices'] = array_values(array_diff($venue['voices'], $participants));
            $venue['hands'] = array_values(array_diff($venue['hands'], $participants));
            $venue['heard'] = array_values(array_diff($venue['heard'], $identities));
        }

        if ($venue['cameras'] === []) {
            return $venue;
        }

        $hidden = OnlinePeople::hiddenParticipants(
            $this->onlinePeopleDirectory->of($day->firstRound()->competition->id->toString())['people'],
            $viewerRound,
            $viewerPlayerId,
            $blocked,
        );

        foreach ($this->onlineLoungeCameraRepository->allOf($day->scope) as $camera) {
            if ($isBlocked($camera->participant)) {
                $hidden[strtolower($camera->participant->id->toString())] = true;
            }
        }

        return $this->withoutCameras($day, $venue, array_keys($hidden));
    }

    /**
     * @param LoungeVenueAnswer $venue
     * @param LoungeRoundFacts $rounds
     * @return LoungeVenueAnswer
     */
    private function withoutSecrets(LoungeDay $day, array $venue, array $rounds, string $viewerParticipantId): array
    {
        $roundsOf = [];

        foreach ($this->onlinePeopleDirectory->of($day->firstRound()->competition->id->toString())['people'] as $row) {
            $roundsOf[$row['id']] = array_values(array_filter($row['rounds'], static fn (string $roundId): bool => isset($rounds[$roundId])));
        }

        $viewerRounds = $roundsOf[$viewerParticipantId] ?? [];
        $hidden = [];

        foreach ($venue['cameras'] as $camera) {
            if ($camera['id'] !== $viewerParticipantId && self::cameraHidesASecret($roundsOf[$camera['id']] ?? [], $viewerRounds, $rounds)) {
                $hidden[] = $camera['id'];
            }
        }

        return $hidden === [] ? $venue : $this->withoutCameras($day, $venue, $hidden);
    }

    /**
     * May a camera of somebody entered in `$cameraRounds` show a puzzle the viewer (entered in `$viewerRounds`) has still
     * to solve today? Their camera may show the puzzle of any of their rounds that has started (running or ended - a
     * finished puzzle on the table); the viewer must not see a puzzle of a round of theirs that has not started (waiting
     * or counting down). Same puzzle in both = hidden. **A round without puzzles listed counts as any puzzle** (the
     * organiser may add it later, a secret one is listed and held back) - the cheapest safe reading, written down in
     * venue-parts.md §4 "As built: F2". Rounds of other days are not in `$rounds` and never count.
     *
     * @param list<string> $cameraRounds
     * @param list<string> $viewerRounds
     * @param LoungeRoundFacts $rounds
     */
    public static function cameraHidesASecret(array $cameraRounds, array $viewerRounds, array $rounds): bool
    {
        $shown = [];
        $shownAny = false;
        $toSolve = [];
        $toSolveAny = false;

        foreach ($cameraRounds as $roundId) {
            if (($rounds[$roundId]['started'] ?? false) === true) {
                $shown = [...$shown, ...$rounds[$roundId]['puzzles']];
                $shownAny = $shownAny || $rounds[$roundId]['puzzles'] === [];
            }
        }

        foreach ($viewerRounds as $roundId) {
            if (isset($rounds[$roundId]) && $rounds[$roundId]['started'] === false) {
                $toSolve = [...$toSolve, ...$rounds[$roundId]['puzzles']];
                $toSolveAny = $toSolveAny || $rounds[$roundId]['puzzles'] === [];
            }
        }

        $cameraShowsSomething = $shown !== [] || $shownAny;
        $viewerWaits = $toSolve !== [] || $toSolveAny;

        if (!$cameraShowsSomething || !$viewerWaits) {
            return false;
        }

        return $shownAny || $toSolveAny || array_intersect($shown, $toSolve) !== [];
    }

    /**
     * @param LoungeVenueAnswer $venue
     * @param list<string> $participantIds
     * @return LoungeVenueAnswer
     */
    private function withoutCameras(LoungeDay $day, array $venue, array $participantIds): array
    {
        if ($participantIds === []) {
            return $venue;
        }

        $identities = [];

        foreach ($this->onlineLoungeCameraRepository->allOf($day->scope) as $camera) {
            if (in_array(strtolower($camera->participant->id->toString()), $participantIds, true) && $camera->customParticipantId !== null) {
                $identities[] = $camera->customParticipantId;
            }
        }

        $venue['cameras'] = array_values(array_filter(
            $venue['cameras'],
            static fn (array $camera): bool => !in_array($camera['id'], $participantIds, true),
        ));
        $venue['seen'] = array_values(array_diff($venue['seen'], $identities));

        return $venue;
    }

    /**
     * The cameras the lounge may see now: shown (no host's stop) and their page still there
     *
     * @return list<OnlineLoungeCamera>
     */
    public function shownCameras(string $scope): array
    {
        $nowMs = RoundClock::milliseconds($this->clock->now());

        return array_values(array_filter(
            $this->onlineLoungeCameraRepository->allOf($scope),
            fn (OnlineLoungeCamera $camera): bool => $camera->isShown()
                && $this->liveVideoVoices->pageIsGone($camera->presenceRoundId, $camera->presenceKey, $camera->shownAt, $nowMs) === false,
        ));
    }

    /**
     * Participant ids whose camera a host stopped in this lounge (the moderation page)
     *
     * @return list<string>
     */
    public function stoppedCameras(string $scope): array
    {
        $stopped = [];

        foreach ($this->onlineLoungeCameraRepository->allOf($scope) as $camera) {
            if ($camera->isShown() === false) {
                $stopped[] = strtolower($camera->participant->id->toString());
            }
        }

        return $stopped;
    }

    /**
     * @return LoungeRoundFacts
     */
    private function roundFacts(LoungeDay $day): array
    {
        $now = $this->clock->now();
        $facts = [];

        foreach ($day->rounds as $round) {
            $clock = RoundClock::fromRound($round, $now);
            $facts[strtolower($round->id->toString())] = [
                'started' => $clock->status === RoundClock::RUNNING || $clock->status === RoundClock::ENDED,
                'puzzles' => $this->competitionRoundPuzzleRepository->puzzleIdsOfRound($round),
            ];
        }

        return $facts;
    }

    /**
     * @return LoungeVenueAnswer
     */
    public function compute(LoungeDay $day): array
    {
        $voices = [];
        $cameras = [];
        $seen = [];

        foreach ($this->shownCameras($day->scope) as $camera) {
            $cameras[] = ['kind' => 'participant', 'id' => strtolower($camera->participant->id->toString()), 'round' => $camera->presenceRoundId];

            if ($camera->customParticipantId !== null) {
                $seen[] = $camera->customParticipantId;
            }
        }

        sort($seen);
        $seen = array_values(array_unique($seen));

        foreach ($this->liveVideoVoices->open($day->scope) as $voice) {
            if ($voice->participant !== null) {
                $voices[] = strtolower($voice->participant->id->toString());
            }
        }

        return [
            'open' => $day->isOpenAt($this->clock->now()),
            'opensAtMs' => RoundClock::milliseconds($day->opensAt),
            'closesAtMs' => RoundClock::milliseconds($day->closesAt()),
            'chat' => $day->chat()->value,
            'handsForced' => $day->handsForced(),
            'maxVoices' => LoungeVoices::MAX_OPEN,
            'voices' => array_values(array_unique($voices)),
            'hands' => array_map(
                static fn (OnlineRaisedHand $hand): string => strtolower($hand->participant->id->toString()),
                $this->onlineRaisedHandRepository->inLine($day->scope),
            ),
            'heard' => $this->liveVideoVoices->of(LiveVideoScope::fromValue($day->scope)),
            'cameras' => $cameras,
            'seen' => [LiveVideoVoices::EVERY_HOST, ...$seen],
        ];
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
