<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\OnlineRounds;

use DateTimeImmutable;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use SpeedPuzzling\Web\Entity\CompetitionRound;
use SpeedPuzzling\Web\Entity\OnlineEntry;
use SpeedPuzzling\Web\Entity\OnlineEntryDevice;
use SpeedPuzzling\Web\Query\GetOnlineTeamMembers;
use SpeedPuzzling\Web\Repository\OnlineEntryDeviceRepository;
use SpeedPuzzling\Web\Repository\OnlineEntryEventRepository;
use SpeedPuzzling\Web\Repository\OnlineEntryRepository;
use SpeedPuzzling\Web\Repository\OnlinePairingCodeRepository;
use SpeedPuzzling\Web\Repository\OnlineStageSettingsRepository;
use SpeedPuzzling\Web\Services\OfficialResultsSubscription;
use SpeedPuzzling\Web\Value\OnlineAccessContext;
use SpeedPuzzling\Web\Value\OnlineCameraMode;
use SpeedPuzzling\Web\Value\OnlineEventType;
use SpeedPuzzling\Web\Value\OnlineFinishPictures;
use SpeedPuzzling\Web\Value\OnlineFinishRule;
use SpeedPuzzling\Web\Value\OnlineFinishTap;
use SpeedPuzzling\Web\Value\OnlineReviewAssessment;
use SpeedPuzzling\Web\Value\OnlineParticipantSettings;
use SpeedPuzzling\Web\Value\OnlineReviewStatus;
use SpeedPuzzling\Web\Value\OnlineWaitsForHost;
use SpeedPuzzling\Web\Value\PuzzleHideMode;
use SpeedPuzzling\Web\Value\RoundClock;

/**
 * The state a participant's page lives on (`GET /api/compete/{token}/state`, docs/features/online-competitions/
 * implementation-plan.md §3.1): who they are, the round their page is about now with its clock and settings, their
 * entry, and the subscription to the stopwatch topics of every round of the event with online timing (the shown round's
 * first): a start of another round than the one shown reaches the phone by push too.
 *
 * - `asOfMs` is when the rows were read, `serverNowMs` when the answer was made - the page keeps whichever state is
 *   newest by `asOfMs`, so a slow answer never overwrites a newer push.
 * - `round` is null while the competition has no round with online timing; its clock fields are RoundClock's
 *   (`status`, `startedAtMs`, `stoppedAtMs`, `endsAtMs`, `minutesLimit`, `stateHash`), its `settings` the online timing
 *   settings the phone uses and `settingsHash` their hash (OnlineParticipantSettings) - a heartbeat answer naming
 *   another one sends the phone to fetch the state again, like another `stateHash`.
 * - `heldForEnd` (only then present, `true`): the round ended while this participant was still puzzling and their end is
 *   not answered - the page stays on it although another round is next (OnlineAccess::roundWithOpenEnd()) and asks the
 *   state again every few seconds, so it moves on as soon as the end is answered or the next round's countdown begins.
 * - `extraEndsAtMs` (only in a round with extra time, docs/features/online-competitions/extra-time.md): when the extra
 *   time after the limit ends (RoundClock::$extraEndsAtMs) - the clock's own fields keep ended = the limit. The entry
 *   then carries `runStops`, the run's "I have not finished" of every device with whether each was taken back.
 * - `piecesTotal` is the piece count of the round's one puzzle - null with several puzzles, or while it is kept secret
 *   entirely until the round starts.
 * - `puzzle` (join-link.md §3.5, the puzzle at GO) is the round's one puzzle `{name, brand, pieces, imageUrl}` only once
 *   RoundPuzzlesVisibleNow shows it to the public (OnlineRoundPuzzle) - null with several puzzles and while its name is
 *   kept secret; `imageUrl` (the images proxy) only once its picture is out. `puzzleReveal` says that a reveal still
 *   keeps something of it back - `held` `name` (hidden entirely) or `image` (picture only), `atMs` the next moment
 *   something comes out (null: not known - a manual reveal, a stopwatch reveal before its start), `atGo` whether it
 *   comes out at the round's start (a stopwatch reveal), `pieces` the piece count of a puzzle hidden entirely (the one
 *   thing of it ever shown, 2026-12-21; null otherwise) - nothing else of the puzzle; null when nothing is held back.
 *   While something is held back `stateHash` is not the round clock's own (OnlineRoundPuzzleNow::stateHash()), so it
 *   changes at the reveal and the phones fetch their state; the heartbeat answers the same hash (OnlineAccessLight).
 * - `entry` is null when the participant is not entered in the round; before their phone's first contact it holds the
 *   defaults. `taps` counts the Finished taps that were not undone, `candidates` the finish candidates - both of the
 *   round's current run only (a run is one start of the round clock: events from `startedAtMs` on; before the first
 *   start or after a Reset there is none). The reported pieces and the review are the current run's too (a Reset clears
 *   them - OnlineEntry::startFreshRun()).
 *   Two devices (venue.md §4): `finish` is the finish that stands - of whichever device of the entry
 *   (`{eventId, momentMs, deviceId, lastMomentMs}`, OnlineFinishRule with "Keep puzzling" taking it back, a confirmed
 *   result's moment frozen; null: none), `runTaps` the run's Finished taps inside the round in the order the server got
 *   them (`{eventId, momentMs, deviceId, receivedAtMs, undone, continued, takenBackAtMs}` - the page's own judgement runs the same rule
 *   over them and its taps not sent yet: compete_flow.js pageFinish()), `devices` the entry's devices in a pairing
 *   (`{deviceId, camera, controls, sound, lastSeenMs}` - `lastSeenMs` when the server heard from it last, a heartbeat
 *   (OnlinePresence) or its events, null when not known now: never read as silence; empty for a device alone; with any, or any `pairs`, or in a pair/team, `mercure` also lists the entry's private
 *   signal topic, OnlineEntryLiveSignal), `pairs` which devices were paired with a code for this link - the device that
 *   showed it, the one that typed it (OnlineDevicePairs): a page whose device is in none is a device alone. `waitsForHost: true`, only then: in
 *   a round that confirms by itself, the finish (or the pieces) came too late after its own moment to be confirmed so
 *   (OnlineLateReport) and nobody decided yet. `waitsForPictures: true` besides it when the reason is a camera round without
 *   pictures around the finish (OnlineFinishPictures) - once the confirmation had its turn; `waitsAfterRemoval: true` when it came after a host
 *   removed the confirmed result (OnlineReviewAssessment::isFinishAfterRemoval() - `review` is then pending, whatever was
 *   decided before it). `decidedByPerson`, only then: the
 *   official result a person decided (OnlineReviewAssessment::decidedByPerson() - confirmed, typed, qualified, published),
 *   as RoundEntryResult::toWire() - the page shows it as final.
 * - `team` (join-link.md §3.3): the participant's pair/team in a pair/team round - null in a solo round or when not in
 *   one. `name` is its display name (RoundResultEntry::displayName(): the team's name, else the members' names joined by
 *   ", "), `members` the going members in the organiser's order - the organiser's names only, never a linked player's id,
 *   code or profile (a teammate private or blocked elsewhere stays so here). `everyoneHasLink`: every going member holds
 *   a personal link (false for a team that joined through the join link - only its captain has one). `entry` is then the
 *   team's one online entry, whichever member's link this is.
 *
 * @phpstan-type OnlineStateRound array{
 *     id: string,
 *     name: string,
 *     minutesLimit: int,
 *     piecesTotal: null|int,
 *     puzzle: null|array{name: string, brand: null|string, pieces: int, imageUrl: null|string},
 *     puzzleReveal: null|array{held: string, atMs: null|int, atGo: bool, pieces: null|int},
 *     status: RoundClock::WAITING|RoundClock::SCHEDULED|RoundClock::RUNNING|RoundClock::ENDED,
 *     startedAtMs: null|int,
 *     stoppedAtMs: null|int,
 *     endsAtMs: null|int,
 *     extraEndsAtMs?: int,
 *     stateHash: string,
 *     settings: array{detection: string, video: bool, seeEachOther: bool, studio: bool, unfinishedMeasure: string, camera?: string, autoConfirm?: bool, asksReady?: false, extraMinutes?: int, hall?: true, callsWhilePuzzling?: string, callsSinceMs?: null|int},
 *     settingsHash: string,
 *     heldForEnd?: true,
 *     awaits?: 'to_confirm'|'nobody',
 *     notConfirmed?: true,
 * }
 * @phpstan-type OnlineStateEntry array{
 *     confirmedMomentMs: null|int,
 *     candidates: int,
 *     taps: int,
 *     reportedPieces: null|int,
 *     review: string,
 *     finish: null|array{eventId: string, momentMs: int, deviceId: string, lastMomentMs: int},
 *     runTaps: list<array{eventId: string, momentMs: int, deviceId: string, receivedAtMs: int, undone: bool, continued: bool, takenBackAtMs: int|null}>,
 *     devices: list<array{deviceId: string, camera: bool, controls: bool, sound: bool, lastSeenMs: null|int}>,
 *     pairs: list<array{string, string}>,
 *     runStops?: list<array{eventId: string, momentMs: int, deviceId: string, undone: bool}>,
 *     waitsForHost?: bool,
 *     waitsForPictures?: bool,
 *     waitsAfterRemoval?: true,
 *     noResult?: true,
 *     decidedByPerson?: null|array{seconds: int}|array{piecesPlaced: int}|array{didNotStart: true},
 * }
 * @phpstan-type OnlineState array{
 *     solvedInAdvance?: true,
 *     nextRound?: array{id: string, name: string, startsAtMs: null|int, staysUntilMs: null|int},
 *     earlierRounds?: true,
 *     calledAtMs?: int,
 *     serverNowMs: int,
 *     asOfMs: int,
 *     participant: array{id: string, name: string, connectedPlayer: null|array{id: string, name: null|string, code: string}, timelapse: bool, timelapseOffered: bool},
 *     competition: array{id: string, name: string},
 *     round: null|OnlineStateRound,
 *     entry: null|OnlineStateEntry,
 *     team: null|array{id: string, name: string, members: list<array{name: string}>, everyoneHasLink: bool, severalLinks?: true},
 *     mercure: null|array{url: string, topics: list<string>, token: string, expiresAt: string, expiresIn: int},
 * }
 */
readonly final class OnlineRoundState
{
    public function __construct(
        private OnlineEntryRepository $onlineEntryRepository,
        private OnlineEntryEventRepository $onlineEntryEventRepository,
        private OnlineEntryDeviceRepository $onlineEntryDeviceRepository,
        private OnlinePairingCodeRepository $onlinePairingCodeRepository,
        private OfficialResultsSubscription $officialResultsSubscription,
        private GetOnlineTeamMembers $getOnlineTeamMembers,
        private ClockInterface $clock,
        private OnlineRoundPuzzle $onlineRoundPuzzle,
        private OnlinePresence $onlinePresence,
        private LoggerInterface $logger,
        private OnlineTimelapseSettings $onlineTimelapseSettings,
        private NextRoundTaps $nextRoundTaps,
        private OnlineStageSettingsRepository $onlineStageSettingsRepository,
    ) {
    }

    /**
     * @return OnlineState
     */
    public function forParticipant(OnlineAccessContext $context): array
    {
        $participant = $context->participant;
        $player = $participant->player;
        $round = $this->round($context);
        $entry = $this->entry($context);
        // Only an entry whose devices compete in a pairing (or were paired with a code and are not ready yet) follows its
        // signal topic - and the one of a pair/team, whose other phones read what their one phone recorded. One person's
        // link on one device keeps its topics
        $signalled = $context->entry !== null && $entry !== null && ($context->entry->team !== null || $entry['devices'] !== [] || $entry['pairs'] !== [])
            ? OnlineEntryLiveSignal::keyOf($context->entry)
            : null;
        $mercure = $context->round === null
            ? null
            : $this->officialResultsSubscription->forOnlineParticipantOfEvent($context->round->id->toString(), $context->onlineRoundIds, $signalled);

        $calledAtMs = $context->round !== null && $context->nextRound === null && $context->earlierRoundEnded
            ? $this->nextRoundTaps->calledAt($context->round->id->toString())
            : null;

        return [
            // Only then (venue-parts.md §7): their page of the round says so, the panel of the card has the words
            ...($context->solvedInAdvance ? ['solvedInAdvance' => true] : []),
            // Only then (README §5.4 "After a round"): what comes next for a page that stays with the round that ended ...
            ...($context->nextRound === null ? [] : ['nextRound' => [
                'id' => $context->nextRound->id->toString(),
                'name' => $context->nextRound->name,
                // Null: its day or its time is not set yet
                'startsAtMs' => $context->nextRound->isStartKnown() ? RoundClock::milliseconds($context->nextRound->startsAt) : null,
                'staysUntilMs' => $context->staysUntilMs,
            ]]),
            // ... and that another round is over: the page reads their own results of those (earlier_rounds_panel.js)
            ...($context->earlierRoundEnded ? ['earlierRounds' => true] : []),
            // ... and when the hosts last called everybody to the round they are about to get ready for: a page that still
            // stays with the one before goes on without waiting (compete_flow.js goesOnByItself())
            ...($calledAtMs === null ? [] : ['calledAtMs' => $calledAtMs]),
            // Taken once everything is read - every answer is also a clock sample for the phone
            'serverNowMs' => RoundClock::milliseconds($this->clock->now()),
            'asOfMs' => $context->asOfMs,
            'participant' => [
                'id' => $participant->id->toString(),
                'name' => $participant->name,
                'connectedPlayer' => $player === null ? null : [
                    'id' => $player->id->toString(),
                    'name' => $player->name,
                    'code' => $player->code,
                ],
                // "Make my time-lapse" (venue.md §5): offered at all (ONLINE_TIMELAPSE), and its pictures are taken - offered,
                // the switch on, the media consent not withdrawn
                'timelapse' => $this->onlineTimelapseSettings->isOn() && $participant->wantsOnlineTimelapse(),
                'timelapseOffered' => $this->onlineTimelapseSettings->isOn(),
            ],
            'competition' => [
                'id' => $context->competition->id->toString(),
                'name' => $context->competition->name,
            ],
            'round' => $round,
            'entry' => $entry,
            'team' => $this->team($context),
            'mercure' => $mercure,
        ];
    }

    /**
     * @return null|OnlineStateRound
     */
    private function round(OnlineAccessContext $context): null|array
    {
        $round = $context->round;
        $onlineRound = $context->onlineRound;
        $clock = $context->clock;

        if ($round === null || $onlineRound === null || $clock === null) {
            return null;
        }

        // `studio` = the event's "Allow spectators" (venue-parts.md §3 "As built: S")
        $settings = OnlineParticipantSettings::of($onlineRound, $this->onlineStageSettingsRepository->switchesOf($round->competition->id->toString())->spectatorsAllowed);
        $asOf = new DateTimeImmutable('@' . intdiv($context->asOfMs, 1000));
        $puzzle = $this->onlineRoundPuzzle->forRound($round->id->toString(), $asOf);

        $data = [
            'id' => $round->id->toString(),
            'name' => $round->name,
            'minutesLimit' => $clock->minutesLimit,
            'piecesTotal' => self::piecesTotal($round, $asOf),
            // The one wire shape of the round's puzzle - the public watch page's too
            'puzzle' => OnlineRoundPuzzleWire::puzzle($puzzle),
            'puzzleReveal' => OnlineRoundPuzzleWire::reveal($round, $puzzle, $clock->startedAtMs),
            'status' => $clock->status,
            'startedAtMs' => $clock->startedAtMs,
            'stoppedAtMs' => $clock->stoppedAtMs,
            'endsAtMs' => $clock->endsAtMs,
            'stateHash' => $puzzle->stateHash($clock->stateHash()),
            'settings' => $settings->toArray(),
            'settingsHash' => $settings->hash(),
        ];

        // Only for a round with extra time (extra-time.md): when it ends - every other round keeps its keys
        if ($clock->extraEndsAtMs !== null) {
            $data['extraEndsAtMs'] = $clock->extraEndsAtMs;
        }

        // Only on a page held on the round's open end - every other state keeps its keys
        if ($context->heldForEnd) {
            $data['heldForEnd'] = true;
        }

        // Only for somebody who checked in and is not in the round yet (OnlineAccessContext::$awaits)
        if ($context->awaits !== null) {
            $data['awaits'] = $context->awaits;
        }

        // A field of its own: a page from before it says what it said then
        if ($context->notConfirmed) {
            $data['notConfirmed'] = true;
        }

        return $data;
    }

    /**
     * @return null|OnlineStateEntry
     */
    private function entry(OnlineAccessContext $context): null|array
    {
        if ($context->entry === null) {
            return null;
        }

        $onlineEntry = $this->onlineEntryRepository->ofEntry($context->entry->id->toString());
        $runStartedAtMs = $context->clock?->startedAtMs;
        // One statement for the run's finish events (taps, undos, Keep puzzling, candidates) - of every device
        $events = $onlineEntry === null || $runStartedAtMs === null
            ? []
            : $this->onlineEntryEventRepository->finishEventsOfRun($onlineEntry->id->toString(), $runStartedAtMs);
        $counts = array_count_values(array_column($events, 'type'));
        $taps = ($counts[OnlineEventType::FinishButton->value] ?? 0) - ($counts[OnlineEventType::FinishButtonUndone->value] ?? 0);
        $confirmed = $onlineEntry !== null && $onlineEntry->reviewStatus === OnlineReviewStatus::Confirmed;
        [$fromMs, $toMs] = $context->clock === null ? [null, null] : OnlineReviewAssessment::window($context->clock);
        $runTaps = $fromMs === null ? [] : array_values(array_filter(
            OnlineFinishRule::tapsFromEvents($events),
            static fn (OnlineFinishTap $tap): bool => $tap->momentMs >= $fromMs && ($toMs === null || $tap->momentMs <= $toMs),
        ));
        usort($runTaps, static fn (OnlineFinishTap $a, OnlineFinishTap $b): int => [$a->arrivalMs, $a->momentMs, $a->eventId] <=> [$b->arrivalMs, $b->momentMs, $b->eventId]);
        $rule = OnlineFinishRule::of($runTaps, keepPuzzlingTakesBack: true, confirmedMomentMs: $confirmed ? $onlineEntry->confirmedMomentMs : null);
        $finish = $rule->finish;
        $resultHolder = $context->team ?? $context->entry;
        $finishedMs = $finish->momentMs ?? ($onlineEntry?->reportedPieces === null ? null : $context->clock->endsAtMs ?? $context->asOfMs);
        // Another finish after a host removed the confirmed result: nothing is decided about this one
        $afterRemoval = OnlineReviewAssessment::isFinishAfterRemoval(
            $resultHolder->officialResult(),
            $confirmed,
            $resultHolder->round->areResultsPublished(),
            $resultHolder->resultEnteredBy !== null,
            $resultHolder->resultEnteredAt,
            $finishedMs,
            OnlineReviewAssessment::arrivalOf($rule, $events),
        );
        $devices = $onlineEntry === null ? [] : $this->onlineEntryDeviceRepository->ofOnlineEntry($onlineEntry->id->toString());
        $lastSeen = $devices === [] ? [] : $this->lastSeen($context);

        $data = [
            'confirmedMomentMs' => $afterRemoval ? null : $onlineEntry?->confirmedMomentMs,
            'candidates' => $counts[OnlineEventType::FinishCandidate->value] ?? 0,
            'taps' => max(0, $taps),
            'reportedPieces' => $onlineEntry?->reportedPieces,
            'review' => ($afterRemoval ? OnlineReviewStatus::Pending : ($onlineEntry->reviewStatus ?? OnlineReviewStatus::Pending))->value,
            'finish' => $finish?->toArray(),
            'runTaps' => array_map(static fn (OnlineFinishTap $tap): array => [
                'eventId' => $tap->eventId,
                'momentMs' => $tap->momentMs,
                'deviceId' => $tap->deviceId,
                'receivedAtMs' => $tap->arrivalMs ?? 0,
                'undone' => $tap->undone,
                'continued' => $tap->continued,
                'takenBackAtMs' => $tap->takenBackAtMs,
            ], $runTaps),
            'devices' => array_map(static fn (OnlineEntryDevice $device): array => [
                'deviceId' => $device->deviceId,
                'camera' => $device->hasCamera,
                'controls' => $device->hasControls,
                'sound' => $device->hasSound,
                'lastSeenMs' => $lastSeen === null ? null : max($lastSeen[$device->deviceId] ?? 0, RoundClock::milliseconds($device->lastSeenAt)),
            ], $devices),
            'pairs' => $this->onlinePairingCodeRepository->pairsOf($context->participant)->pairs,
        ];

        // Only in a round with extra time (extra-time.md): every "I have not finished" of the run, of every device - the
        // page shows the pieces question on each device of the entry while one stands, and never sends a second one
        if ($context->onlineRound?->extraMinutes !== null) {
            $data['runStops'] = self::runStops($events);
        }

        // Only then - every other entry keeps its keys
        $waitsFor = $onlineEntry === null || $runStartedAtMs === null ? null : $this->waitsForHost($context, $onlineEntry, $rule, $events, $runStartedAtMs, $afterRemoval);

        // The page has no words for a wrong clock - it says "saved" until a host decides (OnlineWaitsForHost)
        if ($waitsFor !== null && $waitsFor !== OnlineWaitsForHost::CLOCK) {
            $data['waitsForHost'] = true;
        }

        if ($waitsFor === OnlineWaitsForHost::AFTER_REMOVAL) {
            $data['waitsAfterRemoval'] = true;
        }

        // A person decided (OnlineReviewAssessment::decidedByPerson()): the page shows it as final, no "Keep puzzling"
        if (OnlineReviewAssessment::decidedByPerson($resultHolder, $onlineEntry?->autoConfirmedAt !== null)) {
            $data['decidedByPerson'] = $resultHolder->officialResult()->toWire();
        }

        if ($waitsFor === OnlineWaitsForHost::PICTURES) {
            $data['waitsForPictures'] = true;
        }

        // A host removed it (OnlineReviewAssessment::isWithoutResult()): the page says that there is none, never "recorded"
        if (
            $afterRemoval === false
            && OnlineReviewAssessment::isWithoutResult(
                $resultHolder->officialResult(),
                $confirmed,
                $resultHolder->round->areResultsPublished(),
                $resultHolder->resultEnteredBy !== null,
                $resultHolder->resultEnteredAt,
                $finishedMs,
            )
        ) {
            $data['noResult'] = true;
        }

        return $data;
    }

    /**
     * The run's `timeup.stopped` in the order of their moments, each with whether a `timeup.stopped.undone` took it back -
     * the one that stands is the last one not taken back (OnlineExtraTime::standingStop(), the page's twin pageStop())
     *
     * @param list<array{id: string, type: string, device_id: string, client_ms: int, payload: array<string, mixed>, ...}> $events
     * @return list<array{eventId: string, momentMs: int, deviceId: string, undone: bool}>
     */
    private static function runStops(array $events): array
    {
        $undone = [];

        foreach ($events as $event) {
            if ($event['type'] === OnlineEventType::TimeUpStoppedUndone->value && is_string($event['payload']['eventId'] ?? null)) {
                $undone[strtolower($event['payload']['eventId'])] = true;
            }
        }

        $stops = [];

        foreach ($events as $event) {
            if ($event['type'] === OnlineEventType::TimeUpStopped->value) {
                $stops[] = [
                    'eventId' => strtolower($event['id']),
                    'momentMs' => $event['client_ms'],
                    'deviceId' => $event['device_id'],
                    'undone' => isset($undone[strtolower($event['id'])]),
                ];
            }
        }

        return $stops;
    }

    /**
     * When the entry's devices beat last - null when the presence cannot be read now: nothing is said about anybody then
     *
     * @return null|array<string, int>
     */
    private function lastSeen(OnlineAccessContext $context): null|array
    {
        if ($context->round === null) {
            return null;
        }

        try {
            // As the heartbeat records it (OnlineAccessLightContext::presenceKey())
            return $this->onlinePresence->lastSeenOfDevices($context->round->id->toString(), ($context->team ?? $context->participant)->id->toString());
        } catch (\Throwable $e) {
            $this->logger->warning('Reading the last heartbeats of an online entry\'s devices failed', ['exception' => $e]);

            return null;
        }
    }

    /**
     * The result would have come by itself, but reached the server too late after its own moment or has no pictures
     * around it in a camera round, and nobody decided yet (OnlineWaitsForHost - the live board's rule too): the page says
     * it waits for the organiser.
     *
     * @param list<array{id: string, type: string, device_id: string, client_ms: int, received_at_ms: int, payload: array<string, mixed>, pictures: null|OnlineFinishPictures}> $events
     * @return null|OnlineWaitsForHost::AFTER_REMOVAL|OnlineWaitsForHost::LATE|OnlineWaitsForHost::CLOCK|OnlineWaitsForHost::PICTURES
     */
    private function waitsForHost(OnlineAccessContext $context, OnlineEntry $onlineEntry, OnlineFinishRule $rule, array $events, int $runStartedAtMs, bool $afterRemoval): null|string
    {
        $resultHolder = $context->team ?? $context->entry;

        if ($resultHolder === null) {
            return null;
        }

        return OnlineWaitsForHost::of(
            confirmsAutomatically: $context->onlineRound?->confirmsAutomatically() === true,
            // Decided - by itself or by a person
            decided: $onlineEntry->reviewStatus === OnlineReviewStatus::Confirmed || $resultHolder->officialResult()->isNone() === false,
            afterRemoval: $afterRemoval,
            cameraRound: $context->onlineRound?->cameraMode === OnlineCameraMode::Required,
            reportedPieces: $onlineEntry->reportedPieces,
            rule: $rule,
            events: $events,
            runStartedAtMs: $runStartedAtMs,
            asOfMs: $context->asOfMs,
        );
    }

    /**
     * @return null|array{id: string, name: string, members: list<array{name: string}>, everyoneHasLink: bool, severalLinks?: true}
     */
    private function team(OnlineAccessContext $context): null|array
    {
        $team = $context->team;

        if ($team === null || $context->entry === null) {
            return null;
        }

        $members = $this->getOnlineTeamMembers->members($team->id->toString());
        $names = array_column($members, 'name');
        $links = count(array_filter($members, static fn (array $member): bool => $member['hasLink']));

        return [
            'id' => $team->id->toString(),
            'name' => $team->name ?? implode(', ', $names),
            'members' => array_map(static fn (string $name): array => ['name' => $name], $names),
            // Every member holds a personal link (the organiser's team) - a join-link team's partners hold a claim link only
            'everyoneHasLink' => $members !== [] && array_filter($members, static fn (array $member): bool => $member['hasLink'] === false) === [],
            // Not everybody, but this link is not the only one either: a member who checked in at the venue has their own
            ...($links > 1 && $links < count($members) ? ['severalLinks' => true] : []),
        ];
    }

    private static function piecesTotal(CompetitionRound $round, DateTimeImmutable $now): null|int
    {
        if ($round->roundPuzzles->count() !== 1) {
            return null;
        }

        $roundPuzzle = $round->roundPuzzles->first();

        if ($roundPuzzle === false) {
            return null;
        }

        // The pieces question's total: none for a puzzle kept secret entirely (the card's count is puzzleReveal.pieces)
        if ($roundPuzzle->isHiddenAt($now) && ($roundPuzzle->hideMode ?? PuzzleHideMode::Entirely) === PuzzleHideMode::Entirely) {
            return null;
        }

        return $roundPuzzle->puzzle->piecesCount;
    }
}
