<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

/**
 * A participant's phone's heartbeat (docs/features/online-competitions/implementation-plan.md §3.1):
 * `{deviceId, roundId, visible, camera: {ok, w, h, fps}, detector: {ok, fps, mode}, clock: {offsetMs, rttMs},
 * outbox: {events, media}, startedAtMs}` - the detector with `state`, `inferenceMs` and `view` too from a page that runs the finish
 * detection (Phase 2), `startedAtMs` = the start the page holds (null = none) from a page that says so (the control room's
 * "have the start", start-precision.md), `hosts` = whether the device hears the hosts (HOSTS_SOUND), `connection` = as what its camera is in the video hall (OnlineVideoConnection) - not telemetry,
 * it goes beside the device (OnlinePresence::seen()). The device id is required (a non-empty string of at most MAX_DEVICE_ID_LENGTH
 * characters); the rest is telemetry: what has the right type is kept, anything else (or unknown) is dropped - the
 * presence (OnlinePresence) stores only these few fields, never what a phone made up.
 */
final readonly class OnlineHeartbeat
{
    public const int MAX_DEVICE_ID_LENGTH = 64;
    private const int MAX_MODE_LENGTH = 16;
    // The finish detector on the page (assets/online/compete_detection.js DETECTOR_STATES / VIEWS)
    public const array DETECTOR_STATES = ['off', 'loading', 'ready', 'unsupported', 'error'];
    public const array DETECTOR_VIEWS = ['angled', 'topDown'];
    // Whether the device hears the hosts (assets/online/hosts_voice.js sound()): `waiting` = for a tap
    public const array HOSTS_SOUND = ['on', 'silenced', 'waiting'];

    /**
     * @param array<string, mixed> $telemetry
     */
    private function __construct(
        public string $deviceId,
        public array $telemetry,
        public null|OnlineVideoConnection $connection,
        // The page's talking camera just closed (A4, compete_video_page.js takeCameraOff()): presence forgets the connection
        public bool $cameraOff = false,
    ) {
    }

    /**
     * @param array<string, mixed> $body
     */
    public static function read(array $body): null|self
    {
        $deviceId = self::deviceId($body['deviceId'] ?? null);

        if ($deviceId === null) {
            return null;
        }

        $roundId = $body['roundId'] ?? null;
        $camera = self::object($body['camera'] ?? null);
        $detector = self::object($body['detector'] ?? null);
        $clock = self::object($body['clock'] ?? null);
        $outbox = self::object($body['outbox'] ?? null);

        // Only from a page that sends it: "holds no start" and "does not say" are different things
        $start = array_key_exists('startedAtMs', $body)
            ? ['startedAtMs' => is_int($body['startedAtMs']) && $body['startedAtMs'] > 0 ? $body['startedAtMs'] : null]
            : [];
        // Only from a page that sends it: an older page does not say
        $hosts = array_key_exists('hosts', $body)
            ? ['hosts' => is_string($body['hosts']) && in_array($body['hosts'], self::HOSTS_SOUND, true) ? $body['hosts'] : null]
            : [];

        return new self($deviceId, [
            'deviceId' => $deviceId,
            'roundId' => is_string($roundId) && CanonicalUuid::isValid($roundId) ? strtolower($roundId) : null,
            'visible' => self::boolean($body['visible'] ?? null),
            'camera' => $camera === null ? null : [
                'ok' => self::boolean($camera['ok'] ?? null),
                'w' => self::count($camera['w'] ?? null),
                'h' => self::count($camera['h'] ?? null),
                'fps' => self::number($camera['fps'] ?? null),
            ],
            'detector' => $detector === null ? null : self::detector($detector),
            'clock' => $clock === null ? null : [
                'offsetMs' => self::number($clock['offsetMs'] ?? null),
                'rttMs' => self::number($clock['rttMs'] ?? null),
            ],
            'outbox' => $outbox === null ? null : [
                'events' => self::count($outbox['events'] ?? null),
                'media' => self::count($outbox['media'] ?? null),
            ],
            ...$start,
            ...$hosts,
        ], OnlineVideoConnection::read($body['connection'] ?? null), ($body['cameraOff'] ?? null) === true);
    }

    /**
     * The finish detector's telemetry (Phase 2, stream P2I): `{ok, fps, mode}` as in Phase 1, and - only when the phone
     * sends them, so a Phase 1 phone's beat stays exactly as it was - `state` (DETECTOR_STATES), `inferenceMs` and
     * `view` (DETECTOR_VIEWS); an unknown state or view is kept as null
     *
     * @param array<mixed> $detector
     * @return array<string, mixed>
     */
    private static function detector(array $detector): array
    {
        $telemetry = [
            'ok' => self::boolean($detector['ok'] ?? null),
            'fps' => self::number($detector['fps'] ?? null),
            'mode' => self::text($detector['mode'] ?? null, self::MAX_MODE_LENGTH),
        ];

        if (array_key_exists('state', $detector)) {
            $state = $detector['state'];
            $telemetry['state'] = is_string($state) && in_array($state, self::DETECTOR_STATES, true) ? $state : null;
        }

        if (array_key_exists('inferenceMs', $detector)) {
            $inferenceMs = self::number($detector['inferenceMs']);
            $telemetry['inferenceMs'] = $inferenceMs !== null && $inferenceMs >= 0 ? $inferenceMs : null;
        }

        if (array_key_exists('view', $detector)) {
            $view = $detector['view'];
            $telemetry['view'] = is_string($view) && in_array($view, self::DETECTOR_VIEWS, true) ? $view : null;
        }

        return $telemetry;
    }

    /**
     * A device id as the phones send it (the events' `deviceId` too) - null when it is none: empty, too long, not UTF-8
     * or with a control character (a NUL would make Postgres refuse the row)
     */
    public static function deviceId(mixed $deviceId): null|string
    {
        return self::text($deviceId, self::MAX_DEVICE_ID_LENGTH);
    }

    /**
     * A short text of the phone's - trimmed, printable UTF-8 only, at most $maxLength characters; null otherwise
     */
    private static function text(mixed $value, int $maxLength): null|string
    {
        if (!is_string($value) || preg_match('/[\x00-\x1F\x7F]/', $value) === 1 || mb_check_encoding($value, 'UTF-8') === false) {
            return null;
        }

        $value = trim($value);

        return $value !== '' && mb_strlen($value) <= $maxLength ? $value : null;
    }

    /**
     * @return null|array<mixed>
     */
    private static function object(mixed $value): null|array
    {
        return is_array($value) && ($value === [] || !array_is_list($value)) ? $value : null;
    }

    private static function boolean(mixed $value): null|bool
    {
        return is_bool($value) ? $value : null;
    }

    private static function number(mixed $value): null|float
    {
        return (is_int($value) || is_float($value)) && is_finite((float) $value) ? (float) $value : null;
    }

    private static function count(mixed $value): null|int
    {
        $number = self::number($value);

        return $number !== null && $number >= 0 && $number < 1_000_000_000 ? (int) $number : null;
    }
}
