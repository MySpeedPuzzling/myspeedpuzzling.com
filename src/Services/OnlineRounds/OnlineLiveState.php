<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\OnlineRounds;

use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use SpeedPuzzling\Web\Entity\CompetitionRound;
use SpeedPuzzling\Web\Entity\OnlineRound;
use SpeedPuzzling\Web\Query\GetOnlineLiveParticipants;
use SpeedPuzzling\Web\Query\GetStayingPeople;
use SpeedPuzzling\Web\Results\OnlineLiveParticipant;
use SpeedPuzzling\Web\Services\OfficialResultsSubscription;
use SpeedPuzzling\Web\Services\OnlineVenue\PartnersOfEvent;
use SpeedPuzzling\Web\Value\OnlineAdvanceRunStatus;
use SpeedPuzzling\Web\Value\OnlineAutoConfirmTiming;
use SpeedPuzzling\Web\Value\OnlineCameraMode;
use SpeedPuzzling\Web\Value\OnlineDevicePairs;
use SpeedPuzzling\Web\Value\OnlineExtraTime;
use SpeedPuzzling\Web\Value\OnlineHeartbeat;
use SpeedPuzzling\Web\Value\OnlineLateReport;
use SpeedPuzzling\Web\Value\OnlineReviewAssessment;
use SpeedPuzzling\Web\Value\OnlineReviewStatus;
use SpeedPuzzling\Web\Value\OnlineTimeUpStop;
use SpeedPuzzling\Web\Value\RoundCategory;
use SpeedPuzzling\Web\Value\RoundClock;
use SpeedPuzzling\Web\Value\RoundEntryResult;
use SpeedPuzzling\Web\Value\RoundPuzzleReveal;

/**
 * What the control room of an online round shows (`online_live`, docs/features/online-competitions/implementation-plan.md
 * WP 1.7) - the page's first state and every poll after it (every 2-3 s while the page is shown):
 * - `round`: the round's clock as round_state.js reads it (RoundClock: status, the moments in epoch ms, the state hash,
 *   plus the stopwatch status as stored), `asOfMs` = when it was read - a pushed clock newer than that wins on the page;
 * - `participants`: OnlineLiveParticipant per participant entered in the round (GetOnlineLiveParticipants), with the
 *   last heartbeat of the device holding their entry from the presence (redis-state - never Postgres), another device
 *   open on the same link (`otherDevice`: its id and when it was seen), and the latest periodic photo's URL
 *   (OnlineMediaStorage::presignGet(), PHOTO_URL_SECONDS: long enough for the image to load, short enough that a URL
 *   leaking from the organiser's screen is soon worthless);
 * - `presenceAvailable`: false when the presence could not be read (logged) - the grid says so instead of showing
 *   everybody offline;
 * - `mercure`: the round's stopwatch topic (OfficialResultsSubscription::forOnlineParticipant() - public, start / cancel
 *   / end), its token renewed with every poll;
 * - `serverNowMs`: the server's time when the answer was made - a free clock sample;
 * - `detection` (Phase 2): the round's finish detection - `off`, `shadow` or `on`; with it each participant's latest
 *   finish candidate of the run (`candidate`) and their phone's detector as its heartbeat reports it
 *   (`presence.detector` - state, frame rate, inference time, camera view). In `on` mode the control room shows a
 *   candidate as a finish (review_control.js).
 *
 * - `partnersToConfirm` (only a pair or team round): how many people who checked in at the venue wait for a host's word about
 *   their partners here (PartnersOfEvent, venue-parts.md §9) - the hint beside the start.
 *
 * - with extra time (extra-time.md, the clock's `extraEndsAtMs`): `timeUpStop: {momentMs, atLimit}` on a participant whose
 *   "I have not finished" stands - `atLimit` by OnlineExtraTime's rule (within the grace, told in time), so the page never
 *   copies it; read in the participants' statement, none of its own.
 *
 * - `staying` (only before the start, and only while there is somebody): `{count, rounds}` - how many people's open page still
 *   stays with the result of an earlier round (README §5.4 "After a round", NextRoundTaps::staying()), and its name. Their
 *   rows say so too (`staysOn`): nobody is missing.
 *
 * Statements: the participants and their photos - two, constant in the number of participants (the presence is one
 * Redis call), + two of the event's shared answer in a pair or team round, + one while somebody stays with an earlier round.
 *
 * @phpstan-import-type OnlineLiveRow from GetOnlineLiveParticipants
 */
readonly final class OnlineLiveState
{
    public const int PHOTO_URL_SECONDS = 120;
    // A phone heard within it is there - the control room's own number (review_control.js ONLINE_FRESH_MS)
    public const int PHONE_FRESH_MS = 45_000;
    // What a phone's heartbeat may say about its detector (OnlineHeartbeat) - anything else is not believed
    public const array DETECTOR_STATES = ['off', 'loading', 'ready', 'unsupported', 'error'];
    public const array DETECTOR_VIEWS = ['angled', 'topDown'];

    public function __construct(
        private GetOnlineLiveParticipants $getOnlineLiveParticipants,
        private OnlinePresence $onlinePresence,
        private OnlineMediaStorage $onlineMediaStorage,
        private OfficialResultsSubscription $officialResultsSubscription,
        private PartnersOfEvent $partnersOfEvent,
        private NextRoundTaps $nextRoundTaps,
        private GetStayingPeople $getStayingPeople,
        private ClockInterface $clock,
        private LoggerInterface $logger,
    ) {
    }

    /**
     * @return array{serverNowMs: int, asOfMs: int, round: array<string, mixed>, detection: string, presenceAvailable: bool, participants: list<OnlineLiveParticipant>, mercure: null|array{url: string, topics: list<string>, token: string, expiresAt: string, expiresIn: int}, partnersToConfirm?: int, staying?: array{count: int, rounds: list<string>}}
     */
    public function forRound(CompetitionRound $round, OnlineRound $onlineRound): array
    {
        $roundId = $round->id->toString();
        $asOf = $this->clock->now();
        // With its extra time (extra-time.md): ended stays the limit, `extraEndsAtMs` says who may still be puzzling
        $clock = RoundClock::ofOnlineRound($onlineRound, $asOf);
        // A pair/team round: one row per team (join-link.md §3.3)
        $extraTime = $clock->extraEndsAtMs !== null;
        $rows = $this->getOnlineLiveParticipants->forRound($roundId, $clock->startedAtMs, $round->category !== RoundCategory::Solo, $extraTime);

        $presenceAvailable = true;

        try {
            $presence = $this->onlinePresence->forRound($roundId);
        } catch (\Throwable $exception) {
            $presenceAvailable = false;
            $presence = [];
            $this->logger->warning('Reading the online presence for the control room failed', [
                'round_id' => $roundId,
                'exception' => $exception,
            ]);
        }

        $staying = $clock->isWaiting() ? $this->staying($roundId, $presence, RoundClock::milliseconds($asOf)) : [];
        $staysOn = array_column($staying, 'roundName', 'rowKey');
        $photoUrls = $this->photoUrls(array_values(array_filter(array_column($rows, 'photo_id'), is_string(...))));
        $participants = [];

        foreach ($rows as $row) {
            // The participant's phone - or any member's of a team (OnlineAccessLightContext::presenceKey())
            $beat = $presence[strtolower($row['presence_key'])] ?? null;

            $removed = $row['has_result'] === false && $row['review_status'] === OnlineReviewStatus::Confirmed->value;
            // Another finish after it: nothing is decided about this one
            $afterRemoval = $removed && OnlineReviewAssessment::isFinishAfterRemoval(
                RoundEntryResult::none(),
                true,
                $round->areResultsPublished(),
                $row['result_entered_by_person'],
                $row['result_entered_at'],
                $row['tap_ms'] ?? ($row['reported_pieces'] === null ? null : $clock->endsAtMs ?? RoundClock::milliseconds($asOf)),
                $row['tap_ms'] !== null ? $row['tap_received_ms'] : $row['pieces_received_ms'],
            );

            // Extra time (extra-time.md): the stop that stands, and whether it is a stop at the limit - the server's one rule
            $stop = $extraTime && isset($row['stop_id'], $row['stop_ms'], $row['stop_received_ms'])
                ? new OnlineTimeUpStop($row['stop_id'], $row['stop_ms'], $row['stop_received_ms'])
                : null;

            $participants[] = new OnlineLiveParticipant(
                participantId: $row['participant_id'],
                entryId: $row['entry_id'],
                name: $row['name'],
                country: $row['country'],
                seen: $row['online_entry_id'] !== null || $beat !== null,
                readyAtMs: $row['ready_at_ms'],
                activeDeviceId: $row['active_device_id'],
                readyClockRttMs: $row['clock_rtt_ms'],
                // Only another device beat - the holder's presence is not known
                presence: $beat === null || !array_key_exists('lastSeenMs', $beat) ? null : self::presence($beat),
                otherDevice: $beat === null ? null : self::otherDevice($beat, $row),
                finishEventId: $row['tap_id'],
                finishMomentMs: $row['tap_ms'],
                finishReceivedAtMs: $row['tap_received_ms'],
                reportedMeasure: $row['reported_measure'],
                reportedPieces: $row['reported_pieces'],
                review: $afterRemoval ? OnlineReviewStatus::Pending->value : ($row['review_status'] ?? OnlineReviewStatus::Pending->value),
                flags: $row['flags'],
                photoMediaId: $row['photo_id'],
                photoTakenMs: $row['photo_taken_ms'],
                photoUrl: $row['photo_id'] === null ? null : ($photoUrls[$row['photo_id']] ?? null),
                candidateEventId: $row['candidate_id'],
                candidateMomentMs: $row['candidate_ms'],
                candidateReceivedAtMs: $row['candidate_received_ms'],
                candidates: $row['candidate_count'],
                waitsLateMs: $onlineRound->confirmsAutomatically() ? self::waitsLateMs($row) : null,
                waitsForPictures: $onlineRound->confirmsAutomatically()
                    && $onlineRound->cameraMode === OnlineCameraMode::Required
                    && self::waitsForPictures($row, RoundClock::milliseconds($asOf)),
                resultRemoved: $removed && $afterRemoval === false,
                waitsAfterRemoval: $afterRemoval,
                ahead: $row['ahead'] === null ? null : ($row['ahead'] === OnlineAdvanceRunStatus::Running->value ? 'solving' : 'solved'),
                staysOn: $staysOn[$row['presence_key']] ?? null,
                timeUpStopMs: $stop?->momentMs,
                stoppedAtLimit: $stop !== null && OnlineExtraTime::keptGoing($clock, $stop) === false,
            );
        }

        $state = [
            // Taken once everything is read - every answer is also a clock sample for the page
            'serverNowMs' => RoundClock::milliseconds($this->clock->now()),
            'asOfMs' => RoundClock::milliseconds($asOf),
            'round' => self::round($round, $clock),
            'detection' => $onlineRound->detectionMode->value,
            'presenceAvailable' => $presenceAvailable,
            'participants' => $participants,
            'mercure' => $this->officialResultsSubscription->forOnlineParticipant($roundId),
        ];

        if ($round->category !== RoundCategory::Solo) {
            $state['partnersToConfirm'] = $this->partnersOfEvent->toConfirmIn($round->competition->id->toString(), $roundId);
        }

        if ($staying !== []) {
            $state['staying'] = ['count' => count($staying), 'rounds' => array_values(array_unique(array_column($staying, 'roundName')))];
        }

        return $state;
    }

    /**
     * The round's clock alone, for the hosts' Stage page (`event_round_clock`): nobody of the round is in it, by name or by
     * what they did - that page is shared on a screen, and forRound() says who solved in advance. `startReach` = the control
     * room's own count (review_control.js startReach()): of the phones here now, how many hold the scheduled start.
     *
     * `secretAtStart` = secretAtStart(), without a name.
     *
     * @return array{serverNowMs: int, asOfMs: int, round: array<string, mixed>, presenceAvailable: bool, startReach: null|array{have: int, present: int}, secretAtStart: null|array{count: int, startedAtMs: null|int, revealAtMs: null|int}, mercure: null|array{url: string, topics: list<string>, token: string, expiresAt: string, expiresIn: int}}
     */
    public function forClock(CompetitionRound $round, OnlineRound $onlineRound): array
    {
        $roundId = $round->id->toString();
        $asOf = $this->clock->now();
        $clock = RoundClock::ofOnlineRound($onlineRound, $asOf);
        $presenceAvailable = true;

        try {
            $presence = $this->onlinePresence->forRound($roundId);
        } catch (\Throwable $exception) {
            $presenceAvailable = false;
            $presence = [];
            $this->logger->warning('Reading the online presence for the clock on the Stage failed', [
                'round_id' => $roundId,
                'exception' => $exception,
            ]);
        }

        return [
            'serverNowMs' => RoundClock::milliseconds($this->clock->now()),
            'asOfMs' => RoundClock::milliseconds($asOf),
            'round' => self::round($round, $clock),
            'presenceAvailable' => $presenceAvailable,
            'startReach' => $clock->status === RoundClock::SCHEDULED ? $this->startReach($round, $clock, $presence, RoundClock::milliseconds($asOf)) : null,
            'secretAtStart' => self::secretAtStart($round, $clock),
            'mercure' => $this->officialResultsSubscription->forOnlineParticipant($roundId),
        ];
    }

    /**
     * The round's puzzles that wait for the stopwatch start, as a number: before a start how many wait, after it what that
     * start does with them - `revealAtMs` is their moment, null = a test start, they stay secret. Whichever page started it.
     *
     * @return null|array{count: int, startedAtMs: null|int, revealAtMs: null|int}
     */
    private static function secretAtStart(CompetitionRound $round, RoundClock $clock): null|array
    {
        $waiting = 0;
        $moments = [];

        foreach ($round->roundPuzzles as $row) {
            if ($row->hideUntilRoundStarts === false || $row->revealMode !== RoundPuzzleReveal::Stopwatch) {
                continue;
            }

            if ($row->revealAt === null) {
                $waiting++;
            } elseif ($clock->startedAtMs !== null && RoundClock::milliseconds($row->revealAt) >= $clock->startedAtMs) {
                $moments[] = RoundClock::milliseconds($row->revealAt);
            }
        }

        if ($waiting > 0) {
            return ['count' => $waiting, 'startedAtMs' => $clock->startedAtMs, 'revealAtMs' => null];
        }

        return $moments === [] ? null : ['count' => count($moments), 'startedAtMs' => $clock->startedAtMs, 'revealAtMs' => max($moments)];
    }

    /**
     * @param array<string, array<string, mixed>> $presence of this round
     * @return array{have: int, present: int}
     */
    private function startReach(CompetitionRound $round, RoundClock $clock, array $presence, int $nowMs): array
    {
        $have = 0;
        $present = 0;

        foreach ($this->getOnlineLiveParticipants->forRound($round->id->toString(), $clock->startedAtMs, $round->category !== RoundCategory::Solo, false) as $row) {
            $beat = $presence[strtolower($row['presence_key'])] ?? null;

            // Solved in advance: nobody to wait for (participantView())
            if ($beat === null || $row['ahead'] !== null) {
                continue;
            }

            $phone = self::presence($beat);

            // A page that does not say which start it holds is in neither number
            if ($phone['lastSeenMs'] === null || $nowMs - $phone['lastSeenMs'] > self::PHONE_FRESH_MS || $phone['startReported'] === false) {
                continue;
            }

            $present++;
            $have += $phone['startedAtMs'] === $clock->startedAtMs ? 1 : 0;
        }

        return ['have' => $have, 'present' => $present];
    }

    /**
     * Whose page stays with an earlier round - without whoever's page beat for this round since
     *
     * @param array<string, array<string, mixed>> $presence of this round
     * @return list<array{participantId: string, rowKey: null|string, roundName: string}>
     */
    private function staying(string $roundId, array $presence, int $nowMs): array
    {
        try {
            $pages = array_filter(
                $this->nextRoundTaps->staying($roundId, $nowMs),
                static fn (array $page, string $participantId): bool => (self::integer($presence[$participantId]['lastSeenMs'] ?? null) ?? 0) < $page['seenMs'],
                ARRAY_FILTER_USE_BOTH,
            );
        } catch (\Throwable $exception) {
            // Only the hint is missing - that redis-state is gone is said by the presence
            $this->logger->info('Reading who stays with an earlier round failed', ['round_id' => $roundId, 'exception' => $exception]);

            return [];
        }

        return $this->getStayingPeople->ofRound($roundId, array_column(array_map(
            static fn (string $participantId, array $page): array => [$participantId, $page['roundId']],
            array_keys($pages),
            $pages,
        ), 1, 0));
    }

    /**
     * The Done shown (else the pieces) came too late to be confirmed by itself, and there is no result yet
     *
     * @param OnlineLiveRow $row
     */
    private static function waitsLateMs(array $row): null|int
    {
        if ($row['has_result'] || $row['review_status'] === OnlineReviewStatus::Confirmed->value) {
            return null;
        }

        if ($row['tap_ms'] !== null && $row['tap_received_ms'] !== null) {
            return OnlineLateReport::of(OnlineLateReport::DONE, $row['tap_id'] ?? '', $row['tap_ms'], $row['tap_received_ms'])?->lateMs();
        }

        return $row['pieces_ms'] === null || $row['pieces_received_ms'] === null
            ? null
            : OnlineLateReport::of(OnlineLateReport::PIECES, '', $row['pieces_ms'], $row['pieces_received_ms'])?->lateMs();
    }

    /**
     * The Done shown has no pictures around it in a camera round (OnlineFinishPictures) - once its automatic confirmation
     * had its turn
     *
     * @param OnlineLiveRow $row
     */
    private static function waitsForPictures(array $row, int $asOfMs): bool
    {
        return $row['has_result'] === false
            && $row['review_status'] !== OnlineReviewStatus::Confirmed->value
            && $row['pictures'] !== null
            && $row['tap_ms'] !== null
            && $row['tap_received_ms'] !== null
            && $row['tap_received_ms'] + OnlineAutoConfirmTiming::DELAY_MS <= $asOfMs
            && $row['pictures']->areEnough($row['tap_ms']) === false;
    }

    /**
     * The round's clock in the shape round_state.js reads (readClock(), adoptRoundClock()) - `extraEndsAtMs` only in a round
     * with extra time (the control room's "Bring to the stage" waits for its end, as the stage's rule does)
     *
     * @return array<string, mixed>
     */
    public static function round(CompetitionRound $round, RoundClock $clock): array
    {
        $extra = $clock->extraEndsAtMs === null ? [] : ['extraEndsAtMs' => $clock->extraEndsAtMs];

        return $extra + [
            'id' => $round->id->toString(),
            'name' => $round->name,
            'minutesLimit' => $clock->minutesLimit,
            'status' => $clock->status,
            'stopwatchStatus' => $clock->stopwatchStatus,
            'startedAtMs' => $clock->startedAtMs,
            'stoppedAtMs' => $clock->stoppedAtMs,
            'endsAtMs' => $clock->endsAtMs,
            'stateHash' => $clock->stateHash(),
        ];
    }

    /**
     * @param list<string> $mediaIds
     * @return array<string, string> media id => URL
     */
    private function photoUrls(array $mediaIds): array
    {
        $urls = [];

        foreach ($this->getOnlineLiveParticipants->latestPhotos($mediaIds) as $mediaId => $media) {
            try {
                $urls[$mediaId] = $this->onlineMediaStorage->presignGet($media, self::PHOTO_URL_SECONDS);
            } catch (\Throwable $exception) {
                // A store that can not be signed for (its configuration) - the grid shows the tile without its photo
                $this->logger->warning('Signing an online photo for the control room failed', [
                    'media_id' => $mediaId,
                    'exception' => $exception,
                ]);
            }
        }

        return $urls;
    }

    /**
     * The heartbeat as the presence keeps it (OnlineHeartbeat's telemetry + lastSeenMs), types checked again: the
     * presence is shared storage, the grid must never break on a value
     *
     * @param array<string, mixed> $beat
     * @return array{lastSeenMs: null|int, deviceId: null|string, visible: null|bool, camera: null|array{ok: null|bool, w: null|int, h: null|int, fps: null|float}, clock: null|array{offsetMs: null|float, rttMs: null|float}, outbox: null|array{events: null|int, media: null|int}, hosts: null|string, startReported: bool, startedAtMs: null|int, detector: null|array{ok: null|bool, fps: null|float, mode: null|string, state: null|string, inferenceMs: null|float, view: null|string}}
     */
    private static function presence(array $beat): array
    {
        $camera = is_array($beat['camera'] ?? null) ? $beat['camera'] : null;
        $clock = is_array($beat['clock'] ?? null) ? $beat['clock'] : null;
        $outbox = is_array($beat['outbox'] ?? null) ? $beat['outbox'] : null;
        $detector = is_array($beat['detector'] ?? null) ? $beat['detector'] : null;

        return [
            'lastSeenMs' => self::integer($beat['lastSeenMs'] ?? null),
            'deviceId' => is_string($beat['deviceId'] ?? null) ? $beat['deviceId'] : null,
            'visible' => is_bool($beat['visible'] ?? null) ? $beat['visible'] : null,
            'camera' => $camera === null ? null : [
                'ok' => is_bool($camera['ok'] ?? null) ? $camera['ok'] : null,
                'w' => self::integer($camera['w'] ?? null),
                'h' => self::integer($camera['h'] ?? null),
                'fps' => self::number($camera['fps'] ?? null),
            ],
            'clock' => $clock === null ? null : [
                'offsetMs' => self::number($clock['offsetMs'] ?? null),
                'rttMs' => self::number($clock['rttMs'] ?? null),
            ],
            'outbox' => $outbox === null ? null : [
                'events' => self::integer($outbox['events'] ?? null),
                'media' => self::integer($outbox['media'] ?? null),
            ],
            // The start the phone holds - `startReported` false: a page that does not say
            // Whether the page plays the hosts (OnlineHeartbeat::HOSTS_SOUND) - null: not its matter, or it does not say
            'hosts' => self::oneOf($beat['hosts'] ?? null, OnlineHeartbeat::HOSTS_SOUND),
            'startReported' => array_key_exists('startedAtMs', $beat),
            'startedAtMs' => self::integer($beat['startedAtMs'] ?? null),
            'detector' => $detector === null ? null : [
                'ok' => is_bool($detector['ok'] ?? null) ? $detector['ok'] : null,
                'fps' => self::number($detector['fps'] ?? null),
                'mode' => is_string($detector['mode'] ?? null) ? $detector['mode'] : null,
                'state' => self::oneOf($detector['state'] ?? null, self::DETECTOR_STATES),
                'inferenceMs' => self::number($detector['inferenceMs'] ?? null),
                'view' => self::oneOf($detector['view'] ?? null, self::DETECTOR_VIEWS),
            ],
        ];
    }

    /**
     * @param list<string> $allowed
     */
    private static function oneOf(mixed $value, array $allowed): null|string
    {
        return is_string($value) && in_array($value, $allowed, true) ? $value : null;
    }

    /**
     * @param array<string, mixed> $beat
     * @param OnlineLiveRow $row
     * @return null|array{deviceId: null|string, lastSeenMs: null|int, paired?: true}
     */
    private static function otherDevice(array $beat, array $row): null|array
    {
        $other = is_array($beat['otherDevice'] ?? null) ? $beat['otherDevice'] : null;

        if ($other === null) {
            return null;
        }

        $deviceId = is_string($other['deviceId'] ?? null) ? $other['deviceId'] : null;
        $holder = $row['active_device_id'] ?? (is_string($beat['deviceId'] ?? null) ? $beat['deviceId'] : null);
        $paired = $deviceId !== null && $holder !== null && in_array($holder, (new OnlineDevicePairs($row['pairs']))->partnersOf($deviceId), true);

        return [
            'deviceId' => $deviceId,
            'lastSeenMs' => self::integer($other['lastSeenMs'] ?? null),
            ...($paired ? ['paired' => true] : []),
        ];
    }

    private static function integer(mixed $value): null|int
    {
        return is_int($value) || (is_float($value) && is_finite($value)) ? (int) $value : null;
    }

    private static function number(mixed $value): null|float
    {
        return is_int($value) || (is_float($value) && is_finite($value)) ? (float) $value : null;
    }
}
