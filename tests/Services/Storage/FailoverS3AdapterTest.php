<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Services\Storage;

use SpeedPuzzling\Web\Tests\TestClock;
use AsyncAws\Core\Configuration;
use AsyncAws\S3\S3Client;
use League\Flysystem\AsyncAwsS3\AsyncAwsS3Adapter;
use League\Flysystem\Config;
use League\Flysystem\UnableToReadFile;
use League\Flysystem\UnableToWriteFile;
use PHPUnit\Framework\TestCase;
use Sentry\SentryBundle\Sentry;
use SpeedPuzzling\Web\Services\Storage\FailoverS3Adapter;
use SpeedPuzzling\Web\Services\Storage\ObjectStoragePatience;
use SpeedPuzzling\Web\Services\Storage\ObjectStorageTracing;
use SpeedPuzzling\Web\Services\Storage\SpooledOperationType;
use SpeedPuzzling\Web\Services\Storage\UploadSpool;
use SpeedPuzzling\Web\Services\UploadFailureCollector;
use SpeedPuzzling\Web\Tests\TestDouble\ClockedInMemoryFilesystemAdapter;
use SpeedPuzzling\Web\Tests\TestDouble\InMemoryLogger;
use SpeedPuzzling\Web\Tests\TestDouble\ToggleableFailingFilesystemAdapter;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\HttpFoundation\RequestStack;

final class FailoverS3AdapterTest extends TestCase
{
    private ToggleableFailingFilesystemAdapter $s3;
    private UploadSpool $spool;
    private UploadFailureCollector $collector;
    private InMemoryLogger $logger;
    private FailoverS3Adapter $adapter;

    protected function setUp(): void
    {
        $clock = new MockClock(TestClock::now());
        $this->s3 = new ToggleableFailingFilesystemAdapter($clock);
        $this->spool = new UploadSpool(new ClockedInMemoryFilesystemAdapter($clock), $clock, new InMemoryLogger());
        $this->collector = new UploadFailureCollector();
        $this->logger = new InMemoryLogger();
        $this->adapter = new FailoverS3Adapter($this->s3, $this->spool, $this->collector, $this->logger, new ObjectStorageTracing(new Sentry()), new ObjectStoragePatience(new RequestStack(), new MockClock(TestClock::now())));
    }

    public function testHappyPathWritesThroughToS3(): void
    {
        $this->adapter->write('players/1/photo.jpg', 'image bytes', new Config());

        self::assertSame('image bytes', $this->s3->read('players/1/photo.jpg'));
        self::assertSame([], $this->spool->pendingOperations());
        self::assertFalse($this->collector->hasFailures());
    }

    public function testFailedWriteStreamSpoolsByteIdenticalPayload(): void
    {
        $this->s3->setFailing(true);

        $stream = fopen('php://temp', 'r+b');
        assert(is_resource($stream));
        fwrite($stream, 'image bytes');
        rewind($stream);

        // The double consumes part of the stream before failing, like real S3
        $this->adapter->writeStream('players/1/photo.jpg', $stream, new Config());
        fclose($stream);

        self::assertSame('image bytes', $this->spool->readPayload('players/1/photo.jpg'));

        $pending = $this->spool->pendingOperations();
        self::assertCount(1, $pending);
        self::assertSame('players/1/photo.jpg', $pending[0]->key);
        self::assertSame(SpooledOperationType::Write, $pending[0]->op);
        self::assertSame(1, $pending[0]->attempts);
        self::assertStringContainsString('Simulated object storage outage', $pending[0]->lastError);

        self::assertTrue($this->collector->hasFailures());
        self::assertTrue($this->logger->hasRecord('warning', 'file spooled for automatic retry'));
    }

    public function testFailedWriteSpoolsStringPayload(): void
    {
        $this->s3->setFailing(true);

        $this->adapter->write('players/1/photo.jpg', 'image bytes', new Config());

        self::assertSame('image bytes', $this->spool->readPayload('players/1/photo.jpg'));
        self::assertTrue($this->collector->hasFailures());
    }

    public function testSuccessfulWritePurgesStalePendingWrite(): void
    {
        $this->spool->spoolWrite('players/1/photo.jpg', 'stale bytes', 'earlier outage');

        $this->adapter->write('players/1/photo.jpg', 'fresh bytes', new Config());

        // The cron must never overwrite the fresh object with the stale payload
        self::assertSame([], $this->spool->pendingOperations());
        self::assertSame('fresh bytes', $this->s3->read('players/1/photo.jpg'));
    }

    public function testReadFallsBackToSpooledPayload(): void
    {
        $this->spool->spoolWrite('players/1/photo.jpg', 'spooled bytes', 'outage');
        $this->s3->setFailing(true);

        self::assertSame('spooled bytes', $this->adapter->read('players/1/photo.jpg'));

        $stream = $this->adapter->readStream('players/1/photo.jpg');
        self::assertSame('spooled bytes', stream_get_contents($stream));
        fclose($stream);
    }

    public function testReadRethrowsWhenNotSpooled(): void
    {
        $this->s3->setFailing(true);

        $this->expectException(UnableToReadFile::class);

        $this->adapter->read('players/1/unknown.jpg');
    }

    public function testFileExistsFallsBackOnRawNetworkException(): void
    {
        $this->s3->setFailing(true);

        // The raw AsyncAws exception is not a FilesystemException - must not bubble
        self::assertFalse($this->adapter->fileExists('players/1/unknown.jpg'));

        $this->spool->spoolWrite('players/1/photo.jpg', 'spooled bytes', 'outage');
        self::assertTrue($this->adapter->fileExists('players/1/photo.jpg'));
    }

    public function testFileExistsSeesPendingWriteEvenWhenS3IsHealthy(): void
    {
        $this->spool->spoolWrite('players/1/photo.jpg', 'spooled bytes', 'outage');

        self::assertTrue($this->adapter->fileExists('players/1/photo.jpg'));
    }

    public function testMetadataFallsBackToSpooledPayload(): void
    {
        $this->spool->spoolWrite('players/1/photo.jpg', 'spooled bytes', 'outage');
        $this->s3->setFailing(true);

        self::assertSame(strlen('spooled bytes'), $this->adapter->fileSize('players/1/photo.jpg')->fileSize());
        self::assertNotNull($this->adapter->lastModified('players/1/photo.jpg')->lastModified());
        self::assertSame('image/jpeg', $this->adapter->mimeType('players/1/photo.jpg')->mimeType());
    }

    public function testFailedDeleteQueuesPendingDeleteAndDropsPayload(): void
    {
        $this->spool->spoolWrite('players/1/photo.jpg', 'spooled bytes', 'outage');
        $this->s3->setFailing(true);

        $this->adapter->delete('players/1/photo.jpg');

        self::assertFalse($this->spool->hasPayload('players/1/photo.jpg'));

        $pending = $this->spool->pendingOperations();
        self::assertCount(1, $pending);
        self::assertSame(SpooledOperationType::Delete, $pending[0]->op);
        self::assertTrue($this->logger->hasRecord('warning', 'queued for automatic retry'));
    }

    public function testSuccessfulDeletePurgesPendingWrite(): void
    {
        $this->spool->spoolWrite('players/1/photo.jpg', 'spooled bytes', 'outage');

        $this->adapter->delete('players/1/photo.jpg');

        // The cron must not resurrect the deleted file from the spool
        self::assertSame([], $this->spool->pendingOperations());
    }

    public function testCopyFallsBackToSpooledSourceWhenS3IsHealthy(): void
    {
        // Source never reached S3 (pending write), S3 itself is healthy again
        $this->spool->spoolWrite('proposal-123.jpg', 'proposal bytes', 'outage');

        $this->adapter->copy('proposal-123.jpg', 'brand-name-500.jpg', new Config());

        self::assertSame('proposal bytes', $this->s3->read('brand-name-500.jpg'));
    }

    public function testCopyAndMoveNeverReadTheSourceAcl(): void
    {
        $requests = [];
        $s3 = new S3Client([
            Configuration::OPTION_REGION => 'global',
            Configuration::OPTION_ENDPOINT => 'http://garage:3900',
            Configuration::OPTION_ACCESS_KEY_ID => 'key',
            Configuration::OPTION_SECRET_ACCESS_KEY => 'secret-of-16-chars',
            Configuration::OPTION_PATH_STYLE_ENDPOINT => 'true',
        ], null, new MockHttpClient(static function (string $method, string $url) use (&$requests): MockResponse {
            $requests[] = $method . ' ' . $url;

            if (str_contains($url, '?acl')) {
                // Garage's answer - Hetzner has it, but nothing here needs it
                return new MockResponse('<Error><Code>NotImplemented</Code></Error>', ['http_code' => 501]);
            }

            return $method === 'DELETE'
                ? new MockResponse('', ['http_code' => 204])
                : new MockResponse('<CopyObjectResult><ETag>"e"</ETag></CopyObjectResult>');
        }));
        $adapter = new FailoverS3Adapter(new AsyncAwsS3Adapter($s3, 'puzzle'), $this->spool, $this->collector, $this->logger, new ObjectStorageTracing(new Sentry()), new ObjectStoragePatience(new RequestStack(), new MockClock(TestClock::now())));

        $adapter->copy('a.jpg', 'b.jpg', new Config());
        $adapter->move('b.jpg', 'c.jpg', new Config());

        self::assertSame([
            'PUT http://garage:3900/puzzle/b.jpg',
            'PUT http://garage:3900/puzzle/c.jpg',
            'DELETE http://garage:3900/puzzle/b.jpg',
        ], $requests);
    }

    public function testCopyDuringOutageSpoolsDestination(): void
    {
        $this->spool->spoolWrite('proposal-123.jpg', 'proposal bytes', 'outage');
        $this->s3->setFailing(true);

        $this->adapter->copy('proposal-123.jpg', 'brand-name-500.jpg', new Config());

        self::assertSame('proposal bytes', $this->spool->readPayload('brand-name-500.jpg'));
    }

    public function testOriginalExceptionRethrownWhenSpoolAlsoFails(): void
    {
        $failingSpoolAdapter = new ToggleableFailingFilesystemAdapter(new MockClock(TestClock::now()));
        $failingSpoolAdapter->setFailing(true);
        $adapter = new FailoverS3Adapter(
            $this->s3,
            new UploadSpool($failingSpoolAdapter, new MockClock(TestClock::now()), new InMemoryLogger()),
            $this->collector,
            $this->logger,
            new ObjectStorageTracing(new Sentry()),
            new ObjectStoragePatience(new RequestStack(), new MockClock(TestClock::now())),
        );
        $this->s3->setFailing(true);

        try {
            $adapter->write('players/1/photo.jpg', 'image bytes', new Config());
            self::fail('Expected UnableToWriteFile');
        } catch (UnableToWriteFile $exception) {
            self::assertStringContainsString('Simulated object storage outage', $exception->getMessage());
        }

        self::assertTrue($this->logger->hasRecord('error', 'upload is lost'));
        self::assertFalse($this->collector->hasFailures());
    }
}
