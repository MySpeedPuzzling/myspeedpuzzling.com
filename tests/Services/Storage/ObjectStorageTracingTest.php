<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Services\Storage;

use AsyncAws\Core\Configuration;
use AsyncAws\S3\S3Client;
use League\Flysystem\AsyncAwsS3\AsyncAwsS3Adapter;
use League\Flysystem\Config;
use League\Flysystem\FilesystemAdapter;
use League\Flysystem\UnableToReadFile;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Sentry\Breadcrumb;
use Sentry\SentryBundle\Sentry;
use Sentry\Tracing\Span;
use SpeedPuzzling\Web\Services\Storage\FailoverS3Adapter;
use SpeedPuzzling\Web\Services\Storage\ObjectStorageHttpClientFactory;
use SpeedPuzzling\Web\Services\Storage\ObjectStoragePatience;
use SpeedPuzzling\Web\Services\Storage\ObjectStorageTracing;
use SpeedPuzzling\Web\Services\Storage\UploadSpool;
use SpeedPuzzling\Web\Services\UploadFailureCollector;
use SpeedPuzzling\Web\Tests\TestClock;
use SpeedPuzzling\Web\Tests\TestDouble\ClockedInMemoryFilesystemAdapter;
use SpeedPuzzling\Web\Tests\TestDouble\InMemoryLogger;
use SpeedPuzzling\Web\Tests\TestDouble\ToggleableFailingFilesystemAdapter;
use SpeedPuzzling\Web\Tests\TestDouble\TracedSentry;
use SpeedPuzzling\Web\Value\ObjectStorageOperation;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\HttpFoundation\RequestStack;

/**
 * Every operation on the object storage is a span that says how it ended - and the operation never notices
 * (docs/features/tracing.md)
 */
final class ObjectStorageTracingTest extends TestCase
{
    private const string PLAYER_ID = '018d0000-0000-0000-0000-000000000001';
    private const string PATH = 'players/' . self::PLAYER_ID . '/photo.jpg';

    private TracedSentry $sentry;
    private ToggleableFailingFilesystemAdapter $s3;
    private UploadSpool $spool;

    protected function tearDown(): void
    {
        TracedSentry::endAll();
        parent::tearDown();
    }

    protected function setUp(): void
    {
        $clock = new MockClock(TestClock::now());
        $this->sentry = new TracedSentry();
        $this->s3 = new ToggleableFailingFilesystemAdapter($clock);
        $this->spool = new UploadSpool(new ClockedInMemoryFilesystemAdapter($clock), $clock, new InMemoryLogger());
    }

    public function testSuccess(): void
    {
        $adapter = $this->adapter($this->s3);
        $adapter->write(self::PATH, 'image bytes', new Config());
        self::assertSame('image bytes', $adapter->read(self::PATH));
        self::assertSame('image bytes', stream_get_contents($adapter->readStream(self::PATH)));
        self::assertTrue($adapter->fileExists(self::PATH));
        self::assertFalse($adapter->fileExists('avatars/nobody.jpg'));

        self::assertSame([
            ['write', 'players', 'ok', 11, null],
            ['read', 'players', 'ok', 11, null],
            ['read_stream', 'players', 'ok', 11, null],
            ['exists', 'players', 'ok', null, null],
            ['exists', 'avatars', 'ok', null, null],
        ], $this->recorded());
    }

    public function testOutageWithTheSpoolStandingIn(): void
    {
        $adapter = $this->adapter($this->s3);
        $this->s3->setFailing(true);

        $adapter->writeStream(self::PATH, self::stream('image bytes'), new Config());
        self::assertSame('image bytes', $adapter->read(self::PATH));
        self::assertSame('image bytes', stream_get_contents($adapter->readStream(self::PATH)));
        self::assertTrue($adapter->fileExists(self::PATH));
        self::assertSame(11, $adapter->fileSize(self::PATH)->fileSize());
        $adapter->delete(self::PATH);

        self::assertSame(
            ['spooled', 'served_from_spool', 'served_from_spool', 'served_from_spool', 'served_from_spool', 'spooled'],
            array_column($this->recorded(), 2),
        );
        self::assertNotContains(null, array_column($this->recorded(), 4), 'The storage failed every time, and the span says with what');

        foreach ($this->sentry->finishedSpans() as $span) {
            self::assertSame('internal_error', (string) $span->getStatus());
        }
    }

    public function testFailureReachesTheCallerAsTheStorageThrewIt(): void
    {
        $adapter = $this->adapter($this->s3);
        $this->s3->setFailing(true);

        try {
            $adapter->read(self::PATH);
            self::fail('Expected UnableToReadFile');
        } catch (UnableToReadFile) {
        }

        self::assertFalse($adapter->fileExists(self::PATH));

        self::assertSame([
            ['read', 'players', 'failed', null, 'TransportException'],
            ['exists', 'players', 'failed', null, 'RuntimeException'],
        ], $this->recorded());
    }

    /**
     * Object keys hold player ids, and the pictures in the root of the bucket the names of puzzles that may be secret
     */
    public function testNothingOfThePathOrTheErrorMessageIsSent(): void
    {
        $adapter = $this->adapter($this->s3);
        $this->s3->setFailing(true);
        $adapter->write('a-secret-puzzle-500.jpg', 'x', new Config());
        $adapter->write('somebodys-name/photo.jpg', 'x', new Config());
        $adapter->write(self::PATH, 'x', new Config());

        self::assertSame(['root', 'other', 'players'], array_column($this->recorded(), 1));

        $sent = $this->sentry->serialized();

        foreach (['secret', 'somebodys', self::PLAYER_ID, 'photo.jpg', 'Simulated'] as $withheld) {
            self::assertStringNotContainsString($withheld, $sent);
        }
    }

    /**
     * The real S3 adapter and retrying client: the second attempt and the body arrive inside the span
     */
    public function testRetriesAreCountedAndAStreamIsReadInsideTheSpan(): void
    {
        /** @var \ArrayObject<int, string> $bodyRead */
        $bodyRead = new \ArrayObject();
        $answer = new MockResponse((static function () use ($bodyRead): \Generator {
            yield 'image ';
            $bodyRead[] = 'to the last chunk';
            yield 'bytes';
        })(), ['http_code' => 200]);

        $adapter = $this->adapter($this->realAdapter([new MockResponse('', ['error' => 'Idle timeout reached']), $answer]));
        $stream = $adapter->readStream(self::PATH);

        self::assertCount(1, $bodyRead, 'The whole body was read before the stream was handed over');
        self::assertSame([['read_stream', 'players', 'ok', 11, null]], $this->recorded());
        self::assertSame(2, $this->sentry->finishedSpans()[0]->getData('storage.attempts'));
        self::assertSame('image bytes', stream_get_contents($stream));
    }

    public function testAnUploadThatTimesOutTwiceIsSpooledInsideTheSpan(): void
    {
        $adapter = $this->adapter($this->realAdapter([
            new MockResponse('', ['error' => 'Idle timeout reached']),
            new MockResponse('', ['error' => 'Idle timeout reached']),
        ]));
        $adapter->write(self::PATH, 'image bytes', new Config());

        self::assertSame('image bytes', $this->spool->readPayload(self::PATH));
        self::assertSame([['write', 'players', 'spooled', 11, 'TransportException']], $this->recorded());
        self::assertSame(2, $this->sentry->finishedSpans()[0]->getData('storage.attempts'));
    }

    public function testACopyMadeByRewritingShowsItsReadAndWrite(): void
    {
        $adapter = $this->adapter($this->s3);
        $this->s3->setFailing(true);
        $adapter->write(self::PATH, 'x', new Config());
        $adapter->copy(self::PATH, 'originals/x.jpg', new Config());

        self::assertSame([
            ['write', 'spooled'],
            ['copy', 'copied_by_rewriting'],
            ['read_stream', 'served_from_spool'],
            ['write_stream', 'spooled'],
        ], array_map(static fn (array $span): array => [$span[0], $span[2]], $this->recorded()));

        $spans = $this->sentry->finishedSpans();
        self::assertSame((string) $spans[1]->getSpanId(), (string) $spans[2]->getParentSpanId());
        self::assertSame((string) $spans[1]->getSpanId(), (string) $spans[3]->getParentSpanId());
    }

    public function testWhatIsLoggedMeanwhileStaysInTheRequestsBreadcrumbs(): void
    {
        $hub = $this->sentry->sentry;
        $tracing = new ObjectStorageTracing($hub);
        $tracing->trace(ObjectStorageOperation::Write, self::PATH, static function () use ($hub): void {
            $hub->addBreadcrumb(new Breadcrumb(Breadcrumb::LEVEL_WARNING, Breadcrumb::TYPE_DEFAULT, 'app', 'spooled'));
        });

        self::assertSame($this->sentry->transaction, $hub->getSpan(), 'What follows belongs to the request again');
        $hub->captureMessage('later');
        self::assertCount(1, $this->sentry->sent[0]->getBreadcrumbs());
    }

    #[TestWith(['getSpan'])]
    #[TestWith(['setSpan'])]
    public function testBrokenTracingNeverTouchesTheOperation(string $broken): void
    {
        $hub = $this->createStub(Sentry::class);

        if ($broken === 'setSpan') {
            $hub->method('getSpan')->willReturn($this->sentry->transaction);
        }

        $hub->method($broken)->willThrowException(new \LogicException('Sentry is broken'));
        $tracing = new ObjectStorageTracing($hub);
        /** @var \ArrayObject<int, string> $runs */
        $runs = new \ArrayObject();

        self::assertSame(1, $tracing->trace(ObjectStorageOperation::Write, self::PATH, static function () use ($runs): int {
            $runs[] = 'fine';

            return count($runs);
        }));

        $thrown = new \RuntimeException('the storage');

        try {
            $tracing->trace(ObjectStorageOperation::Write, self::PATH, static function () use ($runs, $thrown): int {
                $runs[] = 'failing';

                return count($runs) > 0 ? throw $thrown : 0;
            });
            self::fail('The storage\'s exception must reach the caller');
        } catch (\RuntimeException $exception) {
            self::assertSame($thrown, $exception);
        }

        self::assertSame(['fine', 'failing'], $runs->getArrayCopy());
    }

    public function testWithoutASampledTraceNothingIsRecorded(): void
    {
        $this->sentry = new TracedSentry(sampleRate: 0.0);
        $adapter = $this->adapter($this->s3);
        $adapter->write(self::PATH, 'image bytes', new Config());

        self::assertSame('image bytes', $adapter->read(self::PATH));
        self::assertSame($this->sentry->transaction, $this->sentry->sentry->getSpan());
        $this->sentry->transaction->finish();
        self::assertSame([], $this->sentry->sent);
    }

    private function adapter(FilesystemAdapter $inner): FailoverS3Adapter
    {
        return new FailoverS3Adapter(
            $inner,
            $this->spool,
            new UploadFailureCollector(),
            new NullLogger(),
            new ObjectStorageTracing($this->sentry->sentry),
            new ObjectStoragePatience(new RequestStack(), new MockClock(TestClock::now())),
        );
    }

    /**
     * @param list<MockResponse> $responses
     */
    private function realAdapter(array $responses): AsyncAwsS3Adapter
    {
        return new AsyncAwsS3Adapter(new S3Client(
            Configuration::create([
                Configuration::OPTION_REGION => 'fsn1',
                Configuration::OPTION_ENDPOINT => 'https://object-storage.test',
                Configuration::OPTION_ACCESS_KEY_ID => 'key',
                Configuration::OPTION_SECRET_ACCESS_KEY => 'secret',
                Configuration::OPTION_PATH_STYLE_ENDPOINT => 'true',
            ]),
            httpClient: ObjectStorageHttpClientFactory::create(new NullLogger(), new MockHttpClient($responses), $this->sentry->sentry),
        ), 'puzzle');
    }

    /**
     * @return list<array{mixed, mixed, mixed, mixed, mixed}> operation, kind, outcome, bytes, error
     */
    private function recorded(): array
    {
        return array_map(static function (Span $span): array {
            self::assertSame('object_storage', $span->getOp());
            self::assertSame($span->getDescription(), $span->getData('storage.operation'));

            return [
                $span->getDescription(),
                $span->getData('storage.kind'),
                $span->getData('storage.outcome'),
                $span->getData('storage.bytes'),
                $span->getData('storage.error'),
            ];
        }, $this->sentry->finishedSpans());
    }

    /**
     * @return resource
     */
    private static function stream(string $contents)
    {
        $stream = fopen('php://temp', 'r+b');
        assert(is_resource($stream));
        fwrite($stream, $contents);
        rewind($stream);

        return $stream;
    }
}
