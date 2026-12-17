<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Services\LiveVideo;

use DateTimeImmutable;
use PHPUnit\Framework\TestCase;
use SpeedPuzzling\Web\Exceptions\RealtimeKitRequestFailed;
use SpeedPuzzling\Web\Message\SyncLiveVideoRoles;
use SpeedPuzzling\Web\MessageHandler\SyncLiveVideoRolesHandler;
use SpeedPuzzling\Web\Services\LiveVideo\LiveVideoRoles;
use SpeedPuzzling\Web\Services\LiveVideo\RealtimeKitApi;
use SpeedPuzzling\Web\Services\LiveVideo\RealtimeKitSettings;
use SpeedPuzzling\Web\Value\LiveVideoRole;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

/**
 * Cloudflare RealtimeKit's REST client (docs/features/online-competitions/venue.md §2.3) and the roles it makes: the
 * app's paths, the API token only in the header, an expiry on every key, refusals and missing settings as
 * RealtimeKitRequestFailed, the presets created or brought back to LiveVideoRoles.
 */
final class RealtimeKitApiTest extends TestCase
{
    /** @var list<array{method: string, url: string, headers: list<string>, body: string}> */
    private array $requests = [];

    public function testAParticipantWithAKeyThatExpires(): void
    {
        $api = $this->api([
            ['success' => true, 'data' => ['id' => 'participant-1', 'token' => 'the-key']],
            ['success' => true, 'data' => ['token' => 'second-key']],
        ]);

        $participant = $api->addParticipant('meeting-1', 'puzzler', 'p:x', 'Olivia', new DateTimeImmutable('2026-12-17 15:00:00', new \DateTimeZone('Europe/Prague')));
        $key = $api->refreshKey('meeting-1', 'participant-1', new DateTimeImmutable('2026-12-17 20:30:00 UTC'));

        self::assertSame('participant-1', $participant->id);
        self::assertSame('the-key', $participant->key);
        self::assertSame('second-key', $key);
        self::assertSame('POST', $this->requests[0]['method']);
        self::assertSame('https://api.cloudflare.com/client/v4/accounts/acc/realtime/kit/app/meetings/meeting-1/participants', $this->requests[0]['url']);
        self::assertContains('Authorization: Bearer secret-token', $this->requests[0]['headers']);
        self::assertSame([
            'name' => 'Olivia',
            'preset_name' => 'puzzler',
            'custom_participant_id' => 'p:x',
            'token' => ['expires_on' => '2026-12-17T14:00:00.000Z'],
        ], json_decode($this->requests[0]['body'], true));
        self::assertSame(['expires_on' => '2026-12-17T20:30:00.000Z'], json_decode($this->requests[1]['body'], true));
        self::assertStringEndsWith('/meetings/meeting-1/participants/participant-1/token', $this->requests[1]['url']);
        self::assertStringNotContainsString('secret-token', $this->requests[0]['body']);
    }

    public function testRefusalsAndGoneParticipants(): void
    {
        $api = $this->api([
            ['status' => 404, 'success' => false, 'errors' => [['message' => 'Participant not found']]],
            ['status' => 403, 'success' => false, 'errors' => [['message' => 'Forbidden']]],
            ['status' => 404, 'success' => false],
        ]);

        // Gone already = nothing to delete
        $api->deleteParticipant('meeting-1', 'participant-1');
        self::assertSame('DELETE', $this->requests[0]['method']);

        try {
            $api->createMeeting('msp hall:x');
            self::fail('A refusal throws');
        } catch (RealtimeKitRequestFailed $e) {
            self::assertSame(403, $e->httpStatus);
            self::assertStringContainsString('Forbidden', $e->getMessage());
            self::assertStringNotContainsString('secret-token', $e->getMessage());
        }

        self::assertSame(0, $api->liveParticipantCount('meeting-1'), 'no active session = nobody');
    }

    /**
     * Our account and app are in every URL, and an HTTP client quotes the URL when it fails: none of it may reach a log
     * or Sentry - not in the message, not in a chained exception, not in an argument of the trace
     */
    public function testAFailureNeverTellsOurAccountAndApp(): void
    {
        $settings = new RealtimeKitSettings('account-4711', 'app-0815', 'secret-token');
        $timeout = new RealtimeKitApi(new MockHttpClient(static function (string $method, string $url): MockResponse {
            return new MockResponse('', ['error' => 'Idle timeout reached for "' . $url . '"']);
        }), $settings);
        $refusal = new RealtimeKitApi(new MockHttpClient(static fn (string $method, string $url): MockResponse => new MockResponse(
            (string) json_encode(['success' => false, 'error' => ['code' => 404, 'message' => 'No app app-0815 in account-4711']]),
            ['http_code' => 404],
        )), $settings);

        foreach ([$timeout, $refusal] as $api) {
            try {
                $api->addParticipant('meeting-1', 'puzzler', 'p:x', 'Olivia', new DateTimeImmutable('2026-12-17 15:00:00 UTC'));
                self::fail('A failure throws');
            } catch (RealtimeKitRequestFailed $e) {
                self::assertNull($e->getPrevious());
                self::assertNotSame('', $e->getMessage());

                foreach (['account-4711', 'app-0815', 'secret-token'] as $secret) {
                    self::assertStringNotContainsString($secret, (string) $e);
                }
            }
        }

        self::assertFalse($refusal->meetingExists('meeting-1'));
    }

    public function testWithoutSettingsNothingIsAsked(): void
    {
        $api = new RealtimeKitApi(new MockHttpClient(function (): MockResponse {
            self::fail('No request without settings');
        }), new RealtimeKitSettings('acc', '', 'secret-token'));

        $this->expectException(RealtimeKitRequestFailed::class);
        $api->createMeeting('msp hall:x');
    }

    public function testTheRolesAreCreatedOrBroughtBack(): void
    {
        $api = $this->api([
            ['success' => true, 'data' => [['id' => 'preset-host', 'name' => 'host'], ['id' => 'other', 'name' => 'webinar_viewer']]],
            ['success' => true, 'data' => ['id' => 'preset-puzzler']],
            ['success' => true, 'data' => []],
            ['success' => true, 'data' => ['id' => 'preset-viewer']],
        ]);

        $report = new SyncLiveVideoRolesHandler($api)(new SyncLiveVideoRoles());

        self::assertSame(['puzzler' => 'created', 'host' => 'updated', 'viewer' => 'created'], $report);
        self::assertSame(['GET', 'POST', 'PATCH', 'POST'], array_column($this->requests, 'method'));
        self::assertStringEndsWith('/presets/preset-host', $this->requests[2]['url']);

        $puzzler = json_decode($this->requests[1]['body'], true);
        self::assertIsArray($puzzler);
        self::assertSame('puzzler', self::at($puzzler, 'name'));
        self::assertSame(['video' => ['can_produce' => 'ALLOWED'], 'audio' => ['can_produce' => 'ALLOWED'], 'screenshare' => ['can_produce' => 'NOT_ALLOWED']], self::at($puzzler, 'permissions', 'media'));
        self::assertFalse(self::at($puzzler, 'permissions', 'hidden_participant'));
        self::assertTrue(self::at($puzzler, 'config', 'media', 'video', 'simulcast'));

        $viewer = LiveVideoRoles::definition(LiveVideoRole::Viewer);
        self::assertTrue(self::at($viewer, 'permissions', 'hidden_participant'));
        self::assertSame('NOT_ALLOWED', self::at($viewer, 'permissions', 'media', 'video', 'can_produce'));
        self::assertSame('ALLOWED', self::at(LiveVideoRoles::definition(LiveVideoRole::Host), 'permissions', 'media', 'screenshare', 'can_produce'));

        foreach (LiveVideoRole::cases() as $role) {
            $permissions = self::at(LiveVideoRoles::definition($role), 'permissions');
            self::assertFalse(self::at($permissions, 'can_record'), $role->value);
            self::assertFalse(self::at($permissions, 'chat', 'public', 'can_send'), $role->value);
            self::assertFalse(self::at($permissions, 'can_edit_display_name'), $role->value);
        }

        $dry = $this->api([['success' => true, 'data' => [['id' => 'preset-host', 'name' => 'host']]]]);
        self::assertSame(['puzzler' => 'would create', 'host' => 'would update', 'viewer' => 'would create'], new SyncLiveVideoRolesHandler($dry)(new SyncLiveVideoRoles(dryRun: true)));
    }

    private static function at(mixed $value, string ...$path): mixed
    {
        foreach ($path as $key) {
            self::assertIsArray($value);
            $value = $value[$key] ?? null;
        }

        return $value;
    }

    /**
     * @param list<array<string, mixed>> $answers
     */
    private function api(array $answers): RealtimeKitApi
    {
        $this->requests = [];
        $client = new MockHttpClient(function (string $method, string $url, array $options) use (&$answers): MockResponse {
            /** @var list<string> $headers */
            $headers = $options['headers'] ?? [];
            $body = $options['body'] ?? '';
            $this->requests[] = ['method' => $method, 'url' => $url, 'headers' => $headers, 'body' => is_string($body) ? $body : ''];
            $answer = array_shift($answers) ?? ['success' => true, 'data' => []];
            $status = $answer['status'] ?? 200;
            unset($answer['status']);

            return new MockResponse((string) json_encode($answer), ['http_code' => is_int($status) ? $status : 200]);
        });

        return new RealtimeKitApi($client, new RealtimeKitSettings('acc', 'app', 'secret-token'));
    }
}
