<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\MessageHandler;

use Doctrine\DBAL\Connection;
use SpeedPuzzling\Web\Message\ImportStoreStatistics;
use SpeedPuzzling\Web\MessageHandler\ImportStoreStatisticsHandler;
use SpeedPuzzling\Web\Services\AppAnalytics\AppStoreReports;
use SpeedPuzzling\Web\Services\AppAnalytics\GooglePlayReports;
use SpeedPuzzling\Web\Tests\TestDouble\InMemoryLogger;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * The files are built after the stores' documentation (Apple: Analytics Reports, Google: Play Console Help 6135870).
 */
final class ImportStoreStatisticsHandlerTest extends KernelTestCase
{
    /** @var array<string, string> url part => body */
    private array $answers = [];

    /** @var list<array{string, string}> url, its Authorization header */
    private array $asked = [];

    private InMemoryLogger $logger;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->logger = new InMemoryLogger();
    }

    public function testGooglesFilesBecomeDailyNumbersAndAreReplacedByTheNextRun(): void
    {
        $this->answers = [
            'oauth2.googleapis.com' => '{"access_token":"google-token"}',
            'installs_com.example.app_202702_country.csv' => self::utf16(
                "Date,Package Name,Country,Current Device Installs,Daily Device Installs,Daily User Installs,Daily User Uninstalls\n"
                . "2027-02-01,com.example.app,CZ,10,5,4,1\n2027-02-01,com.example.app,US,10,5,3,0\n2027-02-02,com.example.app,CZ,10,5,2,2\n",
            ),
            'store_performance_com.example.app_202702_country.csv' => "Date,Package name,Country / region,Store listing acquisitions,Store listing visitors,Store listing conversion rate\n2027-02-01,com.example.app,CZ,4,40,0.1\n",
            'store_performance_com.example.app_202702_traffic_source.csv' => "Date,Package name,Traffic source,Search term,UTM source,UTM campaign,Store listing acquisitions,Store listing visitors,Store listing conversion rate\n"
                . "2027-02-01,com.example.app,Third-party referrals,,myspeedpuzzling,newsletter,3,9,0.3\n2027-02-01,com.example.app,Google Play search,\"puzzle, app\",,,5,20,0.25\n",
            'ratings_com.example.app_202702_overview.csv' => "Date,Package Name,Daily Average Rating,Total Average Rating\n2027-02-01,com.example.app,,4.56\n",
        ];

        self::assertSame(['ios_app' => null, 'android_app' => 7], $this->import(appleKey: ''));
        self::assertSame([
            '2027-02-01 store_campaign_installs android_app newsletter' => 3,
            '2027-02-01 store_installs android_app ' => 7,
            '2027-02-01 store_page_views android_app ' => 40,
            '2027-02-01 store_rating android_app ' => 456,
            '2027-02-01 store_uninstalls android_app ' => 1,
            '2027-02-02 store_installs android_app ' => 2,
            '2027-02-02 store_uninstalls android_app ' => 2,
        ], self::numbers());

        // The next day the same file says more about the day before
        $this->answers = [
            'oauth2.googleapis.com' => '{"access_token":"google-token"}',
            'installs_com.example.app_202702_country.csv' => "Date,Package Name,Country,Daily User Installs,Daily User Uninstalls\n2027-02-02,com.example.app,CZ,9,2\n",
        ];
        $this->import(appleKey: '');

        self::assertSame(9, self::numbers()['2027-02-02 store_installs android_app ']);
        self::assertSame(7, self::numbers()['2027-02-01 store_installs android_app ']);
    }

    public function testOfTwoAppleReportsTheLaterOneIsRightAboutADay(): void
    {
        $header = "Date\tApp Name\tApp Apple Identifier\tDownload Type\tSource Type\tCampaign\tCounts\n";
        $this->answers = [
            '/v1/apps/6700000001/analyticsReportRequests' => self::json([
                'old' => ['accessType' => 'ONE_TIME_SNAPSHOT', 'stoppedDueToInactivity' => false],
                'request-1' => ['accessType' => 'ONGOING', 'stoppedDueToInactivity' => false],
            ]),
            '/v1/analyticsReportRequests/request-1/reports' => self::json([
                'downloads' => ['name' => 'App Downloads Standard', 'category' => 'COMMERCE'],
                'downloads-detailed' => ['name' => 'App Downloads Detailed', 'category' => 'COMMERCE'],
                'crashes' => ['name' => 'App Crashes', 'category' => 'APP_USAGE'],
            ]),
            // The newest first, as any order must do; the last one is from before the days asked for
            '/v1/analyticsReports/downloads/instances' => self::json([
                'later' => ['granularity' => 'DAILY', 'processingDate' => '2027-02-03'],
                'earlier' => ['granularity' => 'DAILY', 'processingDate' => '2027-02-02'],
                'too-old' => ['granularity' => 'DAILY', 'processingDate' => '2027-01-01'],
            ]),
            '/v1/analyticsReports/downloads-detailed/instances' => self::json(['detailed' => ['granularity' => 'DAILY', 'processingDate' => '2027-02-03']]),
            '/v1/analyticsReportInstances/later/segments' => self::json(['s1' => ['url' => 'https://files.example.com/later-1'], 's2' => ['url' => 'https://files.example.com/later-2']]),
            '/v1/analyticsReportInstances/earlier/segments' => self::json(['s3' => ['url' => 'https://files.example.com/earlier']]),
            '/v1/analyticsReportInstances/detailed/segments' => self::json(['s4' => ['url' => 'https://files.example.com/detailed']]),
            'files.example.com/earlier' => (string) gzencode($header . "2027-02-01\tApp\t1\tFirst-time Download\tWeb referrer\t\t5\n"),
            'files.example.com/later-1' => (string) gzencode($header . "2027-02-01\tApp\t1\tFirst-time download\tWeb referrer\t\t6\n2027-02-01\tApp\t1\tAuto-update\tUnavailable\t\t90\n"),
            'files.example.com/later-2' => (string) gzencode($header . "2027-02-01\tApp\t1\tFirst-time download\tApp Store search\t\t2\n2027-02-02\tApp\t1\tRedownload\tApp Store search\t\t1\n"),
            'files.example.com/detailed' => (string) gzencode($header . "2027-02-01\tApp\t1\tFirst-time download\tWeb referrer\tnewsletter\t5\n"),
        ];

        self::assertSame(['ios_app' => 3, 'android_app' => null], $this->import(bucket: ''));
        self::assertSame([
            '2027-02-01 store_campaign_installs ios_app newsletter' => 5,
            '2027-02-01 store_installs ios_app ' => 8,
            '2027-02-02 store_redownloads ios_app ' => 1,
        ], self::numbers());

        // The signed files are on another host: our key's token stays with Apple
        foreach ($this->asked as [$url, $authorization]) {
            self::assertSame(str_contains($url, 'api.appstoreconnect.apple.com'), $authorization !== '', $url);
        }
    }

    public function testARenamedAppleReportIsTroubleNotZeroDownloads(): void
    {
        $this->answers = [
            '/v1/apps/6700000001/analyticsReportRequests' => self::json(['request-1' => ['accessType' => 'ONGOING', 'stoppedDueToInactivity' => false]]),
            '/v1/analyticsReportRequests/request-1/reports' => self::json(['crashes' => ['name' => 'App Crashes', 'category' => 'APP_USAGE']]),
        ];

        $this->import(bucket: '');

        self::assertTrue($this->logger->hasRecord('warning', 'could not be read'));
        self::assertSame([], self::numbers());
    }

    public function testOneStoresTroubleNeverCostsTheOthersNumbers(): void
    {
        $this->answers = [
            '/v1/apps/6700000001/analyticsReportRequests' => self::json(['request-1' => ['accessType' => 'ONGOING', 'stoppedDueToInactivity' => true]]),
            'oauth2.googleapis.com' => '{"access_token":"google-token"}',
            'installs_com.example.app_202702_country.csv' => "Date,Daily User Installs,Daily User Uninstalls\n2027-02-02,9,2\n",
        ];

        self::assertSame(['ios_app' => 0, 'android_app' => 2], $this->import());
        self::assertTrue($this->logger->hasRecord('warning', 'could not be read'));
    }

    public function testNothingIsAskedWithoutCredentials(): void
    {
        self::assertSame(['ios_app' => null, 'android_app' => null], $this->import(bucket: '', appleKey: ''));
        self::assertSame([], $this->asked);
    }

    /**
     * @return array<string, null|int>
     */
    private function import(string $bucket = 'pubsite_prod_rev_1', null|string $appleKey = null): array
    {
        $httpClient = new MockHttpClient(function (string $method, string $url, array $options): MockResponse {
            $headers = is_array($options['headers'] ?? null) ? $options['headers'] : [];
            $authorization = '';

            foreach ($headers as $header) {
                if (is_string($header) && str_starts_with($header, 'Authorization: ')) {
                    $authorization = $header;
                }
            }

            $this->asked[] = [$url, $authorization];

            foreach ($this->answers as $part => $body) {
                if (str_contains(rawurldecode($url), $part)) {
                    return new MockResponse($body);
                }
            }

            return new MockResponse('not found', ['http_code' => 404]);
        });

        openssl_pkey_export(self::key(OPENSSL_KEYTYPE_RSA), $rsa);
        openssl_pkey_export(self::key(OPENSSL_KEYTYPE_EC), $ec);
        self::assertIsString($rsa);
        self::assertIsString($ec);

        $clock = new MockClock('2027-02-03 05:00:00', 'UTC');
        $handler = new ImportStoreStatisticsHandler(
            new AppStoreReports($httpClient, $clock, '6700000001', 'KEY', 'issuer', $appleKey ?? $ec),
            new GooglePlayReports($httpClient, $clock, $bucket, 'com.example.app', (string) json_encode(['client_email' => 'play-api@example.com', 'private_key' => $rsa])),
            self::getContainer()->get(MessageBusInterface::class),
            $clock,
            $this->logger,
        );

        return $handler(new ImportStoreStatistics(days: 2));
    }

    private static function key(int $type): \OpenSSLAsymmetricKey
    {
        $key = openssl_pkey_new(['private_key_type' => $type, 'private_key_bits' => 2048, 'curve_name' => 'prime256v1']);
        self::assertInstanceOf(\OpenSSLAsymmetricKey::class, $key);

        return $key;
    }

    private static function utf16(string $content): string
    {
        return "\xFF\xFE" . mb_convert_encoding($content, 'UTF-16LE', 'UTF-8');
    }

    /**
     * @param array<string, array<string, mixed>> $items id => attributes
     */
    private static function json(array $items): string
    {
        $data = [];

        foreach ($items as $id => $attributes) {
            $data[] = ['id' => $id, 'attributes' => $attributes];
        }

        return (string) json_encode(['data' => $data]);
    }

    /**
     * @phpstan-impure
     *
     * @return array<string, int>
     */
    private static function numbers(): array
    {
        /** @var array<string, int|string> $rows */
        $rows = self::getContainer()->get(Connection::class)->fetchAllKeyValue(
            "SELECT day || ' ' || metric || ' ' || device || ' ' || segment, value FROM app_metric_day ORDER BY 1",
        );

        return array_map(intval(...), $rows);
    }
}
