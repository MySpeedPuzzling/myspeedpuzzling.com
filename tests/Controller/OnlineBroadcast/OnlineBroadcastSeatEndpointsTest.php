<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller\OnlineBroadcast;

use Doctrine\DBAL\Connection;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Message\ChangeOnlineStageSettings;
use SpeedPuzzling\Web\Message\RetryLiveVideoRemoval;
use SpeedPuzzling\Web\MessageHandler\RetryLiveVideoRemovalHandler;
use SpeedPuzzling\Web\Services\OnlineRounds\OnlineBoard;
use SpeedPuzzling\Web\Services\OnlineRounds\OnlinePeopleDirectory;
use SpeedPuzzling\Web\Services\Stage\OnlineStageView;
use SpeedPuzzling\Web\Tests\DataFixtures\OnlineRoundsFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\LiveVideoTesting;
use SpeedPuzzling\Web\Tests\TestClock;
use SpeedPuzzling\Web\Tests\TestDouble\RealtimeKitHttpMock;
use SpeedPuzzling\Web\Tests\TestingLogin;
use SpeedPuzzling\Web\Value\StageSwitch;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Transport\InMemory\InMemoryTransport;

/**
 * The Broadcast's commentator seats (venue-parts.md §3 "As built: B" B3): the director adds a host's seat or a seat by
 * link (shown once), at most four a day and one per host; a seat's page shows the program's public answer, its key is a
 * `k:` participant of the day's hall; on air it is heard and named on the program (never on the Stage); removed or
 * "Broadcast" off, its pages 404 and its participant leaves the hall - "Broadcast" off revokes the links for good and takes
 * a host's seat off the air.
 */
final class OnlineBroadcastSeatEndpointsTest extends WebTestCase
{
    use LiveVideoTesting;

    private const string COMPETITION = OnlineRoundsFixture::COMPETITION_ONLINE_TEST_CUP;
    private const string BASE = '/en/online-competitions/' . self::COMPETITION . '/broadcast';
    private const string STAGE = '/en/online-competitions/' . self::COMPETITION . '/stage';
    private const string DAY = 'hall:' . self::COMPETITION . ':2026-10-14';
    private const string HOST_PUBLIC_ID = 'abcdef0123456789';

    protected function setUp(): void
    {
        self::resetLiveVideoDoubles();
    }

    protected function tearDown(): void
    {
        $this->restoreLiveVideo();

        parent::tearDown();
    }

    public function testTheDirectorAddsSeatsWithinTheLimits(): void
    {
        $browser = self::createClient();
        $this->roundInAnHour($browser);
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_ADMIN);

        // "Broadcast" off: no seat
        $this->postTo($browser, self::BASE . '/add-seat', ['day' => self::DAY, 'label' => 'Anna']);
        self::assertResponseStatusCodeSame(409);
        self::assertSame('broadcast_off', $this->json($browser)['error'] ?? null);

        $this->broadcastOn($browser);

        // A host who never opened a host page of the event: not one of its hosts in the video rooms
        $this->postTo($browser, self::BASE . '/add-seat', ['day' => self::DAY, 'host' => PlayerFixture::PLAYER_ADMIN]);
        self::assertResponseStatusCodeSame(409);
        self::assertSame('not_a_host', $this->json($browser)['error'] ?? null);

        // A host's seat: named by their public name, no link
        $this->hostInTheRooms($browser);
        $this->postTo($browser, self::BASE . '/add-seat', ['day' => self::DAY, 'host' => PlayerFixture::PLAYER_ADMIN]);
        self::assertResponseIsSuccessful();
        self::assertNull($this->json($browser)['seatUrl'] ?? null);
        $this->postTo($browser, self::BASE . '/add-seat', ['day' => self::DAY, 'host' => PlayerFixture::PLAYER_ADMIN]);
        self::assertResponseStatusCodeSame(409);
        self::assertSame('already_seated', $this->json($browser)['error'] ?? null);

        // A link seat: its address once, never stored or shown again
        $url = $this->newLinkSeat($browser, '  Anna  -   commentary  ');
        self::assertStringContainsString('no-store', (string) $browser->getResponse()->headers->get('Cache-Control'));
        self::assertMatchesRegularExpression('~^http://localhost/broadcast-seat/[A-Za-z0-9_-]{43}\?lang=cs$~', $url);
        $token = self::tokenOf($url);

        $browser->request('GET', self::BASE . '/state?day=' . self::DAY);
        $director = $this->json($browser);
        self::assertStringNotContainsString($token, (string) $browser->getResponse()->getContent());
        self::assertIsArray($director['seats'] ?? null);
        $list = $director['seats']['list'] ?? null;
        self::assertIsArray($list);
        self::assertSame([['host', false, true], ['link', false, false]], array_map(static fn (mixed $seat): array => [self::at($seat, 'kind'), self::at($seat, 'onAir'), self::at($seat, 'mine')], $list));
        self::assertSame('Anna - commentary', self::at($list, 1, 'label'));
        self::assertSame([], $director['seats']['hosts'] ?? null, 'a host with a seat is not offered again');
        self::assertIsString($director['seats']['mySeatUrl'] ?? null);

        // Four a day
        $this->newLinkSeat($browser, 'Third');
        $this->newLinkSeat($browser, 'Fourth');
        $this->postTo($browser, self::BASE . '/add-seat', ['day' => self::DAY, 'label' => 'Fifth']);
        self::assertResponseStatusCodeSame(409);
        self::assertSame('seats_full', $this->json($browser)['error'] ?? null);

        // Nobody but a host of the event adds one
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);
        $this->postTo($browser, self::BASE . '/add-seat', ['day' => self::DAY, 'label' => 'Intruder']);
        self::assertResponseStatusCodeSame(403);
    }

    public function testALinkSeatWatchesTheProgramAndIsHeardOnlyOnAir(): void
    {
        $browser = self::createClient();
        $this->roundInAnHour($browser);
        $this->broadcastOn($browser);
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_ADMIN);
        $this->hostInTheRooms($browser);
        self::getContainer()->get(OnlineStageView::class)->forget(self::DAY);
        $token = self::tokenOf($this->newLinkSeat($browser, '<b>Anna</b>'));
        $browser->getCookieJar()->clear();

        // The page: standalone, private, in the link's language, nothing of the site, no cookie
        $crawler = $browser->request('GET', '/broadcast-seat/' . $token . '?lang=cs');
        self::assertResponseIsSuccessful();
        foreach (['Cache-Control' => 'private', 'X-Robots-Tag' => 'noindex, nofollow', 'Referrer-Policy' => 'same-origin'] as $header => $value) {
            self::assertStringContainsString($value, (string) $browser->getResponse()->headers->get($header), $header);
        }
        self::assertSame('cs', $crawler->filter('html')->attr('lang'));
        self::assertSame('Připojit se k vysílání', trim($crawler->filter('[data-seat-join]')->text()), 'the link\'s language, not only its <html lang>');
        self::assertSame('<b>Anna</b>', $crawler->filter('[data-seat-label]')->text());
        self::assertStringNotContainsString('<b>Anna</b>', (string) $browser->getResponse()->getContent(), 'the label as text');
        self::assertCount(0, $crawler->filter('.navbar, footer'));
        self::assertSame([], $browser->getResponse()->headers->getCookies());

        // Its state: the program's public answer + `me`, off air
        $state = $this->seatState($browser, $token);
        self::assertFalse($state['live']);
        self::assertSame(['video', 'label', 'host', 'onAir'], array_keys((array) $state['me']));
        $video = self::at($state, 'me', 'video');
        self::assertIsString($video);
        self::assertMatchesRegularExpression('~^k:[0-9a-f]{16}$~', $video);
        self::assertFalse(self::at($state, 'me', 'onAir'));

        // Its key: a `k:` participant of the day's hall, recorded so it can be taken out
        $browser->request('POST', '/broadcast-seat/' . $token . '/key');
        self::assertResponseIsSuccessful();
        $key = $this->json($browser);
        self::assertSame(self::DAY, $key['room'] ?? null);
        self::assertSame($video, $key['identity'] ?? null);
        self::assertSame(1, $this->connection($browser)->fetchOne('SELECT COUNT(*) FROM live_video_member WHERE custom_participant_id = :id', ['id' => $video]));

        // On air (the director's switch and the broadcast live): heard and named on the program, never its own voice
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_ADMIN);
        $seatId = $this->seatIdOf($browser, '<b>Anna</b>');
        $this->postTo($browser, self::BASE . '/act', ['act' => 'go_live', 'day' => self::DAY, 'version' => 0]);
        self::assertResponseIsSuccessful();
        $version = $this->json($browser)['version'] ?? null;
        $this->postTo($browser, self::BASE . '/act', ['act' => 'seat_on', 'day' => self::DAY, 'version' => $version, 'seatId' => $seatId]);
        self::assertResponseIsSuccessful();

        $onAir = $this->seatState($browser, $token);
        self::assertTrue(self::at($onAir, 'me', 'onAir'));
        self::assertNotContains($video, (array) $onAir['voices'], 'a seat never hears itself');
        self::assertSame([['video' => $video, 'name' => '<b>Anna</b>']], $onAir['seats']);

        $program = $this->programOf($browser);
        self::assertContains($video, (array) $program['voices']);
        // Commentators alone (nobody of the Stage on air): the Host scene shows the seat, never the break
        self::assertSame('host', self::at($program, 'stage', 'scene'));
        self::assertSame($video, self::at($program, 'stage', 'speaker', 'video'));
        self::assertSame([['video' => $video, 'name' => '<b>Anna</b>']], $program['seats']);

        // Never on the Stage: neither its voices nor its picture
        $browser->request('GET', self::STAGE . '/state?day=' . self::DAY);
        self::assertResponseIsSuccessful();
        self::assertStringNotContainsString($video, (string) $browser->getResponse()->getContent());

        // Off air again: muted on its page, gone from the program
        $version = $this->json($browser)['version'] ?? null;
        $browser->request('GET', self::BASE . '/state?day=' . self::DAY);
        $this->postTo($browser, self::BASE . '/act', ['act' => 'seat_off', 'day' => self::DAY, 'version' => $this->json($browser)['version'] ?? $version, 'seatId' => $seatId]);
        self::assertResponseIsSuccessful();
        self::assertFalse(self::at($this->seatState($browser, $token), 'me', 'onAir'));
        self::assertNotContains($video, (array) $this->programOf($browser)['voices']);
    }

    public function testARemovedSeatStopsAndLeavesTheHall(): void
    {
        $browser = self::createClient();
        $this->roundInAnHour($browser);
        $this->broadcastOn($browser);
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_ADMIN);
        $this->hostInTheRooms($browser);
        $first = self::tokenOf($this->newLinkSeat($browser, 'First'));
        $second = self::tokenOf($this->newLinkSeat($browser, 'Second'));
        // Both in the hall (a key each: recorded members)
        foreach ([$first, $second] as $token) {
            $browser->request('POST', '/broadcast-seat/' . $token . '/key');
            self::assertResponseIsSuccessful();
        }

        // Removed: every page of the link 404s at once, its participant is deleted at RealtimeKit
        RealtimeKitHttpMock::reset();
        $this->postTo($browser, self::BASE . '/remove-seat', ['day' => self::DAY, 'seatId' => $this->seatIdOf($browser, 'First')]);
        self::assertResponseIsSuccessful();
        self::assertNotSame([], array_filter(RealtimeKitHttpMock::requests(), static fn (array $request): bool => $request['method'] === 'DELETE'), 'its participant leaves the hall');
        foreach (['', '/state', '/people'] as $path) {
            $browser->request('GET', '/broadcast-seat/' . $first . $path);
            self::assertResponseStatusCodeSame(404, 'removed' . $path);
        }
        $browser->request('POST', '/broadcast-seat/' . $first . '/key');
        self::assertResponseStatusCodeSame(404);
        $this->seatState($browser, $second);

        // A host's own seat under the event's address: their page while they have one
        $this->postTo($browser, self::BASE . '/add-seat', ['day' => self::DAY, 'host' => PlayerFixture::PLAYER_ADMIN]);
        self::assertResponseIsSuccessful();
        $crawler = $browser->request('GET', self::BASE . '/seat?day=' . self::DAY);
        self::assertResponseIsSuccessful();
        self::assertCount(1, $crawler->filter('#msp-broadcast-seat[data-csrf-token]'));
        $browser->request('GET', self::BASE . '/seat/state?day=' . self::DAY);
        self::assertResponseIsSuccessful();
        self::assertTrue(self::at($this->json($browser), 'me', 'host'));
        $this->postTo($browser, self::BASE . '/seat/key?day=' . self::DAY, []);
        self::assertResponseIsSuccessful();
        $identity = self::at($this->json($browser), 'identity');
        self::assertIsString($identity);
        self::assertStringStartsWith('k:', $identity);

        // "Broadcast" off: every seat's page 404s, their participants leave the halls (the link seats revoked)
        RealtimeKitHttpMock::reset();
        $browser->request('POST', self::STAGE . '/settings', ['_token' => 'csrf-token', 'switch' => 'broadcast', 'on' => '0']);
        self::assertResponseStatusCodeSame(303);
        $browser->request('GET', '/broadcast-seat/' . $second . '/state');
        self::assertResponseStatusCodeSame(404);
        $browser->request('GET', self::BASE . '/seat/state?day=' . self::DAY);
        self::assertResponseStatusCodeSame(404);
        self::assertGreaterThanOrEqual(2, count(array_filter(RealtimeKitHttpMock::requests(), static fn (array $request): bool => $request['method'] === 'DELETE')), 'both seats leave the hall');
    }

    public function testBroadcastOffRevokesTheLinksAndTakesTheHostsSeatOffTheAir(): void
    {
        $browser = self::createClient();
        $this->roundInAnHour($browser);
        $this->broadcastOn($browser);
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_ADMIN);
        $this->hostInTheRooms($browser);
        $token = self::tokenOf($this->newLinkSeat($browser, 'Anna'));
        $this->postTo($browser, self::BASE . '/add-seat', ['day' => self::DAY, 'host' => PlayerFixture::PLAYER_ADMIN]);
        self::assertResponseIsSuccessful();
        $hostSeat = $this->seatIdOf($browser, 'Admin User');

        $this->postTo($browser, self::BASE . '/act', ['act' => 'go_live', 'day' => self::DAY, 'version' => 0]);
        self::assertResponseIsSuccessful();
        foreach ([$this->seatIdOf($browser, 'Anna'), $hostSeat] as $seatId) {
            $browser->request('GET', self::BASE . '/state?day=' . self::DAY);
            $this->postTo($browser, self::BASE . '/act', ['act' => 'seat_on', 'day' => self::DAY, 'version' => $this->json($browser)['version'] ?? null, 'seatId' => $seatId]);
            self::assertResponseIsSuccessful();
        }

        foreach (['0', '1'] as $on) {
            $browser->request('POST', self::STAGE . '/settings', ['_token' => 'csrf-token', 'switch' => 'broadcast', 'on' => $on]);
            self::assertResponseStatusCodeSame(303);
        }

        // On again: the link is dead for good (a new one from the director), the host's seat is there, off the air
        $browser->request('GET', '/broadcast-seat/' . $token . '/state');
        self::assertResponseStatusCodeSame(404);
        $browser->request('GET', self::BASE . '/state?day=' . self::DAY);
        $list = self::at($this->json($browser), 'seats', 'list');
        self::assertIsArray($list);
        self::assertSame([[$hostSeat, false]], array_map(static fn (mixed $seat): array => [self::at($seat, 'id'), self::at($seat, 'onAir')], $list));
        $program = $this->programOf($browser);
        self::assertSame([], $program['seats'], 'nobody on air by the choice made before "Broadcast" off');
        foreach ((array) $program['voices'] as $voice) {
            self::assertIsString($voice);
            self::assertStringStartsNotWith('k:', $voice);
        }
        $this->postTo($browser, self::BASE . '/seat/key?day=' . self::DAY, []);
        self::assertResponseIsSuccessful();
    }

    public function testARefusedDeleteOfARemovedSeatIsTriedAgain(): void
    {
        $browser = self::createClient();
        $this->roundInAnHour($browser);
        $this->broadcastOn($browser);
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_ADMIN);
        $this->hostInTheRooms($browser);
        $token = self::tokenOf($this->newLinkSeat($browser, 'Anna'));
        $browser->request('POST', '/broadcast-seat/' . $token . '/key');
        self::assertResponseIsSuccessful();
        $video = self::at($this->json($browser), 'identity');
        self::assertIsString($video);
        $member = $this->connection($browser)->fetchOne('SELECT id FROM live_video_member WHERE custom_participant_id = :id', ['id' => $video]);
        self::assertIsString($member);

        // A seat still in use: a retry leaves it in the hall
        RealtimeKitHttpMock::reset();
        $browser->getContainer()->get(RetryLiveVideoRemovalHandler::class)(new RetryLiveVideoRemoval($member));
        self::assertSame([], $this->deletes(), 'a seat in use stays');

        // Removed while RealtimeKit refuses the delete: still in the hall, tried again from the queue
        RealtimeKitHttpMock::queue(RealtimeKitHttpMock::answer([], 500));
        $this->postTo($browser, self::BASE . '/remove-seat', ['day' => self::DAY, 'seatId' => $this->seatIdOf($browser, 'Anna')]);
        self::assertResponseIsSuccessful();
        $transport = $browser->getContainer()->get('messenger.transport.async');
        self::assertInstanceOf(InMemoryTransport::class, $transport);
        $retries = array_values(array_filter(array_map(static fn (Envelope $envelope): object => $envelope->getMessage(), $transport->getSent()), static fn (object $message): bool => $message instanceof RetryLiveVideoRemoval));
        self::assertEquals([new RetryLiveVideoRemoval($member)], $retries);
        self::assertSame(1, $this->connection($browser)->fetchOne('SELECT COUNT(*) FROM live_video_member WHERE id = :id', ['id' => $member]));

        // The retry: a removed seat counts as still out - deleted there and forgotten
        RealtimeKitHttpMock::reset();
        $browser->getContainer()->get(RetryLiveVideoRemovalHandler::class)(new RetryLiveVideoRemoval($member));
        self::assertCount(1, $this->deletes());
        self::assertSame(0, $this->connection($browser)->fetchOne('SELECT COUNT(*) FROM live_video_member WHERE id = :id', ['id' => $member]));
    }

    public function testAKeyMadeWhileTheSeatIsRemovedIsDeletedAgainAndRefused(): void
    {
        $browser = self::createClient();
        $this->roundInAnHour($browser);
        $this->broadcastOn($browser);
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_ADMIN);
        $this->hostInTheRooms($browser);
        $token = self::tokenOf($this->newLinkSeat($browser, 'Anna'));
        $seatId = $this->seatIdOf($browser, 'Anna');
        $connection = $this->connection($browser);

        // The director's Remove lands while RealtimeKit makes the participant: the door had let the request in long before
        RealtimeKitHttpMock::reset();
        $removed = false;
        RealtimeKitHttpMock::during('/participants', static function () use ($connection, $seatId, &$removed): void {
            $connection->executeStatement('UPDATE online_broadcast_seat SET removed_at = :at WHERE id = :id', ['at' => TestClock::now()->format('Y-m-d H:i:s'), 'id' => $seatId]);
            $removed = true;
        });
        $browser->request('POST', '/broadcast-seat/' . $token . '/key');

        self::assertTrue($removed, 'removed while the key was made');
        self::assertResponseStatusCodeSame(404);
        self::assertCount(1, $this->deletes(), 'the participant just made is deleted again');
        self::assertSame(0, $connection->fetchOne("SELECT COUNT(*) FROM live_video_member WHERE custom_participant_id LIKE 'k:%'"));
    }

    public function testAMadeUpOrMalformedSeatLinkIsTheSame404(): void
    {
        $browser = self::createClient();

        foreach (['short', str_repeat('A', 43)] as $wrong) {
            $browser->request('GET', '/broadcast-seat/' . $wrong);
            self::assertResponseStatusCodeSame(404, $wrong);
            $browser->request('GET', '/broadcast-seat/' . $wrong . '/state');
            self::assertResponseStatusCodeSame(404, $wrong);
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function seatState(KernelBrowser $browser, string $token): array
    {
        $browser->request('GET', '/broadcast-seat/' . $token . '/state');
        self::assertResponseIsSuccessful();

        return $this->json($browser);
    }

    /**
     * The program page's own answer, through a link of its own
     *
     * @return array<string, mixed>
     */
    private function programOf(KernelBrowser $browser): array
    {
        $this->postTo($browser, self::BASE . '/program-link', ['lang' => 'en']);
        self::assertResponseIsSuccessful();
        $url = self::at($this->json($browser), 'programUrl');
        self::assertIsString($url);
        $browser->request('GET', (string) preg_replace('~^http://localhost(/program/[A-Za-z0-9_-]{43}).*$~', '$1', $url) . '/state');
        self::assertResponseIsSuccessful();

        return $this->json($browser);
    }

    private function seatIdOf(KernelBrowser $browser, string $label): string
    {
        $browser->request('GET', self::BASE . '/state?day=' . self::DAY);
        $list = self::at($this->json($browser), 'seats', 'list');
        self::assertIsArray($list);

        foreach ($list as $seat) {
            if (is_array($seat) && ($seat['label'] ?? null) === $label && is_string($seat['id'] ?? null)) {
                return $seat['id'];
            }
        }

        self::fail('No seat ' . $label);
    }

    private function newLinkSeat(KernelBrowser $browser, string $label): string
    {
        $this->postTo($browser, self::BASE . '/add-seat', ['day' => self::DAY, 'label' => $label, 'lang' => 'cs']);
        self::assertResponseIsSuccessful();
        $url = $this->json($browser)['seatUrl'] ?? null;
        self::assertIsString($url);

        return $url;
    }

    private static function tokenOf(string $url): string
    {
        return (string) preg_replace('~^.*/broadcast-seat/([A-Za-z0-9_-]{43}).*$~', '$1', $url);
    }

    /** The event's host in its video rooms (a host page with live video opened once) */
    private function hostInTheRooms(KernelBrowser $browser): void
    {
        $this->connection($browser)->insert('live_video_host', [
            'id' => Uuid::uuid7()->toString(),
            'public_id' => self::HOST_PUBLIC_ID,
            'created_at' => TestClock::now()->format('Y-m-d H:i:s'),
            'competition_id' => self::COMPETITION,
            'player_id' => PlayerFixture::PLAYER_ADMIN,
        ]);
        self::getContainer()->get(OnlinePeopleDirectory::class)->forget(self::COMPETITION);
    }

    /** The Online Test Cup is a draft: nothing of a draft leaves its hosts' pages */
    private function broadcastOn(KernelBrowser $browser): void
    {
        $this->connection($browser)->executeStatement('UPDATE competition SET is_draft = false WHERE id = :id', ['id' => self::COMPETITION]);
        $browser->getContainer()->get(MessageBusInterface::class)->dispatch(new ChangeOnlineStageSettings(self::COMPETITION, PlayerFixture::PLAYER_ADMIN, StageSwitch::Broadcast, true));
    }

    private function roundInAnHour(KernelBrowser $browser): void
    {
        $this->connection($browser)->executeStatement(
            "UPDATE competition_round SET starts_at = '2026-10-14 13:00:00', stopwatch_status = NULL, stopwatch_started_at = NULL, stopwatch_stopped_at = NULL WHERE id = :id",
            ['id' => OnlineRoundsFixture::ROUND_ONLINE_SOLO],
        );
        self::getContainer()->get(OnlineBoard::class)->forget(OnlineRoundsFixture::ROUND_ONLINE_SOLO);
        self::getContainer()->get(OnlinePeopleDirectory::class)->forget(self::COMPETITION);
    }

    /**
     * @param array<string, mixed> $body
     */
    private function postTo(KernelBrowser $browser, string $url, array $body): void
    {
        $browser->request('POST', $url, server: [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_ACCEPT' => 'application/json',
            'HTTP_ORIGIN' => 'http://localhost',
            'HTTP_REFERER' => 'http://localhost/',
            'HTTP_X_CSRF_TOKEN' => 'csrf-token',
        ], content: json_encode($body, JSON_THROW_ON_ERROR));
    }

    /**
     * @return array<string, mixed>
     */
    private function json(KernelBrowser $browser): array
    {
        $answer = json_decode((string) $browser->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($answer);

        /** @var array<string, mixed> $answer */
        return $answer;
    }

    private function connection(KernelBrowser $browser): Connection
    {
        return $browser->getContainer()->get(Connection::class);
    }

    /**
     * @return list<string> the urls RealtimeKit was asked to delete
     */
    private function deletes(): array
    {
        return array_values(array_map(
            static fn (array $request): string => $request['url'],
            array_filter(RealtimeKitHttpMock::requests(), static fn (array $request): bool => $request['method'] === 'DELETE'),
        ));
    }

    private static function at(mixed $value, string|int ...$path): mixed
    {
        foreach ($path as $key) {
            if (!is_array($value) || !array_key_exists($key, $value)) {
                return null;
            }

            $value = $value[$key];
        }

        return $value;
    }
}
