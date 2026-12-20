<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Services\OnlineRounds;

use AsyncAws\Core\Configuration;
use AsyncAws\S3\S3Client;
use DateTimeImmutable;
use DateTimeZone;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Ramsey\Uuid\Uuid;
use Sentry\SentryBundle\Sentry;
use Sentry\Tracing\Span;
use SpeedPuzzling\Web\Entity\Competition;
use SpeedPuzzling\Web\Entity\CompetitionParticipant;
use SpeedPuzzling\Web\Entity\CompetitionParticipantRound;
use SpeedPuzzling\Web\Entity\CompetitionRound;
use SpeedPuzzling\Web\Entity\OnlineEntry;
use SpeedPuzzling\Web\Entity\OnlineEntryMedia;
use SpeedPuzzling\Web\Services\OnlineRounds\OnlineMediaStores;
use SpeedPuzzling\Web\Services\OnlineRounds\S3OnlineMediaStorage;
use SpeedPuzzling\Web\Services\OnlineRounds\S3QueryPresigner;
use SpeedPuzzling\Web\Services\Storage\ObjectStorageTracing;
use SpeedPuzzling\Web\Value\OnlineMediaKind;
use SpeedPuzzling\Web\Value\OnlineMediaObject;
use SpeedPuzzling\Web\Value\OnlineMediaStore;
use SpeedPuzzling\Web\Tests\TestDouble\InMemoryLogger;
use SpeedPuzzling\Web\Tests\TestDouble\TracedSentry;
use SpeedPuzzling\Web\Value\RoundCategory;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

/**
 * The evidence in S3-compatible object storage: presigned uploads for the phones (the public endpoint, signed type and
 * length), presigned looks, and the server's HEAD and DELETE through the store's own client.
 */
final class S3OnlineMediaStorageTest extends TestCase
{
    private const string KEY = 'online/018d0050-0000-0000-0000-000000000001/018d0050-0000-0000-0000-000000000101/018d0050-0000-0000-0000-000000000201/019a0000-0000-7000-8000-000000000001.jpg';

    private MockClock $clock;
    private null|Sentry $tracedSentry = null;

    protected function tearDown(): void
    {
        TracedSentry::endAll();
        parent::tearDown();
    }

    protected function setUp(): void
    {
        $this->clock = new MockClock(new DateTimeImmutable('2026-10-13 12:00:00.250', new DateTimeZone('UTC')));
    }

    public function testAnUploadIsPresignedForThePublicEndpointWithTheTypeAndLengthSigned(): void
    {
        $storage = $this->storage(new MockHttpClient());
        $upload = $storage->presignPut($this->media(OnlineMediaStore::Primary));

        self::assertSame(OnlineMediaStore::Primary, $upload->store);
        self::assertSame(['Content-Type' => 'image/jpeg', 'Content-Length' => '182000'], $upload->headers);
        self::assertSame(1_791_892_800_250 + S3OnlineMediaStorage::PUT_LIFETIME_SECONDS * 1000, $upload->expiresAtMs);
        self::assertStringStartsWith('http://localhost:19000/puzzle/' . self::KEY . '?', $upload->url);

        parse_str((string) parse_url($upload->url, PHP_URL_QUERY), $query);
        self::assertSame('content-length;content-type;host', $query['X-Amz-SignedHeaders'] ?? null);
        self::assertSame((string) S3OnlineMediaStorage::PUT_LIFETIME_SECONDS, $query['X-Amz-Expires'] ?? null);
        self::assertSame('primary-key/20261013/eu-central/s3/aws4_request', $query['X-Amz-Credential'] ?? null);
    }

    public function testAnUploadToTheSecondStoreIsPresignedForIt(): void
    {
        $upload = $this->storage(new MockHttpClient())->presignPut($this->media(OnlineMediaStore::Secondary));

        self::assertSame(OnlineMediaStore::Secondary, $upload->store);
        self::assertStringStartsWith('https://garage.example.org/evidence/' . self::KEY . '?', $upload->url);

        parse_str((string) parse_url($upload->url, PHP_URL_QUERY), $query);
        self::assertSame('second-key/20261013/garage/s3/aws4_request', $query['X-Amz-Credential'] ?? null);
    }

    /**
     * The online media's own bucket (venue.md §6): a new upload presigned for the R2 host, signed for type and length
     * with the R2 key and the region `auto`; a row made before it (`primary`) still resolves to the site's bucket, so a
     * change of bucket orphans nothing
     */
    public function testTheOwnBucketTakesNewUploadsWhileOlderRowsStayWithTheSitesBucket(): void
    {
        $requests = [];
        $httpClient = new MockHttpClient(static function (string $method, string $url) use (&$requests): MockResponse {
            $requests[] = $method . ' ' . $url;

            return $method === 'HEAD'
                ? new MockResponse('', ['http_code' => 200, 'response_headers' => ['content-length' => '182000']])
                : new MockResponse('', ['http_code' => 204]);
        });
        $storage = $this->storage($httpClient, dedicated: true);

        $upload = $storage->presignPut($this->media(OnlineMediaStore::Dedicated));
        self::assertSame(OnlineMediaStore::Dedicated, $upload->store);
        self::assertStringStartsWith('https://0123abcd.eu.r2.cloudflarestorage.com/venue-media/' . self::KEY . '?', $upload->url);
        self::assertSame(['Content-Type' => 'image/jpeg', 'Content-Length' => '182000'], $upload->headers);
        parse_str((string) parse_url($upload->url, PHP_URL_QUERY), $query);
        self::assertSame('content-length;content-type;host', $query['X-Amz-SignedHeaders'] ?? null);
        self::assertSame('r2-key/20261013/auto/s3/aws4_request', $query['X-Amz-Credential'] ?? null);

        // An older row of the site's bucket: its look, its HEAD and its DELETE never go to R2
        $old = $this->media(OnlineMediaStore::Primary);
        self::assertStringStartsWith('http://localhost:19000/puzzle/' . self::KEY . '?', $storage->presignGet($old, 120));
        self::assertSame(182_000, $storage->head($old));
        $storage->delete($old);
        self::assertSame(182_000, $storage->head($this->media(OnlineMediaStore::Dedicated)));

        self::assertSame([
            'HEAD http://minio.internal:9000/puzzle/' . self::KEY,
            'DELETE http://minio.internal:9000/puzzle/' . self::KEY,
            'HEAD https://0123abcd.eu.r2.cloudflarestorage.com/venue-media/' . self::KEY,
        ], $requests);
    }

    /**
     * Which store a new upload goes to, and which stores the prune, the sweeps and the deletions look at
     */
    public function testWithoutTheOwnBucketEverythingStaysAsItWas(): void
    {
        $without = self::stores(new MockHttpClient());
        self::assertFalse($without->hasDedicated());
        self::assertSame(OnlineMediaStore::Primary, $without->uploadStore());
        self::assertSame([OnlineMediaStore::Primary, OnlineMediaStore::Secondary], $without->configured());
        self::assertFalse($without->isConfigured(OnlineMediaStore::Dedicated));
        self::assertSame(['localhost:19000', 'garage.example.org'], $without->serverHosts());

        $with = self::stores(new MockHttpClient(), dedicated: true);
        self::assertTrue($with->hasDedicated());
        self::assertSame(OnlineMediaStore::Dedicated, $with->uploadStore());
        self::assertSame([OnlineMediaStore::Primary, OnlineMediaStore::Secondary, OnlineMediaStore::Dedicated], $with->configured());
        self::assertSame('auto', $with->publicLocation(OnlineMediaStore::Dedicated)->region);
        self::assertSame(['localhost:19000', '0123abcd.eu.r2.cloudflarestorage.com', 'garage.example.org'], $with->serverHosts());
        // The site's bucket stays the site's (copy photos, imports, older rows)
        self::assertSame('puzzle', $with->bucket(OnlineMediaStore::Primary));
    }

    /**
     * An endpoint without its bucket or keys: the online media's uploads refuse (never silently into the site's
     * bucket), nothing else that uses the stores does
     */
    /**
     * The own bucket set only in part - an endpoint without its bucket, or a bucket and keys without the endpoint - is
     * no own bucket: said once as critical (Sentry) when the service is built, and the evidence goes on to the site's
     * bucket - it never fails for it (the time-lapse is off then: OnlineTimelapseSettingsTest)
     */
    public function testHalfAConfigurationIsSaidOnceAndTheEvidenceGoesToTheSitesBucket(): void
    {
        foreach (['no bucket' => ['', 'https://0123abcd.eu.r2.cloudflarestorage.com', 'ONLINE_MEDIA_PRIMARY_BUCKET'], 'no endpoint' => ['venue-media', '', 'ONLINE_MEDIA_PRIMARY_ENDPOINT']] as $case => [$bucket, $endpoint, $named]) {
            $logger = new InMemoryLogger();
            $stores = self::stores(new MockHttpClient(), dedicated: true, dedicatedBucket: $bucket, dedicatedEndpoint: $endpoint, configurationLogger: $logger);

            self::assertFalse($stores->hasDedicated(), $case);
            self::assertFalse($stores->isConfigured(OnlineMediaStore::Dedicated), $case);
            self::assertSame(OnlineMediaStore::Primary, $stores->uploadStore(), $case);
            self::assertSame('puzzle', $stores->bucket(OnlineMediaStore::Primary), $case);
            self::assertStringContainsString($named, (string) $stores->dedicatedProblem(), $case);
            self::assertCount(1, $logger->records, $case);
            self::assertTrue($logger->hasRecord('critical', 'configured only in part'), $case);
        }

        // Nothing set = no own bucket, and nothing to say
        $logger = new InMemoryLogger();
        $stores = self::stores(new MockHttpClient(), configurationLogger: $logger);
        self::assertNull($stores->dedicatedProblem());
        self::assertSame([], $logger->records);
    }

    public function testALookIsAShortLivedGet(): void
    {
        $url = $this->storage(new MockHttpClient())->presignGet($this->media(OnlineMediaStore::Primary), 120);

        parse_str((string) parse_url($url, PHP_URL_QUERY), $query);
        self::assertSame('host', $query['X-Amz-SignedHeaders'] ?? null);
        self::assertSame('120', $query['X-Amz-Expires'] ?? null);
    }

    /**
     * The time-lapse video's download (venue.md §5): the browser saves it under the name given - plain ASCII in
     * `filename`, the whole name in `filename*`, nothing that could end the header's quoted string
     */
    public function testADownloadIsAShortLivedGetSavedUnderItsName(): void
    {
        $url = $this->storage(new MockHttpClient())->presignGet($this->media(OnlineMediaStore::Primary), 900, 'Olivia "Online" - Cup é/x.mp4');

        parse_str((string) parse_url($url, PHP_URL_QUERY), $query);
        self::assertSame('900', $query['X-Amz-Expires'] ?? null);
        self::assertSame('attachment; filename="Olivia Online - Cup -x.mp4"; filename*=UTF-8\'\'Olivia%20Online%20-%20Cup%20%C3%A9x.mp4', $query['response-content-disposition'] ?? null);
    }

    public function testHeadAsksTheServersOwnEndpointForTheSize(): void
    {
        $requests = [];
        $storage = $this->storage(new MockHttpClient(static function (string $method, string $url) use (&$requests): MockResponse {
            $requests[] = $method . ' ' . $url;

            return new MockResponse('', ['http_code' => 200, 'response_headers' => ['content-length' => '181990']]);
        }));

        self::assertSame(181_990, $storage->head($this->media(OnlineMediaStore::Primary)));
        self::assertSame(['HEAD http://minio.internal:9000/puzzle/' . self::KEY], $requests);
    }

    public function testAMissingObjectHasNoSize(): void
    {
        $storage = $this->storage(new MockHttpClient(new MockResponse('', ['http_code' => 404])));

        self::assertNull($storage->head($this->media(OnlineMediaStore::Primary)));
    }

    public function testInspectReadsTheSizeAndType(): void
    {
        $storage = $this->storage(new MockHttpClient(new MockResponse('', ['http_code' => 200, 'response_headers' => [
            'content-length' => '182000',
            'content-type' => 'image/jpeg',
            'last-modified' => 'Tue, 13 Oct 2026 12:00:00 GMT',
        ]])));

        $object = $storage->inspect($this->media(OnlineMediaStore::Primary));

        self::assertNotNull($object);
        self::assertSame(182_000, $object->bytes);
        self::assertSame('image/jpeg', $object->contentType);
        self::assertSame('2026-10-13 12:00:00', $object->lastModified?->format('Y-m-d H:i:s'));
    }

    public function testListingAPageOfKeys(): void
    {
        $requests = [];
        $storage = $this->storage(new MockHttpClient(static function (string $method, string $url) use (&$requests): MockResponse {
            $requests[] = $method . ' ' . $url;

            return new MockResponse(<<<'XML'
<?xml version="1.0" encoding="UTF-8"?>
<ListBucketResult xmlns="http://s3.amazonaws.com/doc/2006-03-01/">
  <Name>puzzle</Name><Prefix>online/</Prefix><KeyCount>2</KeyCount><MaxKeys>2</MaxKeys><IsTruncated>true</IsTruncated>
  <Contents><Key>online/a.jpg</Key><LastModified>2026-10-10T10:00:00.000Z</LastModified><Size>35000</Size></Contents>
  <Contents><Key>online/b.bin</Key><LastModified>2026-10-11T10:00:00.000Z</LastModified><Size>1534000</Size></Contents>
</ListBucketResult>
XML, ['http_code' => 200, 'response_headers' => ['content-type' => 'application/xml']]);
        }));

        $list = $storage->listObjects(OnlineMediaStore::Primary, 'online/', 'online/0.jpg', 2);

        self::assertSame(['online/a.jpg', 'online/b.bin'], array_map(static fn (OnlineMediaObject $object): string => $object->key, $list->objects));
        self::assertSame([35_000, 1_534_000], array_map(static fn (OnlineMediaObject $object): int => $object->bytes, $list->objects));
        self::assertSame('online/b.bin', $list->nextStartAfter);
        self::assertCount(1, $requests);
        self::assertStringContainsString('start-after=online%2F0.jpg', $requests[0]);
        self::assertStringContainsString('max-keys=2', $requests[0]);
    }

    public function testDeletingManyKeysInOneRequestReportsTheFailures(): void
    {
        $body = null;
        $contentMd5 = null;
        $storage = $this->storage(new MockHttpClient(static function (string $method, string $url, array $options) use (&$body, &$contentMd5): MockResponse {
            $body = is_string($options['body'] ?? null) ? $options['body'] : null;
            // S3 refuses a multi-object delete without it
            $contentMd5 = self::header($options, 'content-md5');

            return new MockResponse(<<<'XML'
<?xml version="1.0" encoding="UTF-8"?>
<DeleteResult xmlns="http://s3.amazonaws.com/doc/2006-03-01/">
  <Error><Key>online/b.bin</Key><Code>AccessDenied</Code><Message>Access Denied</Message></Error>
</DeleteResult>
XML, ['http_code' => 200, 'response_headers' => ['content-type' => 'application/xml']]);
        }));

        $failed = $storage->deleteObjects(OnlineMediaStore::Secondary, ['online/a.jpg', 'online/b.bin']);

        self::assertSame(['online/b.bin'], $failed);
        self::assertIsString($body);
        self::assertStringContainsString('<Key>online/a.jpg</Key>', $body);
        self::assertStringContainsString('<Quiet>true</Quiet>', $body);
        self::assertSame('Content-MD5: ' . base64_encode(md5($body, true)), $contentMd5);
        self::assertSame([], $storage->deleteObjects(OnlineMediaStore::Secondary, []));
    }

    /**
     * The circuit breaker's probe: a HEAD of a key nobody writes - any answer of the store is "it answers", its own
     * error or no answer at all is not
     */
    public function testAProbeIsOneHeadThatAnyAnswerOfTheStorePasses(): void
    {
        $requests = [];
        $answer = static function (int $status) use (&$requests): MockHttpClient {
            return new MockHttpClient(static function (string $method, string $url) use (&$requests, $status): MockResponse {
                $requests[] = $method . ' ' . $url;

                return new MockResponse('', ['http_code' => $status]);
            });
        };

        self::assertTrue($this->storage($answer(404))->probe(OnlineMediaStore::Primary));
        self::assertTrue($this->storage($answer(403))->probe(OnlineMediaStore::Primary), 'no list rights - still an answer');
        self::assertTrue($this->storage($answer(200))->probe(OnlineMediaStore::Secondary));
        self::assertSame([
            'HEAD http://minio.internal:9000/puzzle/' . S3OnlineMediaStorage::PROBE_KEY,
            'HEAD http://minio.internal:9000/puzzle/' . S3OnlineMediaStorage::PROBE_KEY,
            'HEAD https://garage.example.org/evidence/' . S3OnlineMediaStorage::PROBE_KEY,
        ], $requests);

        self::assertFalse($this->storage($answer(503))->probe(OnlineMediaStore::Primary));
        self::assertFalse($this->storage(new MockHttpClient(new MockResponse('', ['error' => 'Connection refused'])))->probe(OnlineMediaStore::Primary));
    }

    public function testDeleteGoesToTheMediasStore(): void
    {
        $requests = [];
        $storage = $this->storage(new MockHttpClient(static function (string $method, string $url) use (&$requests): MockResponse {
            $requests[] = $method . ' ' . $url;

            return new MockResponse('', ['http_code' => 204]);
        }));

        $storage->delete($this->media(OnlineMediaStore::Secondary));

        self::assertSame(['DELETE https://garage.example.org/evidence/' . self::KEY], $requests);
    }

    public function testTheServersOwnRequestsAreSpansWithoutTheObjectsKey(): void
    {
        $sentry = new TracedSentry();
        $this->tracedSentry = $sentry->sentry;
        $media = $this->media(OnlineMediaStore::Primary);

        $this->storage(new MockHttpClient(new MockResponse('', ['http_code' => 404])))->inspect($media);
        $this->storage(new MockHttpClient(new MockResponse('', ['http_code' => 204])))->delete($media);
        self::assertFalse($this->storage(new MockHttpClient(new MockResponse('', ['error' => 'refused'])))->probe(OnlineMediaStore::Primary));
        $this->storage(new MockHttpClient())->presignPut($media);

        $spans = $sentry->finishedSpans();
        self::assertSame(['metadata', 'delete', 'probe'], array_map(static fn (Span $span): null|string => $span->getDescription(), $spans));
        self::assertSame(['ok', 'ok', 'failed'], array_map(static fn (Span $span): mixed => $span->getData('storage.outcome'), $spans));
        self::assertStringNotContainsString(self::KEY, $sentry->serialized());
    }

    private function storage(MockHttpClient $httpClient, bool $dedicated = false): S3OnlineMediaStorage
    {
        return new S3OnlineMediaStorage(
            self::stores($httpClient, $dedicated),
            new S3QueryPresigner(),
            $this->clock,
            new ObjectStorageTracing($this->tracedSentry ?? new Sentry()),
        );
    }

    /**
     * The privacy policy names Cloudflare and the EU only for this bucket (LegalTextTwigExtension)
     */
    public function testOnlyTheEuEndpointOfR2IsCloudflaresStorageInTheEu(): void
    {
        $inTheEu = static fn (string $endpoint): bool => self::stores(new MockHttpClient(), dedicated: true, dedicatedEndpoint: $endpoint)->isDedicatedInCloudflareEu();

        self::assertTrue($inTheEu('https://0123abcd.eu.r2.cloudflarestorage.com'));
        self::assertTrue($inTheEu('https://0123abcd.EU.r2.cloudflarestorage.com:443/'));
        self::assertFalse($inTheEu('https://0123abcd.r2.cloudflarestorage.com'), 'no jurisdiction');
        self::assertFalse($inTheEu('https://0123abcd.fedramp.r2.cloudflarestorage.com'));
        self::assertFalse($inTheEu('https://0123abcd.eu.r2.cloudflarestorage.com.example.org'));
        self::assertFalse($inTheEu('https://example.org/0123abcd.eu.r2.cloudflarestorage.com'));
        self::assertFalse($inTheEu('http://garage:3900'));
        self::assertFalse(self::stores(new MockHttpClient())->isDedicatedInCloudflareEu());
        self::assertFalse(self::stores(new MockHttpClient(), dedicated: true, dedicatedBucket: '')->isDedicatedInCloudflareEu(), 'set only in part: not used');
    }

    /**
     * The stores of these tests - with `dedicated` the online media's own bucket (ONLINE_MEDIA_PRIMARY_*, an R2 bucket of
     * the `eu` jurisdiction) as well
     */
    /**
     * @param bool $dedicated the own bucket's variables set (`$dedicatedBucket` / `$dedicatedEndpoint` empty = set only in part)
     */
    public static function stores(
        MockHttpClient $httpClient,
        bool $dedicated = false,
        string $dedicatedBucket = 'venue-media',
        string $dedicatedEndpoint = 'https://0123abcd.eu.r2.cloudflarestorage.com',
        null|LoggerInterface $configurationLogger = null,
    ): OnlineMediaStores {
        return new OnlineMediaStores(
            primaryClient: new S3Client([
                    Configuration::OPTION_REGION => 'eu-central',
                    Configuration::OPTION_ENDPOINT => 'http://minio.internal:9000',
                    Configuration::OPTION_ACCESS_KEY_ID => 'primary-key',
                    Configuration::OPTION_SECRET_ACCESS_KEY => 'primary-secret',
                    Configuration::OPTION_PATH_STYLE_ENDPOINT => 'true',
                ], null, $httpClient),
            primaryRegion: 'eu-central',
            primaryBucket: 'puzzle',
            primaryAccessKey: 'primary-key',
            primarySecretKey: 'primary-secret',
            primaryPublicEndpoint: 'http://localhost:19000',
            secondaryEndpoint: 'https://garage.example.org',
            secondaryRegion: 'garage',
            secondaryBucket: 'evidence',
            secondaryAccessKey: 'second-key',
            secondarySecretKey: 'second-secret',
            secondaryPathStyle: true,
            httpClient: $httpClient,
            logger: new NullLogger(),
            dedicatedEndpoint: $dedicated ? $dedicatedEndpoint : '',
            dedicatedRegion: '',
            dedicatedBucket: $dedicated ? $dedicatedBucket : '',
            dedicatedAccessKey: $dedicated ? 'r2-key' : '',
            dedicatedSecretKey: $dedicated ? 'r2-secret' : '',
            configurationLogger: $configurationLogger,
        );
    }

    private function media(OnlineMediaStore $store): OnlineEntryMedia
    {
        $setUpAt = new DateTimeImmutable('2026-10-12 10:00:00', new DateTimeZone('UTC'));
        $competition = new Competition(
            id: Uuid::uuid7(),
            name: 'Cup',
            slug: 'cup',
            shortcut: null,
            logo: null,
            description: null,
            link: null,
            registrationLink: null,
            resultsLink: null,
            location: null,
            locationCountryCode: null,
            dateFrom: $setUpAt,
            dateTo: $setUpAt,
            tag: null,
            isOnline: true,
            addedByPlayer: null,
            approvedAt: $setUpAt,
            approvedByPlayer: null,
            createdAt: $setUpAt,
        );
        $round = new CompetitionRound(id: Uuid::uuid7(), competition: $competition, name: 'Round', minutesLimit: 60, startsAt: $setUpAt, category: RoundCategory::Solo);
        $participant = new CompetitionParticipant(Uuid::uuid7(), 'Olivia', 'cz', $competition);
        $onlineEntry = new OnlineEntry(Uuid::uuid7(), new CompetitionParticipantRound(Uuid::uuid7(), $participant, $round), $setUpAt);

        return new OnlineEntryMedia(
            id: Uuid::fromString('019a0000-0000-7000-8000-000000000001'),
            onlineEntry: $onlineEntry,
            kind: OnlineMediaKind::EmptyMat,
            takenMs: 1_791_806_400_000,
            store: $store,
            objectKey: self::KEY,
            contentType: 'image/jpeg',
            declaredBytes: 182_000,
            createdAt: $setUpAt,
        );
    }

    /**
     * A request header as the mocked client got it (`Name: value`)
     *
     * @param array<mixed> $options
     */
    private static function header(array $options, string $name): null|string
    {
        $headers = $options['normalized_headers'] ?? null;
        $values = is_array($headers) ? ($headers[$name] ?? null) : null;

        return is_array($values) && is_string($values[0] ?? null) ? $values[0] : null;
    }
}
