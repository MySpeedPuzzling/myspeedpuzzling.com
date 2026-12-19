<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Services\Storage;

use AsyncAws\Core\Configuration;
use AsyncAws\S3\S3Client;
use League\Flysystem\AsyncAwsS3\AsyncAwsS3Adapter;
use League\Flysystem\Config;
use League\Flysystem\FilesystemAdapter;
use League\Flysystem\FilesystemException;
use League\Flysystem\UnableToReadFile;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Sentry\SentryBundle\Sentry;
use SpeedPuzzling\Web\Services\Storage\FailoverS3Adapter;
use SpeedPuzzling\Web\Services\Storage\ObjectStorageFailure;
use SpeedPuzzling\Web\Services\Storage\ObjectStorageHttpClientFactory;
use SpeedPuzzling\Web\Services\Storage\ObjectStoragePatience;
use SpeedPuzzling\Web\Services\Storage\ObjectStorageTracing;
use SpeedPuzzling\Web\Services\Storage\UploadSpool;
use SpeedPuzzling\Web\Services\UploadFailureCollector;
use SpeedPuzzling\Web\Tests\TestClock;
use SpeedPuzzling\Web\Tests\TestDouble\ClockedInMemoryFilesystemAdapter;
use SpeedPuzzling\Web\Tests\TestDouble\InMemoryLogger;
use SpeedPuzzling\Web\Tests\TestDouble\TracedSentry;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\HttpClient\Exception\TransportException;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;

/**
 * Object storage that times out, breaks off and answers 503, seen through the real S3 adapter and retrying client
 * (docs/features/photo-uploads/README.md §4.3). Time is a MockClock the fake storage moves: nothing here waits.
 */
final class ObjectStorageFailuresTest extends TestCase
{
    private const string PHOTO = 'the whole photo';

    private MockClock $clock;
    private RequestStack $requestStack;
    private ObjectStoragePatience $patience;
    private UploadSpool $spool;

    /** @var list<array{string, mixed}> what reached the storage: method + path, idle timeout */
    private array $asked = [];

    private float $idleTimeout = 0.0;

    protected function tearDown(): void
    {
        TracedSentry::endAll();
        parent::tearDown();
    }

    protected function setUp(): void
    {
        $this->clock = new MockClock(TestClock::now());
        $this->requestStack = new RequestStack();
        $this->patience = new ObjectStoragePatience($this->requestStack, $this->clock);
        $this->spool = new UploadSpool(new ClockedInMemoryFilesystemAdapter($this->clock), $this->clock, new InMemoryLogger());
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function failingOperations(): iterable
    {
        $failures = ['never answers', '503', 'stalls halfway', 'breaks off halfway'];

        foreach ($failures as $failure) {
            foreach (['read', 'readStream', 'mimeType', 'lastModified', 'fileSize', 'visibility', 'setVisibility', 'directoryExists', 'deleteDirectory', 'createDirectory', 'listContents', 'copy', 'move'] as $operation) {
                // Only an answer with a body can stop halfway
                if (str_contains($failure, 'halfway') && in_array($operation, ['read', 'readStream', 'directoryExists', 'listContents'], true) === false) {
                    continue;
                }

                yield $operation . ': ' . $failure => [$operation, $failure];
            }
        }
    }

    #[DataProvider('failingOperations')]
    public function testEveryFailureIsAFilesystemExceptionWithItsCause(string $operation, string $failure): void
    {
        $adapter = $this->adapter(fn (): MockResponse => self::failing($failure));

        try {
            match ($operation) {
                'read' => $adapter->read('a.jpg'),
                'readStream' => $adapter->readStream('a.jpg'),
                'mimeType' => $adapter->mimeType('a.jpg'),
                'lastModified' => $adapter->lastModified('a.jpg'),
                'fileSize' => $adapter->fileSize('a.jpg'),
                'visibility' => $adapter->visibility('a.jpg'),
                'setVisibility' => $adapter->setVisibility('a.jpg', 'private'),
                'directoryExists' => $adapter->directoryExists('a'),
                'deleteDirectory' => $adapter->deleteDirectory('a'),
                'createDirectory' => $adapter->createDirectory('a', new Config()),
                'listContents' => iterator_to_array($adapter->listContents('a', true)),
                'copy' => $adapter->copy('a.jpg', 'b.jpg', new Config()),
                default => $adapter->move('a.jpg', 'b.jpg', new Config()),
            };
            self::fail('The storage failed');
        } catch (FilesystemException $exception) {
            self::assertNotNull($exception->getPrevious());
            self::assertTrue(ObjectStorageFailure::isOutage($exception));
        }
    }

    public function testExistsWritesAndDeletesAreAnsweredWithoutTheStorage(): void
    {
        $adapter = $this->adapter(static fn (): MockResponse => self::failing('never answers'));

        self::assertFalse($adapter->fileExists('a.jpg'));
        $adapter->write('a.jpg', self::PHOTO, new Config());
        self::assertTrue($adapter->fileExists('a.jpg'));
        self::assertSame(self::PHOTO, $adapter->read('a.jpg'));
        $adapter->delete('a.jpg');
        self::assertFalse($adapter->fileExists('a.jpg'));
    }

    public function testAMissingObjectIsNoOutage(): void
    {
        $adapter = $this->adapter(static fn (): MockResponse => self::answer('<Error><Code>NoSuchKey</Code></Error>', ['http_code' => 404]));

        try {
            $adapter->read('gone.jpg');
            self::fail('There is no such object');
        } catch (UnableToReadFile $exception) {
            self::assertFalse(ObjectStorageFailure::isOutage($exception));
        }

        self::assertCount(1, $this->asked, 'An answer is not asked for twice');
    }

    public function testABugIsNotDisguisedAsAStorageFailure(): void
    {
        foreach ([new \TypeError('a bug'), new \LogicException('a bug')] as $bug) {
            $inner = $this->createStub(FilesystemAdapter::class);
            $inner->method('read')->willThrowException($bug);

            try {
                $this->failover($inner)->read('a.jpg');
                self::fail('The bug must be seen');
            } catch (\TypeError | \LogicException $thrown) {
                self::assertSame($bug, $thrown);
            }
        }
    }

    /**
     * Sentry WEB-JK: the first answer stops halfway with other bytes than the second one - the caller gets the second
     * one's, whole, and the trace says that it took two attempts
     */
    #[DataProvider('halfway')]
    public function testABodyThatStopsHalfwayIsReadAgainFromTheStart(string $failure): void
    {
        $sentry = new TracedSentry();

        foreach (['read', 'readStream'] as $operation) {
            $answers = [self::failing($failure), self::answer(str_split(self::PHOTO, 4))];
            $adapter = $this->adapter(static function () use (&$answers): MockResponse {
                return array_shift($answers) ?? throw new \LogicException('Asked too often');
            }, $sentry);

            $contents = $operation === 'read' ? $adapter->read('a.jpg') : stream_get_contents($adapter->readStream('a.jpg'));
            self::assertSame(self::PHOTO, $contents);
        }

        foreach ($sentry->finishedSpans() as $span) {
            self::assertSame(
                ['ok', 2, strlen(self::PHOTO), null],
                [$span->getData('storage.outcome'), $span->getData('storage.attempts'), $span->getData('storage.bytes'), $span->getData('storage.error')],
            );
        }
    }

    #[DataProvider('halfway')]
    public function testABodyThatStopsHalfwayTwiceFailsAfterOneRetry(string $failure): void
    {
        $sentry = new TracedSentry();
        $adapter = $this->adapter(static fn (): MockResponse => self::failing($failure), $sentry);

        try {
            $adapter->readStream('a.jpg');
            self::fail('No part of a photo is handed over');
        } catch (UnableToReadFile) {
        }

        self::assertCount(2, $this->asked);
        [$span] = $sentry->finishedSpans();
        self::assertSame(['failed', 2], [$span->getData('storage.outcome'), $span->getData('storage.attempts')]);
        self::assertContains($span->getData('storage.error'), ['TransportException', 'TimeoutException'], 'What broke, not what it was turned into');
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function halfway(): iterable
    {
        yield 'stalls' => ['stalls halfway'];
        yield 'breaks off' => ['breaks off halfway'];
    }

    public function testOneStuckObjectCostsTheRequestNoHealthyOne(): void
    {
        $this->requestStack->push(new Request());
        $adapter = $this->adapter($this->timingOut('stuck'));

        self::assertNull($this->tryToRead($adapter, 'stuck.jpg'));
        self::assertSame(6.0, $this->waited());

        foreach (range(1, 50) as $photo) {
            self::assertSame(self::PHOTO, $this->tryToRead($adapter, $photo . '.jpg'));
        }

        // The stuck one once more: one short look, no second one
        self::assertNull($this->tryToRead($adapter, 'stuck.jpg'));
        self::assertSame(7.5, $this->waited());
        self::assertSame(self::PHOTO, $this->tryToRead($adapter, 'another.jpg'));
    }

    public function testAnOutageCostsTheRequestABoundedTimeInAll(): void
    {
        $this->requestStack->push(new Request());
        $adapter = $this->adapter($this->timingOut(''));

        foreach (range(1, 20) as $photo) {
            self::assertNull($this->tryToRead($adapter, $photo . '.jpg'));
        }

        self::assertSame(ObjectStoragePatience::TOTAL_SECONDS, $this->waited());
        $asked = count($this->asked);

        // Nothing is lost for it: writes and deletes wait in the spool, unasked
        $adapter->write('new.jpg', self::PHOTO, new Config());
        $adapter->delete('old.jpg');
        self::assertSame(self::PHOTO, $adapter->read('new.jpg'));
        self::assertCount(2, $this->spool->pendingOperations());
        self::assertCount($asked, $this->asked);
        self::assertSame(ObjectStoragePatience::TOTAL_SECONDS, $this->waited());
    }

    /**
     * A copy falls back to reading and writing - operations inside an operation, counted once
     */
    public function testACopyCountsOnce(): void
    {
        $this->requestStack->push(new Request());
        $adapter = $this->adapter($this->timingOut(''));

        try {
            $adapter->copy('a.jpg', 'b.jpg', new Config());
            self::fail('Nothing to copy');
        } catch (FilesystemException) {
        }

        // Two attempts to copy, a short one to read
        self::assertSame(7.5, $this->waited());
        $this->tryToRead($adapter, 'c.jpg');
        self::assertSame(9.0, $this->waited());
    }

    public function testTheNextRequestStartsWithFullPatience(): void
    {
        $this->requestStack->push(new Request());
        $adapter = $this->adapter($this->timingOut(''));

        foreach (range(1, 10) as $photo) {
            $this->tryToRead($adapter, $photo . '.jpg');
        }

        $this->patience->reset();
        $this->asked = [];
        $this->tryToRead($adapter, 'a.jpg');

        self::assertSame([['GET /bucket/a.jpg', 3.0], ['GET /bucket/a.jpg', 3.0]], $this->asked);
    }

    public function testWithoutARequestNothingIsCutShort(): void
    {
        $adapter = $this->adapter($this->timingOut(''));

        foreach (range(1, 10) as $photo) {
            $this->tryToRead($adapter, $photo . '.jpg');
        }

        self::assertCount(20, $this->asked, 'A consumer, a cron: every photo gets both attempts');
        self::assertSame([3.0], $this->idleTimeouts());
    }

    public function testSlowButHealthyOperationsCostNothing(): void
    {
        $this->requestStack->push(new Request());
        $adapter = $this->adapter(function (): MockResponse {
            $this->clock->sleep(2);

            return self::answer(self::PHOTO);
        });

        foreach (range(1, 12) as $photo) {
            self::assertSame(self::PHOTO, $this->tryToRead($adapter, $photo . '.jpg'));
        }

        self::assertSame([3.0], $this->idleTimeouts());
    }

    /**
     * @param \Closure(string): MockResponse $storage
     */
    private function adapter(\Closure $storage, null|TracedSentry $sentry = null): FailoverS3Adapter
    {
        $transport = new MockHttpClient(function (string $method, string $url, array $options) use ($storage): MockResponse {
            $path = (string) parse_url($url, \PHP_URL_PATH);
            $this->asked[] = [$method . ' ' . $path, $options['timeout']];
            $this->idleTimeout = is_float($options['timeout']) ? $options['timeout'] : 0.0;

            return $storage($path);
        });

        return $this->failover(new AsyncAwsS3Adapter(new S3Client(
            Configuration::create([
                Configuration::OPTION_REGION => 'fsn1',
                Configuration::OPTION_ENDPOINT => 'https://object-storage.test',
                Configuration::OPTION_ACCESS_KEY_ID => 'key',
                Configuration::OPTION_SECRET_ACCESS_KEY => 'secret',
                Configuration::OPTION_PATH_STYLE_ENDPOINT => 'true',
            ]),
            httpClient: ObjectStorageHttpClientFactory::create(new NullLogger(), $transport, $sentry?->sentry, $this->patience),
        ), 'bucket'), $sentry);
    }

    private function failover(FilesystemAdapter $inner, null|TracedSentry $sentry = null): FailoverS3Adapter
    {
        return new FailoverS3Adapter(
            $inner,
            $this->spool,
            new UploadFailureCollector(),
            new NullLogger(),
            new ObjectStorageTracing($sentry->sentry ?? new Sentry()),
            $this->patience,
        );
    }

    /**
     * A storage that lets every request for such a path run into its idle timeout
     *
     * @return \Closure(string): MockResponse
     */
    private function timingOut(string $pathPart): \Closure
    {
        return function (string $path) use ($pathPart): MockResponse {
            if (str_contains($path, $pathPart) === false) {
                return self::answer(self::PHOTO);
            }

            $this->clock->sleep($this->idleTimeout);

            return self::failing('never answers');
        };
    }

    private function tryToRead(FailoverS3Adapter $adapter, string $path): null|string
    {
        try {
            return $adapter->read($path);
        } catch (UnableToReadFile) {
            return null;
        }
    }

    /**
     * @return list<mixed> of every request that reached the storage, each value once
     */
    private function idleTimeouts(): array
    {
        $timeouts = [];

        foreach ($this->asked as [, $timeout]) {
            if (in_array($timeout, $timeouts, true) === false) {
                $timeouts[] = $timeout;
            }
        }

        return $timeouts;
    }

    private function waited(): float
    {
        return round((float) $this->clock->now()->format('U.u') - (float) TestClock::now()->format('U.u'), 3);
    }

    private static function failing(string $failure): MockResponse
    {
        return match ($failure) {
            'never answers' => self::answer('', ['error' => 'Idle timeout reached']),
            '503' => self::answer('<Error><Code>ServiceUnavailable</Code></Error>', ['http_code' => 503]),
            // An empty chunk is MockResponse's idle timeout
            'stalls halfway' => self::answer(['HALF', '']),
            'breaks off halfway' => self::answer(['HALF', new TransportException('Transfer closed with 11 bytes remaining to read')]),
            default => throw new \LogicException($failure),
        };
    }

    /**
     * @param string|iterable<string|TransportException> $body
     * @param array<string, mixed> $info
     */
    private static function answer(string|iterable $body, array $info = []): MockResponse
    {
        // The pause before a retry takes no time here
        return new MockResponse($body, $info + ['pause_handler' => static function (): void {
        }]);
    }
}
