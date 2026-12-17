<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\TestDouble;

use Closure;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

/**
 * The test replacement of Cloudflare RealtimeKit's REST API (RealtimeKitApi's HTTP client, config/services_test.php):
 * every request is recorded and answered like RealtimeKit would - a meeting or a participant gets a made-up id, a key
 * is a made-up string naming the participant -, unless a response was queued. No test ever talks to RealtimeKit.
 * Participants stay in their meeting until they are deleted, so a list answers who is left (inMeeting() puts somebody in).
 * A 404 is told with the API's own words (notFound()); during() runs something while RealtimeKit "works" on a request.
 * STATIC on purpose, like LiveKitHttpMock (the browser reboots the kernel between requests). Call reset() in setUp().
 */
final class RealtimeKitHttpMock
{
    /** @var list<array{method: string, url: string, body: array<mixed>}> */
    private static array $requests = [];

    /** @var list<MockResponse> */
    private static array $queued = [];

    private static int $sequence = 0;

    /** @var array<string, array<string, string>> meeting id → participant id → custom participant id */
    private static array $participants = [];

    /** @var null|array{path: string, do: Closure(): void} */
    private static null|array $during = null;

    public static function client(): MockHttpClient
    {
        return new MockHttpClient(static function (string $method, string $url, array $options): MockResponse {
            $body = $options['body'] ?? '';
            $decoded = is_string($body) && $body !== '' ? json_decode($body, true) : [];
            self::$requests[] = ['method' => $method, 'url' => $url, 'body' => is_array($decoded) ? $decoded : []];

            if (self::$during !== null && str_ends_with($method . ' ' . $url, self::$during['path'])) {
                $do = self::$during['do'];
                self::$during = null;
                $do();
            }

            return array_shift(self::$queued) ?? self::answerFor($method, $url, is_array($decoded) ? $decoded : []);
        });
    }

    /**
     * @param array<mixed> $data
     */
    public static function answer(array $data, int $status = 200): MockResponse
    {
        $json = $status >= 200 && $status < 300
            ? ['success' => true, 'data' => $data]
            : ['success' => false, 'errors' => [['message' => 'refused in a test']]];

        return new MockResponse(json_encode($json, JSON_THROW_ON_ERROR), [
            'http_code' => $status,
            'response_headers' => ['content-type' => 'application/json'],
        ]);
    }

    /**
     * What RealtimeKit answers about a meeting, a participant or a preset (role) it does not know - all of them 404
     */
    public static function notFound(string $message = 'Meeting not found'): MockResponse
    {
        return new MockResponse(json_encode(['success' => false, 'error' => ['code' => 404, 'message' => $message]], JSON_THROW_ON_ERROR), [
            'http_code' => 404,
            'response_headers' => ['content-type' => 'application/json'],
        ]);
    }

    /**
     * Something that happens while RealtimeKit works on the next request whose URL ends like this
     *
     * @param Closure(): void $do
     */
    public static function during(string $urlEnd, Closure $do): void
    {
        self::$during = ['path' => $urlEnd, 'do' => $do];
    }

    public static function queue(MockResponse ...$responses): void
    {
        foreach ($responses as $response) {
            self::$queued[] = $response;
        }
    }

    /**
     * @return list<array{method: string, url: string, body: array<mixed>}>
     */
    public static function requests(): array
    {
        return self::$requests;
    }

    public static function reset(): void
    {
        self::$requests = [];
        self::$queued = [];
        self::$sequence = 0;
        self::$participants = [];
        self::$during = null;
    }

    /**
     * @param array<string, string> $participants participant id → custom participant id
     */
    public static function inMeeting(string $meetingId, array $participants): void
    {
        self::$participants[$meetingId] = [...(self::$participants[$meetingId] ?? []), ...$participants];
    }

    /**
     * @return array<string, string> participant id → custom participant id
     */
    public static function participantsOf(string $meetingId): array
    {
        return self::$participants[$meetingId] ?? [];
    }

    /**
     * @param array<mixed> $body
     */
    private static function answerFor(string $method, string $url, array $body): MockResponse
    {
        $path = (string) parse_url($url, PHP_URL_PATH);
        self::$sequence++;

        if (preg_match('~/meetings/([^/]+)/participants(?:/([^/]+))?$~', $path, $matches) === 1) {
            $meetingId = $matches[1];

            if ($method === 'POST') {
                $customId = $body['custom_participant_id'] ?? null;
                self::inMeeting($meetingId, ['participant-' . self::$sequence => is_string($customId) ? $customId : '']);
            } elseif ($method === 'DELETE' && isset($matches[2])) {
                unset(self::$participants[$meetingId][$matches[2]]);
            } elseif ($method === 'GET' && isset($matches[2]) === false) {
                return self::answer(self::participantsPage($meetingId, $url));
            }
        }

        return match (true) {
            $method === 'POST' && str_ends_with($path, '/meetings') => self::answer(['id' => 'meeting-' . self::$sequence]),
            $method === 'POST' && str_ends_with($path, '/participants') => self::answer(['id' => 'participant-' . self::$sequence, 'token' => 'key-of-participant-' . self::$sequence]),
            $method === 'POST' && str_ends_with($path, '/token') => self::answer(['token' => 'key-' . self::$sequence . '-of-' . basename(dirname($path))]),
            $method === 'GET' && str_contains($path, '/presets') => self::answer([]),
            $method === 'GET' && str_ends_with($path, '/active-session') => self::answer(['live_participants' => 0]),
            $method === 'POST' && str_ends_with($path, '/presets') => self::answer(['id' => 'preset-' . self::$sequence]),
            default => self::answer([]),
        };
    }

    /**
     * @return list<array{id: string, custom_participant_id: string, name: string, preset_name: string}>
     */
    private static function participantsPage(string $meetingId, string $url): array
    {
        parse_str((string) parse_url($url, PHP_URL_QUERY), $query);
        $perPage = is_numeric($query['per_page'] ?? null) ? max(1, (int) $query['per_page']) : 25;
        $page = is_numeric($query['page_no'] ?? null) ? max(1, (int) $query['page_no']) : 1;
        $list = [];

        foreach (array_slice(self::participantsOf($meetingId), ($page - 1) * $perPage, $perPage, true) as $id => $customId) {
            $list[] = ['id' => $id, 'custom_participant_id' => $customId, 'name' => 'Somebody', 'preset_name' => 'puzzler'];
        }

        return $list;
    }
}
