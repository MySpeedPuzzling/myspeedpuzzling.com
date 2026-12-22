<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\Lounge;

use SpeedPuzzling\Web\Value\LoungeDay;
use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Entity\CompetitionParticipant;
use SpeedPuzzling\Web\Entity\CompetitionRound;
use SpeedPuzzling\Web\Entity\OnlineLoungeCamera;
use SpeedPuzzling\Web\Entity\OnlineTable;
use SpeedPuzzling\Web\Entity\OnlineTableSeat;
use SpeedPuzzling\Web\Repository\OnlineTableRepository;
use SpeedPuzzling\Web\Value\LiveVideoScope;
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
 *   Only microphones that count (LoungeAccess::countingAmong()), in `voices` (so in `me.voice` too) and `heard` alike: one
 *   opened while waiting for a round is off from a minute before its start on, also after their Done - until they tap
 *   again or a host lets them speak;
 * - `heard`: the hall's voices list for the video (LiveVideoVoices::listOf(): `h:*` and the numbers of the open voices) -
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
 * - `tables` (F3, LoungeTables - the read rule): the open tables by number `{id, number, name, knock, seats, knocks, hosts,
 *   closesAtMs, countdownFromMs}` - `seats` / `knocks` participant ids whose seat counts now (never a name; `name` is the
 *   opener's text, drawn by `textContent`), `hosts` how many hosts visit (the table says "A moderator is here");
 *   `tablesOpenable`: whether "Open a table" may be offered (fewer than 25, not called back for a round). A viewer's own
 *   table, with the video ids of who sits there, is tableOf() - told to them alone.
 *
 * The stage (E) comes here too.
 *
 * **Per viewer** (forViewer()): whom they blocked is left out of everything, and a camera that might show a puzzle the
 * viewer has still to solve today is left out of `cameras` and `seen` (cameraHidesASecret()).
 *
 * @phpstan-type LoungeCameraRef array{kind: string, id: string, round: null|string, video: null|string, connection: null|string}
 * @phpstan-import-type OnlinePersonRow from GetOnlinePeople
 * @phpstan-type LoungeTableRef array{id: string, number: int, name: null|string, knock: bool, seats: list<string>, knocks: list<string>, hosts: int, closesAtMs: int, countdownFromMs: null|int}
 * @phpstan-type LoungeVenueAnswer array{open: bool, opensAtMs: int, closesAtMs: int, changesAtMs: null|int, chat: string, handsForced: bool, maxVoices: int, voices: list<string>, hands: list<string>, heard: list<string>, cameras: list<LoungeCameraRef>, seen: list<string>, tables: list<LoungeTableRef>, tablesOpenable: bool, maxTables: int, maxSeats: int, builtAtMs: int}
 * @phpstan-type LoungeRoundFacts array<string, array{started: bool, puzzles: list<string>}>
 * @phpstan-type LoungeTableVideos array<string, string>
 * @phpstan-type LoungeCached array{venue: LoungeVenueAnswer, rounds: LoungeRoundFacts, stopped: list<string>, turnedOff: list<string>, identities: array<string, string>, devices: array<string, string>, lapsed: list<string>, tableVideos: LoungeTableVideos, tablePlayers: array<string, string>, tableTidy: null|string}
 * @phpstan-type LoungeOwnTable array{id: string, status: string, knocks: list<string>, voices: list<string>, cameras: list<string>, seats: array<string, null|string>, moderator: bool}
 *
 * **One read of a viewer costs the same whatever the number of cameras** (LoungeVenueQueryCountTest): the shared part
 * reads the day's camera rows once (and the presence of their people: LiveVideoVoices::pagesAreGone(), LoungeCameraDevices::connectionsOf()), and
 * keeps what the viewers' filters need beside it - the cameras a host stopped (`me.camera`), every camera's video id
 * (withoutCameras()), the day's rounds (cameraHidesASecret()).
 */
final readonly class LoungeVenue
{
    // v8: cameras (F2), v9: tables (F3), kept as SharedAnswers does - never read an answer of a release before
    public const string KEY_PREFIX = 'online_lounge.v9.';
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
        private LoungeTables $loungeTables,
        private OnlineTableRepository $onlineTableRepository,
        private ClockInterface $clock,
    ) {
    }

    /**
     * Something of the tables' rows to tidy (TidyOnlineTables) - a fingerprint of it, null: nothing (LoungeTablesTidy)
     */
    public function tableTidyOf(LoungeDay $day): null|string
    {
        return $this->cached($day)['tableTidy'];
    }

    /**
     * The viewer's own table (F3), told to them alone - null when no seat or knock of theirs counts:
     * `{id, status: sitting|knocking, knocks, voices, cameras, seats, moderator}`. Only for who sits there: the knocks
     * waiting for an answer, `voices` (for the session's setVoices(): every host - a visiting one is heard - and the video
     * ids of the others sitting there, less whom the viewer blocked), `cameras` (setCameras(): of those only a camera the
     * hall shows this viewer now - `$hallCameras`, forViewer()'s own list, so every rule of the hall's cameras holds), `seats`
     * (participant id => video id or null: their name comes from `people`; null = no video for them, a chat at the table),
     * `moderator` = a host visits. A knocker learns only that they knock.
     *
     * @param list<string> $blocked player ids the viewer blocked
     * @param list<LoungeCameraRef> $hallCameras the hall's cameras as forViewer() gives them to this viewer
     * @param list<string> $blockers player ids who blocked the viewer - at a table a block counts both ways: neither is
     *                               listed, heard nor seen by the other
     * @return null|LoungeOwnTable
     */
    public function tableOf(LoungeDay $day, string $viewerParticipantId, array $blocked, null|CompetitionRound $viewerRound, null|string $viewerPlayerId, array $hallCameras = [], array $blockers = []): null|array
    {
        $cached = $this->cached($day);
        $viewerParticipantId = strtolower($viewerParticipantId);

        foreach ($cached['venue']['tables'] as $table) {
            $knocking = in_array($viewerParticipantId, $table['knocks'], true);

            if ($knocking) {
                return ['id' => $table['id'], 'status' => 'knocking', 'knocks' => [], 'voices' => [], 'cameras' => [], 'seats' => [], 'moderator' => $table['hosts'] > 0];
            }

            if (!in_array($viewerParticipantId, $table['seats'], true)) {
                continue;
            }

            $eitherWay = array_values(array_unique(array_map(strtolower(...), [...$blocked, ...$blockers])));
            $hiddenByViewer = $eitherWay === []
                ? []
                : $this->hiddenAtTables($cached, $this->onlinePeopleDirectory->of($day->competitionId)['people'], $viewerRound, $viewerPlayerId === null ? null : strtolower($viewerPlayerId), $eitherWay);
            $others = array_values(array_filter($table['seats'], static fn (string $id): bool => $id !== $viewerParticipantId && !isset($hiddenByViewer[$id])));
            // A camera at the table is one the hall would show this viewer - the hall's own list for them (forViewer(): a
            // host's stop, the person's Off, the connection, blocks both ways, a puzzle still to solve, AdvanceCamera),
            // never a rule of its own
            $shownInHall = [];

            foreach ($hallCameras as $camera) {
                if ($camera['kind'] === 'participant' && $camera['video'] !== null) {
                    $shownInHall[strtolower($camera['id'])] = $camera['video'];
                }
            }

            $voices = [LiveVideoVoices::EVERY_HOST];
            $cameras = [LiveVideoVoices::EVERY_HOST];
            $seats = [];

            foreach ($others as $id) {
                $video = $cached['tableVideos'][$id] ?? null;
                $seats[$id] = $video;

                if ($video === null) {
                    continue;
                }

                $voices[] = $video;

                if (($shownInHall[$id] ?? null) === $video) {
                    $cameras[] = $video;
                }
            }

            return [
                'id' => $table['id'],
                'status' => 'sitting',
                'knocks' => array_values(array_filter($table['knocks'], static fn (string $id): bool => !isset($hiddenByViewer[$id]))),
                'voices' => $voices,
                'cameras' => $cameras,
                'seats' => $seats,
                'moderator' => $table['hosts'] > 0,
            ];
        }

        return null;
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
     *   counts both ways for it) - one statement, only with cameras;
     * - **no camera that might show a puzzle the viewer has still to solve** (cameraHidesASecret()).
     *
     * @param list<string> $blocked player ids the viewer blocked
     * @param null|string $viewerParticipantId the link's participant (null: only the blocks count)
     * @param null|list<string> $blockers player ids who blocked the viewer (GetOnlinePeople::relationsOf() `blockers`;
     *                                    null: read here) - their cameras are not shown, and at the tables a block counts
     *                                    both ways
     * @return LoungeVenueAnswer
     */
    public function forViewer(
        LoungeDay $day,
        array $blocked,
        null|string $viewerParticipantId = null,
        null|CompetitionRound $viewerRound = null,
        null|string $viewerPlayerId = null,
        null|array $blockers = null,
    ): array {
        $cached = $this->cached($day);
        $venue = $cached['venue'];
        $blocked = array_map(strtolower(...), $blocked);

        if ($blocked !== []) {
            $venue = $this->withoutBlocked($day, $venue, $cached['identities'], $blocked, $viewerRound, $viewerPlayerId === null ? null : strtolower($viewerPlayerId));
        }

        // Who blocked the viewer: handed in (read with the viewer's other relations, no statement more) or read here once
        // when there is a camera or a table it could hide
        if ($blockers === null) {
            $blockers = $viewerPlayerId !== null && ($venue['cameras'] !== [] || $venue['tables'] !== [])
                ? $this->getOnlinePeople->blockersOf(strtolower($viewerPlayerId))
                : [];
        }

        $blockers = array_map(strtolower(...), $blockers);

        // Tables (F3): a block counts both ways at a table - whom the viewer blocked and who blocked them is not listed at
        // any table (the count is of whom they see); the two never sit together (JoinOnlineTableHandler)
        $eitherWay = array_values(array_unique([...$blocked, ...$blockers]));

        if ($eitherWay !== [] && $venue['tables'] !== []) {
            $hidden = $this->hiddenAtTables(
                $cached,
                $this->onlinePeopleDirectory->of($day->competitionId)['people'],
                $viewerRound,
                $viewerPlayerId === null ? null : strtolower($viewerPlayerId),
                $eitherWay,
            );

            $self = $viewerParticipantId === null ? null : strtolower($viewerParticipantId);
            $kept = [];

            foreach ($venue['tables'] as $table) {
                $seats = array_values(array_filter($table['seats'], static fn (string $id): bool => !isset($hidden[$id])));
                $knocks = array_values(array_filter($table['knocks'], static fn (string $id): bool => !isset($hidden[$id])));
                $theirs = $self !== null && (in_array($self, $table['seats'], true) || in_array($self, $table['knocks'], true));

                // A table where somebody blocked either way sits or knocks is not listed at all (a join there is refused
                // as "full or closed to you" - a listed table of 2 that refuses would hint at a hidden third), unless the
                // viewer is at it themselves (a block made while both sat there)
                if (!$theirs && (count($seats) !== count($table['seats']) || count($knocks) !== count($table['knocks']))) {
                    continue;
                }

                // A table opened by somebody blocked either way: no name (the page says "Table 3"), as no line of theirs
                if (isset($hidden['t:' . $table['id']])) {
                    $table['name'] = null;
                }

                $kept[] = [...$table, 'seats' => $seats, 'knocks' => $knocks];
            }

            $venue['tables'] = $kept;
        }

        if ($viewerPlayerId !== null && $venue['cameras'] !== []) {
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

        foreach ($this->onlinePeopleDirectory->of($day->firstRound()->competition->id->toString())['people'] as $row) {
            $roundsOf[$row['id']] = array_values(array_filter($row['rounds'], static fn (string $roundId): bool => isset($rounds[$roundId])));
        }

        $viewerRounds = $roundsOf[$viewerParticipantId] ?? [];
        $hidden = [];

        foreach ($venue['cameras'] as $camera) {
            if ($camera['id'] === $viewerParticipantId) {
                continue;
            }

            if (!isset($roundsOf[$camera['id']]) || self::cameraHidesASecret($roundsOf[$camera['id']], $viewerRounds, $rounds)) {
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
     */
    public static function cameraHidesASecret(array $cameraRounds, array $viewerRounds, array $rounds): bool
    {
        $shown = [];
        $shownAny = false;
        $toSolve = [];
        $toSolveAny = false;

        foreach ($cameraRounds as $roundId) {
            if (isset($rounds[$roundId]) && $rounds[$roundId]['started']) {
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
     * @return array{venue: LoungeVenueAnswer, stopped: list<string>, turnedOff: list<string>, identities: array<string, string>, devices: array<string, string>, lapsed: list<string>, tableVideos: LoungeTableVideos, tablePlayers: array<string, string>, tableTidy: null|string}
     */
    private function build(LoungeDay $day): array
    {
        // Before anything is read: the answer is never newer than it says
        $builtAtMs = RoundClock::milliseconds($this->clock->now());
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
        // shows none. A rule of reading - the row stays as it was written. And nobody's who solves a round in advance
        // that has not ended (AdvanceCamera), whoever looks
        $shown = $open ? $this->shownNow($day, $rows) : [];
        $without = $this->loungeAccess->withoutCameraAmong($day, array_map(
            static fn (OnlineLoungeCamera $camera): string => strtolower($camera->participant->id->toString()),
            $shown,
        ));
        $shownNow = array_values(array_filter(
            $shown,
            static fn (OnlineLoungeCamera $camera): bool => !isset($without[strtolower($camera->participant->id->toString())]),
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

        $openVoices = $this->loungeAccess->countingAmong($day, $this->liveVideoVoices->open($day->scope));
        ['tables' => $tables, 'videos' => $tableVideos, 'players' => $tablePlayers, 'tidy' => $tableTidy, 'changesAtMs' => $tablesChangeAtMs] = $this->tables($day);
        $changesAtMs = array_filter([$this->loungeAccess->nextChangeAt($day), $tablesChangeAtMs], is_int(...));

        $venue = [
            'open' => $open,
            'opensAtMs' => RoundClock::milliseconds($day->opensAt),
            'closesAtMs' => RoundClock::milliseconds($day->closesAt()),
            'changesAtMs' => $changesAtMs === [] ? null : min($changesAtMs),
            'chat' => $day->chat()->value,
            'handsForced' => $day->handsForced(),
            'maxVoices' => LoungeVoices::MAX_OPEN,
            'voices' => array_values(array_unique(LoungeVoices::participantsOf($openVoices))),
            'hands' => array_map(
                static fn (OnlineRaisedHand $hand): string => strtolower($hand->participant->id->toString()),
                $this->onlineRaisedHandRepository->inLine($day->scope),
            ),
            'heard' => LiveVideoVoices::listOf($openVoices),
            'cameras' => $cameras,
            'seen' => [LiveVideoVoices::EVERY_HOST, ...$seen],
            'tables' => $open ? $tables : [],
            'tablesOpenable' => $open && LoungeTables::countingTowardsTheCap($tables) < LoungeTables::MAX_TABLES && $this->loungeTables->mayOpenNow($day),
            'maxTables' => LoungeTables::MAX_TABLES,
            'maxSeats' => LoungeTables::MAX_SEATS,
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

        return [
            'venue' => $venue,
            'stopped' => self::stoppedIn($rows),
            'turnedOff' => $turnedOff,
            'identities' => $identities,
            'devices' => $devices,
            'lapsed' => $this->loungeLapsesTold->untold($day->scope, $lapsed),
            'tableVideos' => $tableVideos,
            'tablePlayers' => $tablePlayers,
            'tableTidy' => $tableTidy,
        ];
    }

    /**
     * Who at the tables the viewer must not see: the directory's rule (OnlinePeople::hiddenParticipants() - a blocked
     * person and their pair or team) and, for somebody the directory does not list (an event's person entered in no
     * round), their player read from their seat - **never listed by a block**, whoever they are
     *
     * @param LoungeCached $cached
     * @param list<OnlinePersonRow> $people
     * @param list<string> $players player ids (blocked by the viewer, or who blocked the viewer)
     * @return array<string, true> participant ids
     */
    private function hiddenAtTables(array $cached, array $people, null|CompetitionRound $viewerRound, null|string $viewerPlayerId, array $players): array
    {
        if ($players === []) {
            return [];
        }

        $players = array_map(strtolower(...), $players);
        $hidden = OnlinePeople::hiddenParticipants($people, $viewerRound, $viewerPlayerId, $players);

        foreach ($cached['tablePlayers'] as $participantId => $playerId) {
            if (in_array($playerId, $players, true)) {
                $hidden[$participantId] = true;
            }
        }

        return $hidden;
    }

    /**
     * The open tables of the shared answer (LoungeTables - two statements, one without tables), the video ids of whoever
     * sits there (their number of the day, from the event's directory), what of the rows wants tidying and when the tables
     * change by the clock alone
     *
     * @return array{tables: list<LoungeTableRef>, videos: LoungeTableVideos, players: array<string, string>, tidy: null|string, changesAtMs: null|int}
     */
    private function tables(LoungeDay $day): array
    {
        $worked = $this->loungeTables->worked($day, $this->onlineTableRepository->notClosedOf($day->scope));

        if ($worked['open'] === [] && $worked['due'] === []) {
            return ['tables' => [], 'videos' => [], 'players' => [], 'tidy' => null, 'changesAtMs' => null];
        }

        $numbers = [];
        $dayOfVideo = LiveVideoScope::day($day->firstRound());

        foreach ($this->onlinePeopleDirectory->of($day->competitionId)['people'] as $row) {
            if (isset($row['numbers'][$dayOfVideo])) {
                $numbers[$row['id']] = $row['numbers'][$dayOfVideo];
            }
        }

        $idsOf = static fn (array $seats): array => array_map(
            static fn (OnlineTableSeat $seat): string => strtolower((string) $seat->participant?->id->toString()),
            $seats,
        );
        $tables = [];
        $videos = [];
        $players = [];
        $tidy = array_map(static fn (OnlineTable $table): string => 'c' . $table->id->toString(), $worked['due']);

        foreach ($worked['open'] as $open) {
            $seats = $idsOf($open['seats']);

            foreach ($seats as $id) {
                if (isset($numbers[$id])) {
                    $videos[$id] = $numbers[$id];
                }
            }

            foreach ([...$open['seats'], ...$open['knocks']] as $seat) {
                $player = $seat->participant?->player?->id->toString();

                if ($player !== null) {
                    $players[strtolower($seat->participant->id->toString())] = strtolower($player);
                }
            }

            // The table's name is its opener's text: hidden from whoever blocked them, like their chat lines (key `t:{table}`)
            $opener = $open['table']->openedBy?->player?->id->toString();

            if ($opener !== null) {
                $players['t:' . $open['table']->id->toString()] = strtolower($opener);
            }

            foreach ($open['stale'] as $seat) {
                $tidy[] = 's' . $seat->id->toString();
            }

            if ($seats === [] && $open['table']->emptySince === null) {
                $tidy[] = 'e' . $open['table']->id->toString();
            }

            $tables[] = [
                'id' => $open['table']->id->toString(),
                'number' => $open['table']->number,
                'name' => $open['table']->name,
                'knock' => $open['table']->knockFirst,
                'seats' => $seats,
                'knocks' => $idsOf($open['knocks']),
                'hosts' => count($open['visits']),
                'closesAtMs' => $open['closesAtMs'],
                'countdownFromMs' => $open['countdownFromMs'],
            ];
        }

        return [
            'tables' => $tables,
            'videos' => $videos,
            'players' => $players,
            'tidy' => $tidy === [] ? null : substr(sha1(implode(',', $tidy)), 0, 16),
            'changesAtMs' => $this->loungeTables->nextChangeAtMs($worked['open']),
        ];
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
