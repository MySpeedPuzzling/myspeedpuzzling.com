<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller\Compete;

use SpeedPuzzling\Web\Tests\TestClock;
use Doctrine\ORM\EntityManagerInterface;
use SpeedPuzzling\Web\Entity\CompetitionParticipant;
use SpeedPuzzling\Web\Tests\DataFixtures\OnlineRoundsFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\QueryCountAssertions;
use SpeedPuzzling\Web\Tests\TestingLogin;
use SpeedPuzzling\Web\Value\OnlineToken;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;

/**
 * What every request of the participant API shares (contract §6, implementation-plan.md WP 1.5): no session cookie is
 * ever set, every refusal is JSON with the clock sample, and a link is rate limited (429 + Retry-After).
 */
final class CompeteApiGuardsTest extends WebTestCase
{
    use CompeteApiRequests;
    use QueryCountAssertions;

    // The live video endpoints' answer to an invitation to the studio (contract phase-1b.md §5)
    private const string UNKNOWN_INVITE = '018d0060-0000-7000-8000-00000000ffff';

    private KernelBrowser $browser;

    protected function setUp(): void
    {
        $this->browser = self::createClient();
        self::forgetCachedAccess($this->browser);
    }

    public function testNoEndpointEverSetsACookieNotEvenForASignedInPlayer(): void
    {
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_REGULAR);
        // loginUser() hands the token to the booted kernel itself - the next requests know the player only from the
        // session cookie, as real requests do
        $this->browser->request('GET', '/-/time');

        $token = OnlineRoundsFixture::TOKEN_CONNECTED;
        $requests = [
            ['GET', self::api($token, 'state'), null],
            ['POST', self::api($token, 'heartbeat'), ['deviceId' => OnlineRoundsFixture::DEVICE_CONNECTED]],
            ['POST', self::api($token, 'events'), ['deviceId' => OnlineRoundsFixture::DEVICE_CONNECTED, 'events' => []]],
            ['POST', self::api($token, 'media'), ['deviceId' => OnlineRoundsFixture::DEVICE_CONNECTED, 'kind' => 'periodic', 'takenMs' => self::nowMs(), 'bytes' => 35_000, 'contentType' => 'image/jpeg']],
            ['POST', self::api($token, 'video-token'), ['deviceId' => OnlineRoundsFixture::DEVICE_CONNECTED, 'room' => 'hall']],
            ['POST', self::api($token, 'studio-invites/' . self::UNKNOWN_INVITE), ['answer' => 'join']],
            ['GET', self::api($token, 'events'), null],
            ['GET', self::api($token, 'board'), null],
            ['GET', self::api($token, 'messages'), null],
            ['POST', self::api($token, 'messages'), ['id' => '0190a000-0000-7000-8000-00000000000a', 'kind' => 'problem', 'text' => null, 'claimedMs' => null]],
            ['GET', self::api('NoSuchLinkAnywhere2222', 'state'), null],
            ['GET', '/-/time', null],
        ];

        foreach ($requests as [$method, $url, $body]) {
            if ($body === null) {
                $this->browser->request($method, $url);
            } else {
                self::postJson($this->browser, $url, $body);
            }

            self::assertSame([], $this->browser->getResponse()->headers->getCookies(), $method . ' ' . $url);
        }
    }

    /**
     * Removed from the competition: the link opens nothing anywhere (the heartbeat knows it once its cached lookup is
     * read again - OnlineAccessLight::TTL_SECONDS at most)
     */
    public function testARemovedParticipantsLinkOpensNothingOnAnyEndpoint(): void
    {
        $entityManager = $this->browser->getContainer()->get(EntityManagerInterface::class);
        $participant = $entityManager->find(CompetitionParticipant::class, OnlineRoundsFixture::PARTICIPANT_CONNECTED);
        self::assertNotNull($participant);
        $participant->softDelete(TestClock::now());
        $entityManager->flush();

        $token = OnlineRoundsFixture::TOKEN_CONNECTED;
        $device = OnlineRoundsFixture::DEVICE_CONNECTED;

        $this->browser->request('GET', self::api($token, 'state'));
        self::assertRefused($this->browser, 404, 'unknown_link');

        self::postJson($this->browser, self::api($token, 'heartbeat'), ['deviceId' => $device]);
        self::assertRefused($this->browser, 404, 'unknown_link');

        self::postJson($this->browser, self::api($token, 'events'), ['deviceId' => $device, 'events' => []]);
        self::assertRefused($this->browser, 404, 'unknown_link');

        self::postJson($this->browser, self::api($token, 'media'), ['deviceId' => $device, 'kind' => 'periodic', 'takenMs' => self::nowMs(), 'bytes' => 35_000, 'contentType' => 'image/jpeg']);
        self::assertRefused($this->browser, 404, 'unknown_link');

        self::postJson($this->browser, self::api($token, 'video-token'), ['deviceId' => $device, 'room' => 'hall']);
        self::assertRefused($this->browser, 404, 'unknown_link');

        self::postJson($this->browser, self::api($token, 'studio-invites/' . self::UNKNOWN_INVITE), ['answer' => 'join']);
        self::assertRefused($this->browser, 404, 'unknown_link');

        $this->browser->request('GET', self::api($token, 'board'));
        self::assertRefused($this->browser, 404, 'unknown_link');
    }

    public function testAMethodOrPathTheApiDoesNotHaveIsAnsweredInJson(): void
    {
        $this->browser->request('GET', self::api(OnlineRoundsFixture::TOKEN_CONNECTED, 'events'));
        self::assertRefused($this->browser, 405, 'method_not_allowed');
        self::assertSame('POST', $this->browser->getResponse()->headers->get('Allow'));

        $this->browser->request('GET', self::api(OnlineRoundsFixture::TOKEN_CONNECTED, 'whatever'));
        self::assertRefused($this->browser, 404, 'not_found');
    }

    public function testALinkAskingTooOftenIsToldWhenToComeBack(): void
    {
        $token = $this->freshLink();
        $limiter = $this->browser->getContainer()->get('online_rate_limiter.online_participant');
        $limiter->create($token)->consume($limiter->create($token)->consume(0)->getLimit());

        $this->browser->request('GET', self::api($token, 'state'));
        self::assertRefused($this->browser, 429, 'rate_limited');
        $retryAfter = $this->browser->getResponse()->headers->get('Retry-After');
        self::assertIsString($retryAfter);
        self::assertGreaterThanOrEqual(1, (int) $retryAfter);
        // The limiter rounds the moment of the next free request up to a whole second
        self::assertLessThanOrEqual(61, (int) $retryAfter);

        // The live board shares the link's limit (venue-parts.md §2)
        $this->browser->request('GET', self::api($token, 'board'));
        self::assertRefused($this->browser, 429, 'rate_limited');

        // Another link is not held up
        $this->browser->request('GET', self::api(OnlineRoundsFixture::TOKEN_ANONYMOUS, 'state'));
        self::assertResponseIsSuccessful();
    }

    /**
     * A page whose heartbeats are refused for a minute counts as gone, and its guest is off air: neither a full hall behind
     * one address, nor a page in a loop there, nor the link's other requests may use up what the beats need
     */
    public function testAHeartbeatCountsByItsLinkAlone(): void
    {
        $token = $this->freshLink();
        $ip = '198.51.100.' . random_int(1, 254);
        $container = $this->browser->getContainer();
        $used = [];
        $useUp = static function (string $name, string $key) use ($container, &$used): void {
            $factory = $container->get('online_rate_limiter.' . $name);
            self::assertInstanceOf(RateLimiterFactoryInterface::class, $factory);
            $used[] = $limiter = $factory->create($key);
            $limiter->consume($limiter->consume(0)->getRemainingTokens());
        };
        $beat = function (string $link) use ($ip): void {
            $this->browser->request('POST', self::api($link, 'heartbeat'), server: ['REMOTE_ADDR' => $ip, 'CONTENT_TYPE' => 'application/json'], content: '{"deviceId":"phone-a"}');
        };

        try {
            $beat($token);
            self::assertResponseIsSuccessful();
            $useUp('online_participant_ip', $ip);
            $useUp('online_participant', $token);
            $this->browser->request('GET', self::api($token, 'state'), server: ['REMOTE_ADDR' => $ip]);
            self::assertRefused($this->browser, 429, 'rate_limited');

            $beat($token);
            self::assertResponseIsSuccessful();
            $beat(OnlineToken::generate());
            self::assertRefused($this->browser, 429, 'rate_limited');

            $useUp('online_heartbeat', $token);
            $beat($token);
            self::assertRefused($this->browser, 429, 'rate_limited');
        } finally {
            foreach ($used as $limiter) {
                $limiter->reset();
            }
        }
    }

    /**
     * Who is who (the live video's names) is read by every page when people arrive - a heartbeat must never pay for it
     */
    public function testThePeopleReadsAndTheHeartbeatsNeverUseUpEachOthersLimit(): void
    {
        $token = $this->freshLink();
        $ip = '198.51.100.' . random_int(1, 254);
        $container = $this->browser->getContainer();
        $used = [];
        $useUp = static function (string $name, string $key) use ($container, &$used): void {
            $factory = $container->get('online_rate_limiter.' . $name);
            self::assertInstanceOf(RateLimiterFactoryInterface::class, $factory);
            $limiter = $factory->create($key);
            $used[] = $limiter;
            $limiter->consume($limiter->consume(0)->getRemainingTokens());
        };
        $people = fn () => $this->browser->request('GET', self::api($token, 'people'), server: ['REMOTE_ADDR' => $ip]);

        try {
            foreach (['online_people' => $token, 'online_people_ip' => $ip] as $name => $key) {
                $useUp($name, $key);
                $people();
                self::assertRefused($this->browser, 429, 'rate_limited');
                self::assertGreaterThanOrEqual(1, (int) $this->browser->getResponse()->headers->get('Retry-After'));
                $this->browser->request('GET', self::api($token, 'state'), server: ['REMOTE_ADDR' => $ip]);
                self::assertResponseIsSuccessful();
                array_pop($used)->reset();
            }

            $useUp('online_participant', $token);
            $useUp('online_participant_ip', $ip);
            $people();
            self::assertResponseIsSuccessful();
        } finally {
            foreach ($used as $limiter) {
                $limiter->reset();
            }
        }
    }

    /**
     * One network asking for links again and again (guessing them, or a flood) is stopped before any link is read
     */
    public function testOneClientAskingTooOftenIsToldBeforeAnyLinkIsRead(): void
    {
        $ip = '198.51.100.' . random_int(1, 254);
        $limiter = $this->browser->getContainer()->get('online_rate_limiter.online_participant_ip');

        try {
            $limiter->create($ip)->consume($limiter->create($ip)->consume(0)->getLimit());

            $this->browser->request('GET', self::api(OnlineRoundsFixture::TOKEN_CONNECTED, 'state'), server: ['REMOTE_ADDR' => $ip]);
            self::assertRefused($this->browser, 429, 'rate_limited');

            self::postJson($this->browser, self::api('NoSuchLinkAnywhere2222', 'heartbeat'), ['deviceId' => 'phone-a']);
            // Another client is not held up
            self::assertResponseStatusCodeSame(404);
        } finally {
            $limiter->create($ip)->reset();
        }
    }

    /**
     * A link found unknown is answered without the database for a few seconds - on every endpoint
     */
    public function testAnUnknownLinkAskedForAgainCostsNoStatement(): void
    {
        $token = OnlineToken::generate();

        $this->browser->request('GET', self::api($token, 'state'));
        self::assertRefused($this->browser, 404, 'unknown_link');

        foreach (['state', 'board', 'GET messages', 'messages', 'heartbeat', 'events', 'media', 'video-token', 'studio-invites/' . self::UNKNOWN_INVITE] as $endpoint) {
            $this->startCountingQueries($this->browser);

            if ($endpoint === 'state' || $endpoint === 'board' || $endpoint === 'GET messages') {
                $this->browser->request('GET', self::api($token, str_replace('GET ', '', $endpoint)));
            } else {
                self::postJson($this->browser, self::api($token, $endpoint), ['deviceId' => 'phone-a', 'events' => [], 'room' => 'hall', 'answer' => 'join', 'id' => '0190a000-0000-7000-8000-00000000000a', 'kind' => 'problem']);
            }

            self::assertRefused($this->browser, 404, 'unknown_link');
            self::assertSame([], $this->executedSql($this->browser), $endpoint . ' of a link found unknown');
        }
    }

    /**
     * A new link of Nora Notoken (not entered) - its own rate limit, whatever ran before
     */
    private function freshLink(): string
    {
        $token = OnlineToken::generate();
        $entityManager = $this->browser->getContainer()->get(EntityManagerInterface::class);
        $participant = $entityManager->find(CompetitionParticipant::class, OnlineRoundsFixture::PARTICIPANT_WITHOUT_TOKEN);
        self::assertNotNull($participant);
        $participant->assignOnlineToken($token, TestClock::now());
        $entityManager->flush();

        return $token;
    }
}
