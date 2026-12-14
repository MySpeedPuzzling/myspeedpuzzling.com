<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\AppAnalytics;

use DateTimeImmutable;
use Firebase\JWT\JWT;
use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Exceptions\StoreApiUnavailable;
use SpeedPuzzling\Web\Services\StoreBilling\Apple\AppleIntroOfferEligibilitySigner;
use SpeedPuzzling\Web\Value\AppMetric;
use SpeedPuzzling\Web\Value\ClientDevice;
use SpeedPuzzling\Web\Value\StoreReportRows;
use SpeedPuzzling\Web\Value\StoreStatistic;
use Symfony\Contracts\HttpClient\Exception\ExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * App Store Connect's Analytics Reports (docs/features/activity-analytics.md "Store numbers"): the daily reports of the
 * one ONGOING report request - ordered once with an Admin key (`app_store.rb analytics`), read here with a key of the
 * role "Sales and Reports".
 *
 * A report has an instance per processing day, an instance one or more gzipped tab-separated files. An instance repeats
 * the last days with fuller numbers: of two, the later one is right about a day ("Don't merge").
 */
readonly class AppStoreReports
{
    private const string BASE_URL = 'https://api.appstoreconnect.apple.com';
    private const string DOWNLOADS = '~^app (store )?downloads standard$~i';

    public function __construct(
        private HttpClientInterface $httpClient,
        private ClockInterface $clock,
        private string $appAppleId,
        private string $keyId,
        private string $issuerId,
        private string $privateKey,
    ) {
    }

    public function isConfigured(): bool
    {
        return $this->appAppleId !== '' && $this->keyId !== '' && $this->issuerId !== '' && $this->privateKey !== '';
    }

    /**
     * What the instances processed since `$from` say.
     *
     * @return list<StoreStatistic>
     *
     * @throws StoreApiUnavailable
     */
    public function since(DateTimeImmutable $from): array
    {
        $token = $this->token();
        $reports = $this->reports($token);

        /** @var array<string, list<StoreStatistic>> $latest metric and day => its numbers */
        $latest = [];

        foreach ($reports as $name => $reportId) {
            $read = match (true) {
                // The detailed report names the campaigns, but leaves out small numbers - the totals come from the standard one
                preg_match(self::DOWNLOADS, $name) === 1 => static fn (StoreReportRows $rows): array => [
                    ...$rows->sum(AppMetric::StoreInstalls, ClientDevice::IosApp, 'counts', self::rowsWith('download type', 'first-time download')),
                    ...$rows->sum(AppMetric::StoreRedownloads, ClientDevice::IosApp, 'counts', self::rowsWith('download type', 'redownload')),
                ],
                preg_match('~^app (store )?downloads detailed$~i', $name) === 1 => static fn (StoreReportRows $rows): array => $rows
                    ->sum(AppMetric::StoreCampaignInstalls, ClientDevice::IosApp, 'counts', self::rowsWith('download type', 'first-time download'), 'campaign'),
                preg_match('~^app store installations? and deletions? standard$~i', $name) === 1 => static fn (StoreReportRows $rows): array => $rows
                    ->sum(AppMetric::StoreUninstalls, ClientDevice::IosApp, 'counts', self::rowsWith('event', 'delete')),
                preg_match('~^app store discovery and engagement standard$~i', $name) === 1 => static fn (StoreReportRows $rows): array => $rows
                    ->sum(AppMetric::StorePageViews, ClientDevice::IosApp, 'unique counts', self::rowsWith('event', 'page view')),
                default => null,
            };

            if ($read === null) {
                continue;
            }

            foreach ($this->instances($token, $reportId, $from) as $instanceId) {
                $content = '';
                $statistics = [];

                foreach ($this->segments($token, $instanceId) as $index => $url) {
                    $file = $this->download($url);
                    // Every file starts with the same header
                    $content .= $index === 0 ? rtrim($file, "\n") . "\n" : substr($file, (int) strpos($file, "\n") + 1);
                }

                foreach ($read(StoreReportRows::parse($content, "\t")) as $statistic) {
                    $statistics[$statistic->metric->value . ' ' . $statistic->day][] = $statistic;
                }

                // The later instance takes the whole day, never a sum of both
                $latest = [...$latest, ...$statistics];
            }
        }

        return array_merge(...array_values($latest));
    }

    /**
     * "Report values are not case sensitive"
     *
     * @return \Closure(array<string, string>): bool
     */
    private static function rowsWith(string $column, string $value): \Closure
    {
        return static fn (array $row): bool => mb_strtolower($row[$column] ?? '') === $value;
    }

    /**
     * @return array<string, string> report name => id
     *
     * @throws StoreApiUnavailable
     */
    private function reports(#[\SensitiveParameter] string $token): array
    {
        $requestId = null;

        foreach ($this->get($token, '/v1/apps/' . rawurlencode($this->appAppleId) . '/analyticsReportRequests?limit=50') as $request) {
            if (($request['attributes']['accessType'] ?? null) === 'ONGOING' && ($request['attributes']['stoppedDueToInactivity'] ?? false) !== true) {
                $requestId = $request['id'];
            }
        }

        if ($requestId === null) {
            throw new StoreApiUnavailable('Apple\'s daily reports are not ordered (or stopped, nobody read them) - order them with `app_store.rb analytics --write`.');
        }

        $reports = [];

        foreach ($this->get($token, '/v1/analyticsReportRequests/' . rawurlencode($requestId) . '/reports?limit=200') as $report) {
            if (is_string($report['attributes']['name'] ?? null)) {
                $reports[$report['attributes']['name']] = $report['id'];
            }
        }

        // A report Apple renamed must not read as "nobody downloaded the app"
        if (preg_grep(self::DOWNLOADS, array_keys($reports)) === []) {
            throw new StoreApiUnavailable('Apple lists no downloads report - ordered less than two days ago, or renamed.');
        }

        return $reports;
    }

    /**
     * @return list<string> ids, the oldest processing day first
     *
     * @throws StoreApiUnavailable
     */
    private function instances(#[\SensitiveParameter] string $token, string $reportId, DateTimeImmutable $from): array
    {
        $instances = [];

        foreach ($this->get($token, '/v1/analyticsReports/' . rawurlencode($reportId) . '/instances?filter%5Bgranularity%5D=DAILY&limit=200') as $instance) {
            $day = $instance['attributes']['processingDate'] ?? null;

            if (is_string($day) && $day >= $from->format('Y-m-d')) {
                $instances[$day] = $instance['id'];
            }
        }

        ksort($instances);

        return array_values($instances);
    }

    /**
     * @return list<string> signed addresses of the files
     *
     * @throws StoreApiUnavailable
     */
    private function segments(#[\SensitiveParameter] string $token, string $instanceId): array
    {
        $urls = [];

        foreach ($this->get($token, '/v1/analyticsReportInstances/' . rawurlencode($instanceId) . '/segments?limit=200') as $segment) {
            if (is_string($segment['attributes']['url'] ?? null)) {
                $urls[] = $segment['attributes']['url'];
            }
        }

        return $urls;
    }

    /**
     * Without our token: the address itself is signed, and it is another host.
     *
     * @throws StoreApiUnavailable
     */
    private function download(string $url): string
    {
        try {
            $content = $this->httpClient->request('GET', $url, ['timeout' => 20, 'max_duration' => 60])->getContent();
        } catch (ExceptionInterface $exception) {
            throw new StoreApiUnavailable('Apple\'s report file could not be downloaded.', previous: $exception);
        }

        if (str_starts_with($content, "\x1f\x8b")) {
            $content = gzdecode($content);
        }

        return $content !== false ? $content : throw new StoreApiUnavailable('Apple\'s report file is not readable.');
    }

    /**
     * @return list<array{id: string, attributes: array<string, mixed>}>
     *
     * @throws StoreApiUnavailable
     */
    private function get(#[\SensitiveParameter] string $token, string $path): array
    {
        try {
            $response = $this->httpClient->request('GET', self::BASE_URL . $path, [
                'headers' => ['Authorization' => 'Bearer ' . $token],
                'timeout' => 20,
                'max_duration' => 30,
            ]);
            $status = $response->getStatusCode();
            $answer = json_decode($response->getContent(false), true);
        } catch (ExceptionInterface $exception) {
            throw new StoreApiUnavailable('App Store Connect did not answer.', previous: $exception);
        }

        if ($status !== 200 || !is_array($answer) || !is_array($answer['data'] ?? null)) {
            throw new StoreApiUnavailable(sprintf('App Store Connect answered %d for %s.', $status, strtok($path, '?')));
        }

        $items = [];

        foreach ($answer['data'] as $item) {
            if (is_array($item) && is_string($item['id'] ?? null)) {
                /** @var array<string, mixed> $attributes */
                $attributes = is_array($item['attributes'] ?? null) ? $item['attributes'] : [];
                $items[] = ['id' => $item['id'], 'attributes' => $attributes];
            }
        }

        return $items;
    }

    /**
     * @throws StoreApiUnavailable
     */
    private function token(): string
    {
        $now = $this->clock->now()->getTimestamp();

        try {
            return JWT::encode(
                ['iss' => $this->issuerId, 'iat' => $now, 'exp' => $now + 1200, 'aud' => 'appstoreconnect-v1'],
                AppleIntroOfferEligibilitySigner::pem($this->privateKey),
                'ES256',
                $this->keyId,
            );
        } catch (\Throwable $exception) {
            throw new StoreApiUnavailable('The App Store Connect key cannot sign.', previous: $exception);
        }
    }
}
