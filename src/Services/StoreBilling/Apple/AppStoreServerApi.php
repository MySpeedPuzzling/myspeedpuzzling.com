<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\StoreBilling\Apple;

use Firebase\JWT\JWT;
use Psr\Cache\CacheItemPoolInterface;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use SpeedPuzzling\Web\Exceptions\AppStoreTransactionNotFound;
use SpeedPuzzling\Web\Exceptions\StoreApiUnavailable;
use SpeedPuzzling\Web\Value\StoreEnvironment;
use Symfony\Contracts\HttpClient\Exception\ExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * The App Store Server API (H §12.4): authenticated by an ES256 JWT signed with the In-App Purchase key, cached in a
 * cache pool a few minutes under its 20-minute life - never in an instance property (FrankenPHP worker mode, nothing
 * here needs ResetInterface). Domains `api.storekit.apple.com` / `api.storekit-sandbox.apple.com` (Apple's
 * recommendation since 2026-05-05, row A16).
 *
 * Every failure is a StoreApiUnavailable (the caller retries), except Apple's 4040010 "transaction id not found" -
 * AppStoreTransactionNotFound, so the caller can ask the other environment (row A17). Missing credentials = every call
 * fails: nothing is ever decided without the store's answer.
 */
readonly class AppStoreServerApi
{
    public const string PRODUCTION_URL = 'https://api.storekit.apple.com';
    public const string SANDBOX_URL = 'https://api.storekit-sandbox.apple.com';
    private const int TOKEN_LIFETIME_SECONDS = 1200;
    private const int TOKEN_CACHE_SECONDS = 900;
    private const int TRANSACTION_ID_NOT_FOUND = 4040010;

    public function __construct(
        private HttpClientInterface $httpClient,
        private CacheItemPoolInterface $cache,
        private ClockInterface $clock,
        private LoggerInterface $logger,
        private string $keyId,
        private string $issuerId,
        private string $privateKey,
        private string $bundleId,
    ) {
    }

    public function isConfigured(): bool
    {
        return $this->keyId !== '' && $this->issuerId !== '' && $this->privateKey !== '' && $this->bundleId !== '';
    }

    /**
     * Get All Subscription Statuses - "any originalTransactionId, transactionId or appTransactionId" (row A14).
     *
     * @return array<string, mixed>
     *
     * @throws StoreApiUnavailable
     * @throws AppStoreTransactionNotFound
     */
    public function subscriptionStatuses(string $transactionId, StoreEnvironment $environment): array
    {
        return $this->request('GET', '/inApps/v1/subscriptions/' . rawurlencode($transactionId), $environment);
    }

    /**
     * Set App Account Token (row A18): writes our player's token onto a purchase made without one (an offer code, a
     * purchase started on the App Store), so its renewals map by themselves.
     *
     * @throws StoreApiUnavailable
     * @throws AppStoreTransactionNotFound
     */
    public function setAppAccountToken(string $originalTransactionId, string $appAccountToken, StoreEnvironment $environment): void
    {
        $this->request('PUT', '/inApps/v1/transactions/' . rawurlencode($originalTransactionId) . '/appAccountToken', $environment, [
            'appAccountToken' => $appAccountToken,
        ]);
    }

    /**
     * Get Notification History (row A13) - the reconcile cron's catch-up (WP7).
     *
     * @return array<string, mixed>
     *
     * @throws StoreApiUnavailable
     */
    public function notificationHistory(\DateTimeImmutable $from, \DateTimeImmutable $to, StoreEnvironment $environment, null|string $paginationToken = null): array
    {
        $path = '/inApps/v1/notifications/history' . ($paginationToken !== null ? '?paginationToken=' . rawurlencode($paginationToken) : '');

        try {
            return $this->request('POST', $path, $environment, [
                'startDate' => $from->getTimestamp() * 1000,
                'endDate' => $to->getTimestamp() * 1000,
            ]);
        } catch (AppStoreTransactionNotFound $exception) {
            throw new StoreApiUnavailable('Unexpected answer to the notification history.', previous: $exception);
        }
    }

    /**
     * Request a Test Notification - Apple then sends a TEST notification to the configured URL.
     *
     * @return array<string, mixed>
     *
     * @throws StoreApiUnavailable
     */
    public function requestTestNotification(StoreEnvironment $environment): array
    {
        try {
            return $this->request('POST', '/inApps/v1/notifications/test', $environment);
        } catch (AppStoreTransactionNotFound $exception) {
            throw new StoreApiUnavailable('Unexpected answer to the test notification request.', previous: $exception);
        }
    }

    /**
     * @param null|array<string, mixed> $body
     * @return array<string, mixed>
     *
     * @throws StoreApiUnavailable
     * @throws AppStoreTransactionNotFound
     */
    private function request(string $method, string $path, StoreEnvironment $environment, null|array $body = null): array
    {
        if ($this->isConfigured() === false) {
            throw new StoreApiUnavailable('The App Store Server API is not configured.');
        }

        $baseUrl = $environment === StoreEnvironment::Production ? self::PRODUCTION_URL : self::SANDBOX_URL;
        $options = [
            'headers' => ['Authorization' => 'Bearer ' . $this->token()],
            'timeout' => 10,
            'max_duration' => 15,
        ];

        if ($body !== null) {
            $options['json'] = $body;
        }

        try {
            $response = $this->httpClient->request($method, $baseUrl . $path, $options);
            $status = $response->getStatusCode();
            $content = $response->getContent(false);
        } catch (ExceptionInterface $exception) {
            throw new StoreApiUnavailable('The App Store Server API did not answer.', previous: $exception);
        }

        $decoded = $content === '' ? [] : json_decode($content, true, 64, JSON_BIGINT_AS_STRING);

        if ($status >= 200 && $status < 300) {
            if (!is_array($decoded)) {
                throw new StoreApiUnavailable('The App Store Server API answered no JSON.');
            }

            /** @var array<string, mixed> $decoded */
            return $decoded;
        }

        $errorCode = is_array($decoded) ? ($decoded['errorCode'] ?? null) : null;

        if ($status === 404 && $errorCode === self::TRANSACTION_ID_NOT_FOUND) {
            throw new AppStoreTransactionNotFound();
        }

        if ($status === 401) {
            // Our key or JWT is wrong - nothing will work until a person fixes the configuration
            $this->logger->warning('App Store Server API refused our credentials', [
                'path' => $path,
                'environment' => $environment->value,
            ]);
        }

        throw new StoreApiUnavailable(sprintf('The App Store Server API answered %d (error code %s).', $status, is_scalar($errorCode) ? (string) $errorCode : '-'));
    }

    /**
     * @throws StoreApiUnavailable
     */
    private function token(): string
    {
        $item = $this->cache->getItem('app_store_server_api_token_' . hash('xxh128', $this->keyId . $this->issuerId . $this->bundleId));

        if ($item->isHit() && is_string($item->get())) {
            return $item->get();
        }

        $now = $this->clock->now()->getTimestamp();

        try {
            $token = JWT::encode([
                'iss' => $this->issuerId,
                'iat' => $now,
                'exp' => $now + self::TOKEN_LIFETIME_SECONDS,
                'aud' => 'appstoreconnect-v1',
                'bid' => $this->bundleId,
            ], AppleIntroOfferEligibilitySigner::pem($this->privateKey), 'ES256', $this->keyId);
        } catch (\Throwable $exception) {
            throw new StoreApiUnavailable('The In-App Purchase key cannot sign.', previous: $exception);
        }

        $item->set($token);
        $item->expiresAfter(self::TOKEN_CACHE_SECONDS);
        $this->cache->save($item);

        return $token;
    }
}
