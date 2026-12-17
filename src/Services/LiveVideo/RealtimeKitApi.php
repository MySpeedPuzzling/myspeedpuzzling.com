<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\LiveVideo;

use DateTimeImmutable;
use SpeedPuzzling\Web\Exceptions\RealtimeKitRequestFailed;
use SpeedPuzzling\Web\Value\RealtimeKitParticipant;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Contracts\HttpClient\Exception\ExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * Cloudflare RealtimeKit's REST API (docs/features/online-competitions/venue.md §2.3) - the only class that knows its
 * paths and field names. Meetings, participants with their keys, presets, the live count of a meeting.
 *
 * - Its own short timeout: a key is made while a person waits, in a controller or a handler outside a transaction
 *   (HandledOutsideTransaction) - never while a database transaction holds locks.
 * - Every key has an expiry (`expires_on`): the API's own default is 100 days (measured 2026-12-17, venue.md §2.1), so
 *   addParticipant() and refreshKey() take it as a required argument.
 * - **Nothing of ours but a number** (docs/features/online-competitions/venue.md §2.7): every participant is NEUTRAL_NAME
 *   and the random `customParticipantId` the caller made (LiveVideoIdentity), every meeting MEETING_TITLE - no name, code,
 *   e-mail, picture or id of our database ever goes in a request (RealtimeKitRequestsCarryNothingOfOursTest walks every
 *   call). The pages take names from our own read (OnlinePeople).
 * - Nothing here logs: the caller decides what a failure means. The API token goes in the header only.
 * - Our account and app ids are in every URL and stay here: a client of its own without Sentry's HTTP spans and the
 *   framework's request log (`realtimekit.http_client`, config/services.php), and what a failure says is cleaned of them.
 */
final readonly class RealtimeKitApi
{
    public const float TIMEOUT_SECONDS = 3.0;
    public const float MAX_DURATION_SECONDS = 5.0;
    public const int PRESETS_PER_PAGE = 100;
    public const int PARTICIPANTS_PER_PAGE = 100;
    // What RealtimeKit shows as anybody's name: the field is optional, an empty one was never measured
    public const string NEUTRAL_NAME = 'Guest';
    public const string MEETING_TITLE = 'msp';
    private const int MAX_PARTICIPANT_PAGES = 200;

    public function __construct(
        #[Autowire(service: 'realtimekit.http_client')]
        private HttpClientInterface $httpClient,
        private RealtimeKitSettings $settings,
    ) {
    }

    /**
     * A new meeting - no recording, no live stream, no transcription, no stored chat
     *
     * @return string the meeting's id
     *
     * @throws RealtimeKitRequestFailed
     */
    public function createMeeting(): string
    {
        $meeting = $this->call('createMeeting', 'POST', '/meetings', [
            'title' => self::MEETING_TITLE,
            'record_on_start' => false,
            'live_stream_on_start' => false,
            'persist_chat' => false,
            'summarize_on_end' => false,
        ]);

        return self::id('createMeeting', $meeting);
    }

    /**
     * Whether the app still has this meeting. A 404 of another call does not say so: a role that was never created
     * (`myspeedpuzzling:live-video:roles`) is a 404 too (measured 2026-12-17).
     *
     * @throws RealtimeKitRequestFailed
     */
    public function meetingExists(string $meetingId): bool
    {
        try {
            $this->call('meetingExists', 'GET', '/meetings/' . rawurlencode($meetingId));
        } catch (RealtimeKitRequestFailed $e) {
            return $e->isNotFound() ? false : throw $e;
        }

        return true;
    }

    /**
     * A participant of the meeting with its first key - named NEUTRAL_NAME, known by the caller's random number only
     *
     * @throws RealtimeKitRequestFailed
     */
    public function addParticipant(
        string $meetingId,
        string $presetName,
        string $customParticipantId,
        DateTimeImmutable $expiresOn,
    ): RealtimeKitParticipant {
        $participant = $this->call('addParticipant', 'POST', '/meetings/' . rawurlencode($meetingId) . '/participants', [
            'name' => self::NEUTRAL_NAME,
            'preset_name' => $presetName,
            'custom_participant_id' => $customParticipantId,
            'token' => ['expires_on' => self::moment($expiresOn)],
        ]);

        return new RealtimeKitParticipant(
            id: self::id('addParticipant', $participant),
            key: self::key('addParticipant', $participant),
        );
    }

    /**
     * Another key of the participant (another device, a reconnect): the earlier keys stay valid until their own expiry
     *
     * @throws RealtimeKitRequestFailed
     */
    public function refreshKey(string $meetingId, string $participantId, DateTimeImmutable $expiresOn): string
    {
        $answer = $this->call(
            'refreshKey',
            'POST',
            '/meetings/' . rawurlencode($meetingId) . '/participants/' . rawurlencode($participantId) . '/token',
            ['expires_on' => self::moment($expiresOn)],
        );

        return self::key('refreshKey', $answer);
    }

    /**
     * The participant goes: every connection of theirs is out at once (`roomLeft: kicked`) and every key of theirs is
     * refused from now on (venue.md §2.1). A participant that is not there (404) is gone already - no failure.
     *
     * @throws RealtimeKitRequestFailed
     */
    public function deleteParticipant(string $meetingId, string $participantId): void
    {
        try {
            $this->call('deleteParticipant', 'DELETE', '/meetings/' . rawurlencode($meetingId) . '/participants/' . rawurlencode($participantId));
        } catch (RealtimeKitRequestFailed $e) {
            if ($e->isNotFound() === false) {
                throw $e;
            }
        }
    }

    /**
     * Everybody the meeting has, connected or not: participant id → the id we gave them
     *
     * @return array<string, string>
     *
     * @throws RealtimeKitRequestFailed
     */
    public function participants(string $meetingId): array
    {
        $participants = [];

        for ($page = 1; $page <= self::MAX_PARTICIPANT_PAGES; $page++) {
            $list = $this->call('participants', 'GET', sprintf(
                '/meetings/%s/participants?page_no=%d&per_page=%d',
                rawurlencode($meetingId),
                $page,
                self::PARTICIPANTS_PER_PAGE,
            ));
            $before = count($participants);

            foreach ($list as $participant) {
                if (is_array($participant) && is_string($participant['id'] ?? null)) {
                    $customId = $participant['custom_participant_id'] ?? null;
                    $participants[$participant['id']] = is_string($customId) ? $customId : '';
                }
            }

            // Not "a page that is not full": RealtimeKit may give fewer a page than we ask for
            if (count($participants) === $before) {
                return $participants;
            }
        }

        throw RealtimeKitRequestFailed::unexpected('participants');
    }

    /**
     * How many people are connected to the meeting now - 0 when nobody is (no active session)
     *
     * @throws RealtimeKitRequestFailed
     */
    public function liveParticipantCount(string $meetingId): int
    {
        try {
            $session = $this->call('liveParticipantCount', 'GET', '/meetings/' . rawurlencode($meetingId) . '/active-session');
        } catch (RealtimeKitRequestFailed $e) {
            if ($e->isNotFound()) {
                return 0;
            }

            throw $e;
        }

        $live = $session['live_participants'] ?? 0;

        return is_int($live) ? max(0, $live) : 0;
    }

    /**
     * The app's presets: name → id
     *
     * @return array<string, string>
     *
     * @throws RealtimeKitRequestFailed
     */
    public function presets(): array
    {
        $list = $this->call('presets', 'GET', '/presets?page_no=1&per_page=' . self::PRESETS_PER_PAGE);
        $presets = [];

        foreach ($list as $preset) {
            if (is_array($preset) && is_string($preset['name'] ?? null) && is_string($preset['id'] ?? null)) {
                $presets[$preset['name']] = $preset['id'];
            }
        }

        return $presets;
    }

    /**
     * @param array<string, mixed> $preset the whole preset (LiveVideoRoles::definition())
     *
     * @throws RealtimeKitRequestFailed
     */
    public function createPreset(array $preset): string
    {
        return self::id('createPreset', $this->call('createPreset', 'POST', '/presets', $preset));
    }

    /**
     * @param array<string, mixed> $preset the whole preset (LiveVideoRoles::definition())
     *
     * @throws RealtimeKitRequestFailed
     */
    public function updatePreset(string $presetId, array $preset): void
    {
        $this->call('updatePreset', 'PATCH', '/presets/' . rawurlencode($presetId), $preset);
    }

    /**
     * @param null|array<string, mixed> $body
     * @return array<mixed> the answer's `data` (or `result`)
     *
     * @throws RealtimeKitRequestFailed
     */
    private function call(string $operation, string $method, string $path, #[\SensitiveParameter] null|array $body = null): array
    {
        if ($this->settings->isAvailable() === false) {
            throw RealtimeKitRequestFailed::notConfigured($operation);
        }

        $options = [
            'headers' => [
                'Authorization' => 'Bearer ' . $this->settings->apiToken(),
                'Accept' => 'application/json',
            ],
            'timeout' => self::TIMEOUT_SECONDS,
            'max_duration' => self::MAX_DURATION_SECONDS,
        ];

        if ($body !== null) {
            $options['json'] = $body;
        }

        try {
            $response = $this->httpClient->request($method, $this->settings->appUrl() . $path, $options);
            $status = $response->getStatusCode();
            $content = $response->getContent(false);
        } catch (ExceptionInterface $e) {
            // Never the exception itself: its message and the arguments in its trace hold the URL
            throw RealtimeKitRequestFailed::unreachable($operation, mb_substr($this->settings->withoutIds($e->getMessage()), 0, 200));
        }

        $decoded = json_decode($content, true);
        $decoded = is_array($decoded) ? $decoded : [];

        if ($status < 200 || $status >= 300 || ($decoded['success'] ?? true) === false) {
            throw RealtimeKitRequestFailed::refused($operation, $status, $this->settings->withoutIds(self::reason($decoded)));
        }

        $data = $decoded['data'] ?? $decoded['result'] ?? [];

        return is_array($data) ? $data : [];
    }

    /**
     * @param array<mixed> $decoded
     */
    private static function reason(array $decoded): string
    {
        $errors = $decoded['errors'] ?? $decoded['error'] ?? null;
        $first = is_array($errors) ? ($errors[0] ?? $errors) : null;
        $message = is_array($first) ? ($first['message'] ?? null) : $errors;

        return is_string($message) ? mb_substr($message, 0, 200) : '';
    }

    /**
     * @param array<mixed> $answer
     *
     * @throws RealtimeKitRequestFailed
     */
    private static function id(string $operation, array $answer): string
    {
        $id = $answer['id'] ?? null;

        return is_string($id) && $id !== '' ? $id : throw RealtimeKitRequestFailed::unexpected($operation);
    }

    /**
     * @param array<mixed> $answer
     *
     * @throws RealtimeKitRequestFailed
     */
    private static function key(string $operation, array $answer): string
    {
        $key = $answer['token'] ?? null;

        return is_string($key) && $key !== '' ? $key : throw RealtimeKitRequestFailed::unexpected($operation);
    }

    private static function moment(DateTimeImmutable $moment): string
    {
        return $moment->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d\\TH:i:s.v\\Z');
    }
}
