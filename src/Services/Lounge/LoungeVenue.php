<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\Lounge;

use SpeedPuzzling\Web\Value\LoungeDay;
use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Entity\CompetitionParticipant;
use SpeedPuzzling\Web\Entity\CompetitionRound;
use SpeedPuzzling\Web\Entity\OnlineLoungeCamera;
use SpeedPuzzling\Web\Query\GetOnlinePeople;
use SpeedPuzzling\Web\Repository\CompetitionRoundPuzzleRepository;
use SpeedPuzzling\Web\Repository\OnlineLoungeCameraRepository;
use SpeedPuzzling\Web\Services\OnlineRounds\OnlinePeople;
use SpeedPuzzling\Web\Services\OnlineRounds\OnlinePeopleDirectory;
use SpeedPuzzling\Web\Services\OnlineRounds\SharedAnswers;
use SpeedPuzzling\Web\Entity\OnlineRaisedHand;
use SpeedPuzzling\Web\Repository\OnlineRaisedHandRepository;
use SpeedPuzzling\Web\Services\LiveVideo\LiveVideoVoices;
use SpeedPuzzling\Web\Services\OnlineRounds\OnlineBoard;
use SpeedPuzzling\Web\Value\LiveVideoScope;
use SpeedPuzzling\Web\Value\RoundClock;

/**
 * The lounge of an event day as every page sees it (docs/features/online-competitions/venue-parts.md §0 "New reads",
 * §4) - `GET /api/compete/{token}/venue`, **the same answer for everybody of the day**, kept TTL_SECONDS in the shared
 * cache (SharedAnswers; forget() after every write - LoungeSignal: no answer worked out before a commit is given after
 * it):
 *
 * `{open, opensAtMs, closesAtMs, changesAtMs, chat, handsForced, maxVoices, voices, hands, heard, cameras, seen}` (and
 * `builtAtMs`, sent as the answer's `ageMs`: a page must not take it for what is true at its read -
 * compete_video_runtime.js vouches()):
 * - `changesAtMs`: when this answer changes by the clock alone (LoungeAccess::nextChangeAt(): the lounge opens or closes,
 *   a scheduled start comes near, a round's time runs out) - no write and so no signal marks it: a page reads again then
 *   (spread), null when nothing is ahead;
 * - `voices`: the participant ids whose microphone is open, the first opened first; `hands`: those in line, the first
 *   raised first - **participant ids only, never a name** (names come from each viewer's `people`, which leaves out whom
 *   the viewer blocked);
 * - `heard`: the hall's voices list for the video (LiveVideoVoices::of(): `h:*` and the numbers of the open voices) -
 *   the page hands it to its session's setVoices(), the server's decision of who may be heard;
 * - `cameras` (F2): whose camera the lounge may see, the first shown first - **typed source references**
 *   `{kind: "participant", id, round, video, connection}` (venue-parts.md §3 "Keep the door open": never bare ids in a "who is shown"
 *   list; `round` = the round of their link when they turned it on - the page shows that round's puzzle picture only when
 *   it is its own round; `video` their id in the day's video rooms - the page knows the camera by it, the person by `id`
 *   (its `people` names them), so a camera shows as soon as this answer lists it and goes the moment it does not;
 *   `connection` = which of the person's connections in those rooms it is (LoungeCameraDevices::connectionsOf()) - on
 *   RealtimeKit a page shows that one only, and none while it is null);
 *   `seen`: the same video ids (`h:*` first - hosts' cameras) for the session's setCameras(): a camera not on it is
 *   neither subscribed nor drawn.
 * Tables (F3) and the stage (E) come here too.
 *
 * **Per viewer** (forViewer()): whom they blocked is left out of everything, and a camera that might show a puzzle the
 * viewer has still to solve today is left out of `cameras` and `seen` (cameraHidesASecret()).
 *
 * @phpstan-type LoungeCameraRef array{kind: string, id: string, round: null|string, video: null|string, connection: null|string}
 * @phpstan-type LoungeVenueAnswer array{open: bool, opensAtMs: int, closesAtMs: int, changesAtMs: null|int, chat: string, handsForced: bool, maxVoices: int, voices: list<string>, hands: list<string>, heard: list<string>, cameras: list<LoungeCameraRef>, seen: list<string>, builtAtMs: int}
 * @phpstan-type LoungeRoundFacts array<string, array{started: bool, puzzles: list<string>}>
 * @phpstan-type LoungeCached array{venue: LoungeVenueAnswer, rounds: LoungeRoundFacts, stopped: list<string>, turnedOff: list<string>, identities: array<string, string>, devices: array<string, string>, lapsed: list<string>}
 *
 * **One read of a viewer costs the same whatever the number of cameras** (LoungeVenueQueryCountTest): the shared part
 * reads the day's camera rows once (and the presence of their people: LiveVideoVoices::pagesAreGone(), LoungeCameraDevices::connectionsOf()), and
 * keeps what the viewers' filters need beside it - the cameras a host stopped (`me.camera`), every camera's video id
 * (withoutCameras()), the day's rounds (cameraHidesASecret()).
 */
final readonly class LoungeVenue
{
    // v8: cameras (F2), kept as SharedAnswers does - never read an answer of a release before
    public const string KEY_PREFIX = 'online_lounge.v8.';
    public const string GENERATION_KEY_PREFIX = 'online_lounge_generation.';
    public const int TTL_SECONDS = 1;

    public function __construct(
        private SharedAnswers $sharedAnswers,
        private LiveVideoVoices $liveVideoVoices,
        private OnlineRaisedHandRepository $onlineRaisedHandRepository,
        private OnlineLoungeCameraRepository $onlineLoungeCameraRepository,
        private CompetitionRoundPuzzleRepository $competitionRoundPuzzleRepository,
        private OnlinePeopleDirectory $onlinePeopleDirectory,
        private GetOnlinePeople $getOnlinePeople,
        private LoungeAccess $loungeAccess,
        private LoungeCameraDevices $loungeCameraDevices,
        private LoungeLapsesTold $loungeLapsesTold,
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
     * The participant ids whose camera a host stopped in this lounge - from the shared answer (a viewer's `me.camera`)
     *
     * @return list<string>
     */
    public function stoppedOf(LoungeDay $day): array
    {
        return $this->cached($day)['stopped'];
    }

    /**
     * The participant ids who turned their camera off themselves (or a host allowed it again after a stop) - their last
     * choice, so "camera as it was" never asks for it (`me.cameraAsItWas`)
     *
     * @return list<string>
     */
    public function turnedOffOf(LoungeDay $day): array
    {
        return $this->cached($day)['turnedOff'];
    }

    /**
     * The device a participant's camera was turned on from (`me.cameraDevice`, told to its own person only)
     */
    public function cameraDeviceOf(LoungeDay $day, string $participantId): null|string
    {
        return $this->cached($day)['devices'][strtolower($participantId)] ?? null;
    }

    /**
     * The cameras that went since they were turned on and nobody wrote it (their device silent, another one holds the camera)
     * and the pages were not told of yet - one key per turning on (LoungeLapses)
     *
     * @return list<string>
     */
    public function lapsedOf(LoungeDay $day): array
    {
        return $this->cached($day)['lapsed'];
    }

    /**
     * The day's rounds as the camera filters see them: started or not, their puzzles
     *
     * @return LoungeRoundFacts
     */
    public function roundFactsOf(LoungeDay $day): array
    {
        return $this->cached($day)['rounds'];
    }

    /**
     * The shared answer and what the viewers' filters need (never sent): the day's rounds (started or not, their puzzles),
     * the cameras a host stopped, every camera row's video id and device by participant
     *
     * @return LoungeCached
     */
    private function cached(LoungeDay $day): array
    {
        // The day (its rounds, their clocks, the lounge's switches) was read before the generation, so it is part of the key: who
        // read it before a start shares what it makes of it only with who read the same
        return $this->sharedAnswers->get(
            self::KEY_PREFIX . self::cacheKey($day->scope) . '.' . $day->stateHash(),
            self::TTL_SECONDS,
            // Its own, and those of the two answers it is made of - who still solves (LoungeAccess::stillSolvingAmong()): the
            // people with their rounds, and the boards of the rounds that run now
            [
                self::GENERATION_KEY_PREFIX . self::cacheKey($day->scope),
                OnlinePeopleDirectory::generationKey($day->competitionId),
                ...array_map(OnlineBoard::generationKey(...), $this->loungeAccess->solvingRoundsOf($day)),
            ],
            fn (): array => [...$this->build($day), 'rounds' => $this->roundFacts($day)],
        );
    }

    /**
     * The shared answer as one viewer may have it:
     * - **a voice, hand or camera of somebody whose player the viewer blocked is left out** - neither listed nor in `heard`
     *   / `seen`, so the blocker's page never subscribes to their microphone or camera (venue-parts.md §4 "Chat": "a
     *   blocked person is neither seen nor heard"); a camera of the rest of their pair or team in the viewer's round too
     *   (one camera shows both - OnlinePeople::hiddenParticipants()). They are never told;
     * - **a camera of somebody who blocked the viewer is left out too** (a live camera is a person's own room - the block
     *   counts both ways for it, as for LiveKit's permission, LoungeCameraViewers) - one statement, only with cameras;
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
            $venue = $this->withoutBlocked($day, $venue, $cached['identities'], $blocked, $viewerRound, $viewerPlayerId === null ? null : strtolower($viewerPlayerId));
        }

        if ($viewerPlayerId !== null && $venue['cameras'] !== []) {
            $blockers = $this->getOnlinePeople->blockersOf(strtolower($viewerPlayerId));

            if ($blockers !== []) {
                $hidden = OnlinePeople::hiddenParticipants(
                    $this->onlinePeopleDirectory->of($day->firstRound()->competition->id->toString())['people'],
                    $viewerRound,
                    strtolower($viewerPlayerId),
                    $blockers,
                );
                $venue = self::withoutCameras($venue, $cached['identities'], array_keys($hidden));
            }
        }

        if ($viewerParticipantId !== null && $venue['cameras'] !== []) {
            $venue = $this->withoutSecrets($day, $venue, $cached['rounds'], $cached['identities'], strtolower($viewerParticipantId));
        }

        return $venue;
    }

    /**
     * @param LoungeVenueAnswer $venue
     * @param array<string, string> $identities
     * @param list<string> $blocked
     * @return LoungeVenueAnswer
     */
    private function withoutBlocked(LoungeDay $day, array $venue, array $identities, array $blocked, null|CompetitionRound $viewerRound, null|string $viewerPlayerId): array
    {
        $isBlocked = static fn (null|CompetitionParticipant $participant): bool => $participant?->player !== null
            && in_array(strtolower($participant->player->id->toString()), $blocked, true);
        $participants = [];
        $voiceIdentities = [];

        foreach ($this->liveVideoVoices->open($day->scope) as $voice) {
            if ($isBlocked($voice->participant)) {
                $voiceIdentities[] = $voice->customParticipantId;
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
            $venue['heard'] = array_values(array_diff($venue['heard'], $voiceIdentities));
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

        return self::withoutCameras($venue, $identities, array_keys($hidden));
    }

    /**
     * **Fails closed**: a camera whose person the event's directory does not know (yet) is left out - their rounds are
     * unknown, so their table might show anything.
     *
     * @param LoungeVenueAnswer $venue
     * @param LoungeRoundFacts $rounds
     * @param array<string, string> $identities
     * @return LoungeVenueAnswer
     */
    private function withoutSecrets(LoungeDay $day, array $venue, array $rounds, array $identities, string $viewerParticipantId): array
    {
        $roundsOf = [];
        $solvedAhead = [];
        $viewerEnteredIn = [];

        foreach ($this->onlinePeopleDirectory->of($day->firstRound()->competition->id->toString())['people'] as $row) {
            $solvedAhead[$row['id']] = $row['advance'];
            $viewerEnteredIn = $row['id'] === $viewerParticipantId ? $row['rounds'] : $viewerEnteredIn;
            $roundsOf[$row['id']] = array_values(array_filter($row['rounds'], static fn (string $roundId): bool => isset($rounds[$roundId])));
        }

        $viewerRounds = $roundsOf[$viewerParticipantId] ?? [];
        $hidden = [];

        foreach ($venue['cameras'] as $camera) {
            if ($camera['id'] === $viewerParticipantId) {
                continue;
            }

            if (
                !isset($roundsOf[$camera['id']])
                || self::cameraHidesASecret($roundsOf[$camera['id']], $viewerRounds, $rounds, $solvedAhead[$camera['id']])
                || $this->solvedAheadOf($day, $solvedAhead[$camera['id']], $viewerEnteredIn)
            ) {
                $hidden[] = $camera['id'];
            }
        }

        return $hidden === [] ? $venue : self::withoutCameras($venue, $identities, $hidden);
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
     * @param list<string> $solvedAhead the rounds whose puzzle the camera's person has had on the table before they ran
     */
    public static function cameraHidesASecret(array $cameraRounds, array $viewerRounds, array $rounds, array $solvedAhead = []): bool
    {
        $shown = [];
        $shownAny = false;
        $toSolve = [];
        $toSolveAny = false;

        foreach ($cameraRounds as $roundId) {
            if (isset($rounds[$roundId]) && ($rounds[$roundId]['started'] || in_array($roundId, $solvedAhead, true))) {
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
     * Did the camera's person solve in advance a round the viewer is entered in and that has not started - on whatever day?
     * Its puzzle may lie on that table (docs/features/online-competitions/venue-parts.md §7)
     *
     * @param list<string> $solvedAhead
     * @param list<string> $viewerRounds
     */
    public function solvedAheadOf(LoungeDay $day, array $solvedAhead, array $viewerRounds): bool
    {
        $common = array_intersect($solvedAhead, $viewerRounds);

        return $common !== [] && array_any(
            $day->eventRounds,
            fn (CompetitionRound $round): bool => in_array(strtolower($round->id->toString()), $common, true)
                && in_array(RoundClock::fromRound($round, $this->clock->now())->status, [RoundClock::RUNNING, RoundClock::ENDED], true) === false,
        );
    }

    /**
     * @param LoungeVenueAnswer $venue
     * @param array<string, string> $identitiesOf participant id => their camera's video id (the shared answer's)
     * @param list<string> $participantIds
     * @return LoungeVenueAnswer
     */
    private static function withoutCameras(array $venue, array $identitiesOf, array $participantIds): array
    {
        if ($participantIds === []) {
            return $venue;
        }

        $identities = [];

        foreach ($participantIds as $participantId) {
            if (isset($identitiesOf[$participantId])) {
                $identities[] = $identitiesOf[$participantId];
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
     * Holds another device of the person the camera that is in the day's hall now (LoungeCameraDevices)? Then the one
     * asking (`$deviceId`, in `$roundId`) shows none: the lounge could not tell them apart.
     */
    public function cameraIsElsewhere(LoungeDay $day, string $participantId, string $roundId, null|string $deviceId): bool
    {
        return $this->loungeCameraDevices->elsewhere($day, [strtolower($participantId) => ['round' => $roundId, 'device' => $deviceId]]) !== [];
    }

    /**
     * The shown cameras whose device is still there and still the one in the hall
     *
     * @param list<OnlineLoungeCamera> $rows
     * @return list<OnlineLoungeCamera>
     */
    private function shownNow(LoungeDay $day, array $rows): array
    {
        $shown = $this->shownOf($rows);
        $cameras = [];

        foreach ($shown as $camera) {
            $cameras[strtolower($camera->participant->id->toString())] = ['round' => $camera->presenceRoundId, 'device' => $camera->presenceKey];
        }

        $elsewhere = $this->loungeCameraDevices->elsewhere($day, $cameras);

        return array_values(array_filter($shown, static fn (OnlineLoungeCamera $camera): bool => !isset($elsewhere[strtolower($camera->participant->id->toString())])));
    }

    /**
     * @param list<OnlineLoungeCamera> $rows
     * @return list<OnlineLoungeCamera>
     */
    private function shownOf(array $rows): array
    {
        $rows = array_values(array_filter($rows, static fn (OnlineLoungeCamera $camera): bool => $camera->isShown()));
        // One presence read, never one per camera
        $gone = $this->liveVideoVoices->pagesAreGone(array_map(static fn (OnlineLoungeCamera $camera): array => [
            'competition' => $camera->competition->id->toString(),
            'participant' => $camera->participant->id->toString(),
            // The device it was turned on from - another page of theirs (a laptop) keeps no camera of the phone
            'device' => $camera->presenceKey,
            'since' => $camera->shownAt,
        ], $rows), RoundClock::milliseconds($this->clock->now()));

        return array_values(array_filter($rows, static fn (OnlineLoungeCamera $camera, int $index): bool => ($gone[$index] ?? false) === false, ARRAY_FILTER_USE_BOTH));
    }

    /**
     * Was the device a shown camera was turned on from gone since (LiveVideoVoices::pagesAreGone())?
     */
    public function cameraIsGone(OnlineLoungeCamera $camera): bool
    {
        return $camera->isShown() && $this->shownOf([$camera]) === [];
    }

    /**
     * Participant ids whose camera a host stopped in this lounge (the moderation page)
     *
     * @return list<string>
     */
    public function stoppedCameras(string $scope): array
    {
        return self::stoppedIn($this->onlineLoungeCameraRepository->allOf($scope));
    }

    /**
     * @param list<OnlineLoungeCamera> $rows
     * @return list<string>
     */
    private static function stoppedIn(array $rows): array
    {
        $stopped = [];

        foreach ($rows as $camera) {
            if ($camera->isStopped()) {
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
        $puzzles = $this->competitionRoundPuzzleRepository->puzzleIdsOfRounds($day->rounds);

        foreach ($day->rounds as $round) {
            $clock = RoundClock::fromRound($round, $now);
            $roundId = strtolower($round->id->toString());
            $facts[$roundId] = [
                'started' => $clock->status === RoundClock::RUNNING || $clock->status === RoundClock::ENDED,
                'puzzles' => $puzzles[$roundId] ?? [],
            ];
        }

        return $facts;
    }

    /**
     * @return LoungeVenueAnswer
     */
    public function compute(LoungeDay $day): array
    {
        return $this->build($day)['venue'];
    }

    /**
     * The shared answer, with the cameras a host stopped and every camera row's video id - from one read of the rows
     *
     * @return array{venue: LoungeVenueAnswer, stopped: list<string>, turnedOff: list<string>, identities: array<string, string>, devices: array<string, string>, lapsed: list<string>}
     */
    private function build(LoungeDay $day): array
    {
        // Before anything is read: the answer is never newer than it says
        $builtAtMs = RoundClock::milliseconds($this->clock->now());
        $voices = [];
        $cameras = [];
        $seen = [];
        $rows = $this->onlineLoungeCameraRepository->allOf($day->scope);
        $identities = [];
        $devices = [];

        foreach ($rows as $row) {
            if ($row->presenceKey !== null) {
                $devices[strtolower($row->participant->id->toString())] = $row->presenceKey;
            }

            if ($row->customParticipantId !== null) {
                $identities[strtolower($row->participant->id->toString())] = $row->customParticipantId;
            }
        }

        $open = $day->isOpenAt($this->clock->now());
        // Shown only while its person may be in the lounge NOW (LoungeAccess): a camera turned on while they waited for
        // their round is out the moment its clock runs - their puzzle on it - and back after their Done; a closed lounge
        // shows none. A rule of reading - the row stays as it was written
        $shown = $open ? $this->shownNow($day, $rows) : [];
        $solving = $this->loungeAccess->stillSolvingAmong($day, array_map(
            static fn (OnlineLoungeCamera $camera): string => strtolower($camera->participant->id->toString()),
            $shown,
        ));
        $shownNow = array_values(array_filter(
            $shown,
            static fn (OnlineLoungeCamera $camera): bool => !isset($solving[strtolower($camera->participant->id->toString())]),
        ));
        $deviceOf = [];

        foreach ($shownNow as $camera) {
            $deviceOf[strtolower($camera->participant->id->toString())] = $camera->presenceKey;
        }

        $connections = $this->loungeCameraDevices->connectionsOf($day, $deviceOf);

        foreach ($shownNow as $camera) {
            $cameras[] = [
                'kind' => 'participant',
                'id' => strtolower($camera->participant->id->toString()),
                'round' => $camera->presenceRoundId,
                'video' => $camera->customParticipantId,
                'connection' => $connections[strtolower($camera->participant->id->toString())] ?? null,
            ];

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

        $venue = [
            'open' => $open,
            'opensAtMs' => RoundClock::milliseconds($day->opensAt),
            'closesAtMs' => RoundClock::milliseconds($day->closesAt()),
            'changesAtMs' => $this->loungeAccess->nextChangeAt($day),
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
            'builtAtMs' => $builtAtMs,
        ];

        $turnedOff = [];
        $lapsed = [];

        foreach ($rows as $row) {
            if ($open && $row->isShown() && !in_array($row, $shown, true)) {
                $lapsed[] = $row->id->toString() . '.' . RoundClock::milliseconds($row->shownAt);
            }

            if ($row->isTurnedOff()) {
                $turnedOff[] = strtolower($row->participant->id->toString());
            }
        }

        return ['venue' => $venue, 'stopped' => self::stoppedIn($rows), 'turnedOff' => $turnedOff, 'identities' => $identities, 'devices' => $devices, 'lapsed' => $this->loungeLapsesTold->untold($day->scope, $lapsed)];
    }

    public function forget(string $scope): void
    {
        $this->sharedAnswers->changed(self::GENERATION_KEY_PREFIX . self::cacheKey($scope));
    }

    /**
     * A cache key may not hold `:` (PSR-6's reserved characters)
     */
    private static function cacheKey(string $scope): string
    {
        return str_replace(':', '.', strtolower($scope));
    }
}
