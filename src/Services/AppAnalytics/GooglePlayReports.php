<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\AppAnalytics;

use DateTimeImmutable;
use Firebase\JWT\JWT;
use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Exceptions\StoreApiUnavailable;
use SpeedPuzzling\Web\Value\AppMetric;
use SpeedPuzzling\Web\Value\ClientDevice;
use SpeedPuzzling\Web\Value\StoreReportRows;
use SpeedPuzzling\Web\Value\StoreStatistic;
use Symfony\Contracts\HttpClient\Exception\ExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * Play Console's daily statistics (docs/features/activity-analytics.md "Store numbers"): monthly CSV files in the
 * developer account's private Cloud Storage bucket, rewritten as the days come in. Read with the `play-api` service
 * account, which Play Console lets in once it may "View app information" of the whole account.
 *
 * Its token has another scope than the billing calls', so it is never shared with GooglePlayDeveloperApi's cache.
 */
readonly class GooglePlayReports
{
    private const string SCOPE = 'https://www.googleapis.com/auth/devstorage.read_only';
    private const string TOKEN_URI = 'https://oauth2.googleapis.com/token';
    private const string STORAGE_URL = 'https://storage.googleapis.com/storage/v1/b/';

    public function __construct(
        private HttpClientInterface $httpClient,
        private ClockInterface $clock,
        private string $bucket,
        private string $packageName,
        private string $serviceAccountJson,
    ) {
    }

    public function isConfigured(): bool
    {
        return $this->bucket !== '' && $this->packageName !== '' && $this->serviceAccountJson !== '';
    }

    /**
     * Whole months - a file holds one - from the one of `$from` to this one.
     *
     * @return list<StoreStatistic>
     *
     * @throws StoreApiUnavailable
     */
    public function since(DateTimeImmutable $from): array
    {
        $token = $this->accessToken();
        $statistics = [];
        $now = $this->clock->now();

        for ($month = $from->modify('first day of this month'); $month->format('Ym') <= $now->format('Ym'); $month = $month->modify('+1 month')) {
            $installs = $this->file($token, 'installs', $month, 'country');
            $visitors = $this->file($token, 'store_performance', $month, 'country');
            $campaigns = $this->file($token, 'store_performance', $month, 'traffic_source');
            $ratings = $this->file($token, 'ratings', $month, 'overview');

            $statistics = [
                ...$statistics,
                ...$installs?->sum(AppMetric::StoreInstalls, ClientDevice::AndroidApp, 'daily user installs') ?? [],
                ...$installs?->sum(AppMetric::StoreUninstalls, ClientDevice::AndroidApp, 'daily user uninstalls') ?? [],
                ...$visitors?->sum(AppMetric::StorePageViews, ClientDevice::AndroidApp, 'store listing visitors') ?? [],
                ...$campaigns?->sum(AppMetric::StoreCampaignInstalls, ClientDevice::AndroidApp, 'store listing acquisitions', segmentColumn: 'utm campaign') ?? [],
                ...self::ratings($ratings),
            ];
        }

        return $statistics;
    }

    /**
     * @return list<StoreStatistic>
     */
    private static function ratings(null|StoreReportRows $file): array
    {
        $statistics = [];

        foreach ($file->rows ?? [] as $row) {
            $average = $row['total average rating'] ?? '';

            if (preg_match('~^\d{4}-\d{2}-\d{2}$~', $row['date'] ?? '') === 1 && is_numeric($average)) {
                // By day: one row each in the overview, the last one wins
                $statistics[$row['date']] = new StoreStatistic($row['date'], AppMetric::StoreRating, ClientDevice::AndroidApp, (int) round((float) $average * 100));
            }
        }

        return array_values($statistics);
    }

    /**
     * Null when there is none: a young month, an app nobody rated yet.
     *
     * @throws StoreApiUnavailable
     */
    private function file(#[\SensitiveParameter] string $token, string $report, DateTimeImmutable $month, string $dimension): null|StoreReportRows
    {
        $name = sprintf('stats/%1$s/%1$s_%2$s_%3$s_%4$s.csv', $report, $this->packageName, $month->format('Ym'), $dimension);

        try {
            $response = $this->httpClient->request('GET', self::STORAGE_URL . rawurlencode($this->bucket) . '/o/' . rawurlencode($name) . '?alt=media', [
                'headers' => ['Authorization' => 'Bearer ' . $token],
                'timeout' => 20,
                'max_duration' => 60,
            ]);
            $status = $response->getStatusCode();
            $content = $response->getContent(false);
        } catch (ExceptionInterface $exception) {
            throw new StoreApiUnavailable('Play Console\'s reports bucket did not answer.', previous: $exception);
        }

        if ($status === 404) {
            return null;
        }

        if ($status !== 200) {
            throw new StoreApiUnavailable(sprintf('Play Console\'s reports bucket answered %d for %s.', $status, $name));
        }

        return StoreReportRows::parse($content, ',');
    }

    /**
     * @throws StoreApiUnavailable
     */
    private function accessToken(): string
    {
        $account = json_decode($this->serviceAccountJson, true);
        $email = is_array($account) ? ($account['client_email'] ?? null) : null;
        $privateKey = is_array($account) ? ($account['private_key'] ?? null) : null;

        if (!is_string($email) || !is_string($privateKey)) {
            throw new StoreApiUnavailable('The Google Play service account is not configured.');
        }

        $now = $this->clock->now()->getTimestamp();

        try {
            $assertion = JWT::encode(['iss' => $email, 'scope' => self::SCOPE, 'aud' => self::TOKEN_URI, 'iat' => $now, 'exp' => $now + 3600], $privateKey, 'RS256');
            $response = $this->httpClient->request('POST', self::TOKEN_URI, [
                'body' => ['grant_type' => 'urn:ietf:params:oauth:grant-type:jwt-bearer', 'assertion' => $assertion],
                'timeout' => 10,
            ]);
            $token = json_decode($response->getContent(), true);
        } catch (\Throwable $exception) {
            throw new StoreApiUnavailable('Could not get a Google access token for the reports.', previous: $exception);
        }

        $accessToken = is_array($token) ? ($token['access_token'] ?? null) : null;

        return is_string($accessToken) && $accessToken !== '' ? $accessToken : throw new StoreApiUnavailable('Google answered no access token for the reports.');
    }
}
