<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Services\Push;

use Monolog\Handler\TestHandler;
use Monolog\Logger;
use Monolog\LogRecord;
use PHPUnit\Framework\TestCase;
use Psr\Clock\ClockInterface;
use Sentry\Breadcrumb;
use Sentry\Event;
use Sentry\ExceptionDataBag;
use SpeedPuzzling\Web\Message\RegisterLiveCardToken;
use SpeedPuzzling\Web\Message\RegisterPushDevice;
use SpeedPuzzling\Web\Message\RemoveLiveCardToken;
use SpeedPuzzling\Web\Message\RemovePushDevice;
use SpeedPuzzling\Web\Services\Push\ApnsClient;
use SpeedPuzzling\Web\Services\Push\FcmClient;
use SpeedPuzzling\Web\Services\Push\PushDeliveryResult;
use SpeedPuzzling\Web\Services\Sentry\AuthorizationHeaderSentryScrubber;
use SpeedPuzzling\Web\Services\Sentry\GenericObjectSerializer;
use SpeedPuzzling\Web\Services\Sentry\PushTokenSentryScrubber;
use SpeedPuzzling\Web\Tests\TestClock;
use SpeedPuzzling\Web\Tests\TestDouble\PushHttpMock;
use SpeedPuzzling\Web\Value\LiveCard;
use SpeedPuzzling\Web\Value\LiveCardDelivery;
use SpeedPuzzling\Web\Value\LiveCardEvent;
use SpeedPuzzling\Web\Value\LiveCardPush;
use SpeedPuzzling\Web\Value\LiveCardSide;
use SpeedPuzzling\Web\Value\LiveCardTokenCall;
use SpeedPuzzling\Web\Value\PushCategory;
use SpeedPuzzling\Web\Value\PushEnvironment;
use SpeedPuzzling\Web\Value\PushMessage;
use SpeedPuzzling\Web\Value\PushPlatform;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\HttpClient\HttpClient;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Symfony\Contracts\HttpClient\ResponseInterface;
use Symfony\Component\HttpClient\DecoratorTrait;
use Symfony\Component\Process\Process;

/**
 * A phone's push token never reaches a log record or a Sentry event (docs/features/mobile-apps/push-notifications.md).
 * The clients talk to a real HTTP server (`php -S`, tests/fixtures/push-provider-server.php) through a real Symfony
 * HttpClient, with a real Monolog logger - the path a production push takes. The first test shows the test can see a
 * leak: a client with the framework's logger does log the token.
 */
final class PushTokensNeverLoggedTest extends TestCase
{
    private const string APNS_TOKEN = 'a1b2c3d4e5f60718293a4b5c6d7e8f90a1b2c3d4e5f60718293a4b5c6d7e8f9011223344556677889900aabbccddeeff';
    private const string FCM_TOKEN = 'dXyZ1234AbCd:APA91bHunTesTTokenForTheLogTestAbcdefghijklmnopqrstuvwxyz0123456789_-ABCDEFGHIJ';

    // A lock screen card's token: longer than a phone's, Apple names no length
    private const string CARD_TOKEN = '80a1b2c3d4e5f60718293a4b5c6d7e8f90a1b2c3d4e5f60718293a4b5c6d7e8f9080a1b2c3d4e5f60718293a4b5c6d7e8f90a1b2c3d4e5f60718293a4b5c6d7e8f9080a1b2c3d4e5f60718293a4b5c6d7e8f90a1b2c3d4e5f60718293a4b5c6d7e8f9011';
    private const string SECRET = '5e4d3c2b1a5e4d3c2b1a5e4d3c2b1a5e4d3c2b1a5e4d3c2b1a5e4d3c2b1a5e4d';

    private static null|Process $server = null;
    private static string $baseUrl = '';

    public static function setUpBeforeClass(): void
    {
        $port = self::freePort();
        self::$server = new Process([PHP_BINARY, '-S', '127.0.0.1:' . $port, __DIR__ . '/../../fixtures/push-provider-server.php']);
        self::$server->start();
        self::$baseUrl = 'http://127.0.0.1:' . $port;

        for ($i = 0; $i < 50; $i++) {
            $socket = @fsockopen('127.0.0.1', $port);

            if ($socket !== false) {
                fclose($socket);

                return;
            }

            usleep(100_000);
        }

        self::fail('The fake push provider did not start');
    }

    public static function tearDownAfterClass(): void
    {
        self::$server?->stop();
    }

    public function testAClientWithTheFrameworkLoggerWouldLogTheToken(): void
    {
        $handler = new TestHandler();
        $client = HttpClient::create();
        self::assertInstanceOf(\Psr\Log\LoggerAwareInterface::class, $client);
        $client->setLogger(new Logger('http_client', [$handler]));

        $result = $this->apns($client, new Logger('app', [new TestHandler()]))->send(self::APNS_TOKEN, PushEnvironment::Sandbox, self::message(), TestClock::now()->modify('+1 hour'), 'device-1');

        self::assertSame(PushDeliveryResult::DeadToken, $result);
        self::assertStringContainsString(self::APNS_TOKEN, self::everything($handler), 'the leak this test guards against is not visible here');
    }

    public function testApnsAsWiredLogsNoToken(): void
    {
        $handler = new TestHandler();
        $logger = new Logger('app', [$handler]);

        $result = $this->apns(self::productionClient(), $logger)->send(self::APNS_TOKEN, PushEnvironment::Sandbox, self::message(), TestClock::now()->modify('+1 hour'), 'device-1');

        self::assertSame(PushDeliveryResult::DeadToken, $result);
        self::assertNotSame([], $handler->getRecords(), 'a dead token is logged (without the token)');
        self::assertStringNotContainsString(self::APNS_TOKEN, self::everything($handler));
    }

    public function testATransportFailureLogsNoToken(): void
    {
        $handler = new TestHandler();
        // Nothing listens there: the exception message carries the URL, which ends in the token
        $client = new ApnsClient(self::productionClient(), PushHttpMock::credentials(), new ArrayAdapter(), self::clock(), new Logger('app', [$handler]), 'http://127.0.0.1:' . self::freePort(), 'http://127.0.0.1:' . self::freePort());

        $result = $client->send(self::APNS_TOKEN, PushEnvironment::Production, self::message(), TestClock::now()->modify('+1 hour'), 'device-1');

        self::assertSame(PushDeliveryResult::Transient, $result);
        self::assertNotSame([], $handler->getRecords());
        self::assertStringNotContainsString(self::APNS_TOKEN, self::everything($handler));
    }

    public function testTheLockScreenCardsLogNoTokenEither(): void
    {
        $handler = new TestHandler();
        $logger = new Logger('app', [$handler]);
        $push = new LiveCardPush(LiveCardEvent::Update, new LiveCard('stopwatch-1', LiveCard::STOPWATCH, 2, 'Stopwatch', LiveCardSide::countingUp('Running', 0), null, null, null, 'Open', 'open', '/en/stopwatch/1', 'Stopwatch', 'Running', null));
        $until = TestClock::now()->modify('+1 hour');

        self::assertSame(PushDeliveryResult::DeadToken, $this->apns(self::productionClient(), $logger)->sendLiveCard(self::CARD_TOKEN, PushEnvironment::Sandbox, $push, $until, 'token-1'));

        $unreachable = 'http://127.0.0.1:' . self::freePort();
        $client = new ApnsClient(self::productionClient(), PushHttpMock::credentials(), new ArrayAdapter(), self::clock(), $logger, $unreachable, $unreachable);
        self::assertSame(PushDeliveryResult::Transient, $client->sendLiveCard(self::CARD_TOKEN, PushEnvironment::Production, $push, $until, 'token-1'));

        $fcm = new FcmClient(self::productionClient(), PushHttpMock::credentials(), new ArrayAdapter(), self::clock(), $logger, self::$baseUrl, self::$baseUrl . '/token');
        self::assertSame(PushDeliveryResult::DeadToken, $fcm->sendLiveCard(self::FCM_TOKEN, $push, $until, 'device-2'));

        // Many at once, as for a round
        $many = ['token-1' => new LiveCardDelivery(self::CARD_TOKEN, PushEnvironment::Production, $push)];
        $devices = ['device-2' => new LiveCardDelivery(self::FCM_TOKEN, PushEnvironment::Production, $push)];
        self::assertSame(['token-1' => PushDeliveryResult::DeadToken], $this->apns(self::productionClient(), $logger)->sendLiveCards($many, $until));
        self::assertSame(['token-1' => PushDeliveryResult::Transient], $client->sendLiveCards($many, $until));
        self::assertSame(['device-2' => PushDeliveryResult::DeadToken], $fcm->sendLiveCards($devices, $until));

        self::assertGreaterThanOrEqual(6, count($handler->getRecords()));
        self::assertStringNotContainsString(self::CARD_TOKEN, self::everything($handler));
        self::assertStringNotContainsString(self::FCM_TOKEN, self::everything($handler));
    }

    public function testTheTokenAndTheSecretOfACardReachNoEvent(): void
    {
        $serializer = new GenericObjectSerializer();
        $call = LiveCardTokenCall::fromJson((string) json_encode(['installationId' => 'install-0001', 'environment' => 'sandbox', 'cardId' => null, 'token' => self::CARD_TOKEN]));
        self::assertNotNull($call);
        $hash = hash('sha256', self::SECRET);
        $serialized = (string) json_encode([
            $serializer(new RegisterLiveCardToken('p', 'install-0001', PushEnvironment::Sandbox, null, self::CARD_TOKEN, $hash)),
            $serializer(new RemoveLiveCardToken('t', self::CARD_TOKEN)),
            $serializer($call),
        ]);

        $event = Event::createEvent();
        // The app's own call, the secret in its header; and the body of either address
        $event->setRequest([
            'url' => 'https://myspeedpuzzling.com/native/live-card/token',
            'method' => 'POST',
            'headers' => ['Authorization' => ['Bearer ' . self::SECRET]],
            'data' => ['installationId' => 'install-0001', 'cardId' => null, 'token' => 'short', 'environment' => 'sandbox'],
        ]);
        $event->setExceptions([new ExceptionDataBag(new \RuntimeException('An exception occurred while executing a query: ... with params ["' . self::CARD_TOKEN . '", "' . $hash . '"]'))]);
        $scrubbed = new PushTokenSentryScrubber()->scrub(new AuthorizationHeaderSentryScrubber()->scrub($event));
        $everything = $serialized . json_encode([$scrubbed->getRequest(), array_map(static fn (ExceptionDataBag $bag): string => $bag->getValue(), $scrubbed->getExceptions())], JSON_UNESCAPED_SLASHES);

        foreach ([self::CARD_TOKEN, self::SECRET, $hash, '"short"'] as $secret) {
            self::assertStringNotContainsString($secret, $everything);
        }
        self::assertStringContainsString('install-0001', $everything);
    }

    public function testFcmAsWiredLogsNoToken(): void
    {
        $handler = new TestHandler();
        $client = new FcmClient(self::productionClient(), PushHttpMock::credentials(), new ArrayAdapter(), self::clock(), new Logger('app', [$handler]), self::$baseUrl, self::$baseUrl . '/token');
        $result = $client->send(self::FCM_TOKEN, self::message(), TestClock::now()->modify('+1 hour'), 'device-2');

        self::assertSame(PushDeliveryResult::DeadToken, $result);
        self::assertNotSame([], $handler->getRecords());
        self::assertStringNotContainsString(self::FCM_TOKEN, self::everything($handler));
    }

    public function testMessagesCarryingATokenAreSerializedWithoutIt(): void
    {
        $serializer = new GenericObjectSerializer();

        $register = (string) json_encode($serializer(new RegisterPushDevice('p', 'i', PushPlatform::Ios, self::APNS_TOKEN, PushEnvironment::Sandbox, '1.1.0')));
        $remove = (string) json_encode($serializer(new RemovePushDevice('d', self::FCM_TOKEN)));

        self::assertStringNotContainsString(self::APNS_TOKEN, $register);
        self::assertStringNotContainsString(self::FCM_TOKEN, $remove);
    }

    public function testSentryEventsAndBreadcrumbsLoseTheToken(): void
    {
        $event = Event::createEvent();
        $event->setRequest([
            'url' => 'https://myspeedpuzzling.com/native/push/register',
            'method' => 'POST',
            'data' => ['installationId' => 'abc-123', 'token' => self::APNS_TOKEN, 'environment' => 'sandbox'],
        ]);
        $event->setExceptions([new ExceptionDataBag(new \RuntimeException('An exception occurred while executing a query: ... with params ["' . self::FCM_TOKEN . '"]'))]);
        $event->setMessage('Push to %s failed', [self::APNS_TOKEN]);
        $event->setBreadcrumb([
            new Breadcrumb(Breadcrumb::LEVEL_INFO, Breadcrumb::TYPE_HTTP, 'http_client', 'Request: "POST https://api.push.apple.com/3/device/' . self::APNS_TOKEN . '"', ['url' => 'https://api.push.apple.com/3/device/' . self::APNS_TOKEN]),
        ]);

        $scrubbed = (new PushTokenSentryScrubber())->scrub($event);
        $everything = (string) json_encode([
            $scrubbed->getRequest(),
            array_map(static fn (ExceptionDataBag $bag): string => $bag->getValue(), $scrubbed->getExceptions()),
            $scrubbed->getMessage(),
            $scrubbed->getMessageParams(),
            array_map(static fn (Breadcrumb $crumb): array => [$crumb->getMessage(), $crumb->getMetadata()], $scrubbed->getBreadcrumbs()),
        ], JSON_UNESCAPED_SLASHES);

        self::assertStringNotContainsString(self::APNS_TOKEN, $everything);
        self::assertStringNotContainsString(self::FCM_TOKEN, $everything);
        // What helps to debug stays
        self::assertStringContainsString('abc-123', $everything);
        self::assertStringContainsString('/3/device/' . PushTokenSentryScrubber::WITHHELD, $everything);

        $breadcrumb = PushTokenSentryScrubber::scrubBreadcrumb(new Breadcrumb(Breadcrumb::LEVEL_INFO, Breadcrumb::TYPE_DEFAULT, 'http_client', 'Response: "410 https://api.sandbox.push.apple.com/3/device/' . self::APNS_TOKEN . '"'));
        self::assertStringNotContainsString(self::APNS_TOKEN, (string) $breadcrumb->getMessage());
    }

    /**
     * The client the container builds for APNs and FCM (config/services.php `push.http_client`)
     */
    private static function productionClient(): HttpClientInterface
    {
        return HttpClient::create(['max_duration' => 20]);
    }

    private function apns(HttpClientInterface $client, Logger $logger): ApnsClient
    {
        return new ApnsClient(self::overPlainHttp($client), PushHttpMock::credentials(), new ArrayAdapter(), self::clock(), $logger, self::$baseUrl, self::$baseUrl);
    }

    /**
     * The APNs client asks for HTTP/2 (APNs speaks nothing else). Over https that is negotiated, but since Symfony 8.2
     * `http_version: 2.0` on an http:// URL means HTTP/2 with prior knowledge, which `php -S` cannot answer - the fake
     * provider is reached over HTTP/1.1; everything else stays the production path (client, logger, scrubbing).
     */
    private static function overPlainHttp(HttpClientInterface $client): HttpClientInterface
    {
        return new class ($client) implements HttpClientInterface {
            use DecoratorTrait;

            /**
             * @param array<string, mixed> $options
             */
            public function request(string $method, string $url, array $options = []): ResponseInterface
            {
                unset($options['http_version']);

                return $this->client->request($method, $url, $options);
            }
        };
    }

    private static function message(): PushMessage
    {
        return new PushMessage(PushCategory::Messages, 'Messages', 'Hi', '/en/notifications', 'thread-1');
    }

    private static function clock(): ClockInterface
    {
        return new class implements ClockInterface {
            public function now(): \DateTimeImmutable
            {
                return TestClock::now();
            }
        };
    }

    private static function everything(TestHandler $handler): string
    {
        return implode("\n", array_map(
            static fn (LogRecord $record): string => $record->message . ' ' . json_encode($record->context, JSON_UNESCAPED_SLASHES | JSON_PARTIAL_OUTPUT_ON_ERROR) . ' ' . json_encode($record->extra, JSON_UNESCAPED_SLASHES | JSON_PARTIAL_OUTPUT_ON_ERROR),
            $handler->getRecords(),
        ));
    }

    private static function freePort(): int
    {
        $socket = stream_socket_server('tcp://127.0.0.1:0');
        self::assertNotFalse($socket);
        $name = (string) stream_socket_get_name($socket, false);
        fclose($socket);

        return (int) substr($name, (int) strrpos($name, ':') + 1);
    }
}
