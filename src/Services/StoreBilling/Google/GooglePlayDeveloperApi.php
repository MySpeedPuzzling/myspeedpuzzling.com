<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\StoreBilling\Google;

use Firebase\JWT\JWT;
use Psr\Cache\CacheItemPoolInterface;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use SpeedPuzzling\Web\Exceptions\StoreApiUnavailable;
use SpeedPuzzling\Web\Exceptions\StorePurchaseGone;
use Symfony\Contracts\HttpClient\Exception\ExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * The Google Play Developer API calls of in-app billing (H §12.3 - §12.6, §17): `purchases.subscriptionsv2` get /
 * cancel / revoke and `purchases.subscriptions.acknowledge` (v1, not deprecated - row G4). Authenticated as the
 * `play-api` service account: an RS256 JWT exchanged for an OAuth access token, cached in a cache pool a few minutes
 * under its expiry - never in an instance property (worker mode, nothing to reset).
 *
 * Every failure is a StoreApiUnavailable; missing credentials = every call fails.
 */
readonly class GooglePlayDeveloperApi
{
    public const string BASE_URL = 'https://androidpublisher.googleapis.com/androidpublisher/v3/applications/';
    private const string SCOPE = 'https://www.googleapis.com/auth/androidpublisher';
    private const string DEFAULT_TOKEN_URI = 'https://oauth2.googleapis.com/token';

    public function __construct(
        private HttpClientInterface $httpClient,
        private CacheItemPoolInterface $cache,
        private ClockInterface $clock,
        private LoggerInterface $logger,
        private string $packageName,
        private string $serviceAccountJson,
    ) {
    }

    /**
     * @return array<string, mixed>
     *
     * @throws StoreApiUnavailable
     * @throws StorePurchaseGone Google does not know the token (400 / 404) or it expired over 60 days ago (410)
     */
    public function subscription(string $purchaseToken): array
    {
        return $this->request('GET', $this->path('purchases/subscriptionsv2/tokens/' . rawurlencode($purchaseToken)), goneOnNotFound: true);
    }

    /**
     * The server acknowledges, never the app (H §12.6): a purchase not acknowledged within 3 days is refunded by Google.
     *
     * @throws StoreApiUnavailable
     */
    public function acknowledge(string $productId, string $purchaseToken): void
    {
        $this->request('POST', $this->path('purchases/subscriptions/' . rawurlencode($productId) . '/tokens/' . rawurlencode($purchaseToken) . ':acknowledge'), []);
    }

    /**
     * Revoke with a full refund at once - a purchase we will not honour (bought next to a living Stripe subscription):
     * "don't wait for the acknowledgment window to expire; withhold acknowledgment and immediately revoke and refund"
     * (H §12.6).
     *
     * @throws StoreApiUnavailable
     */
    public function revokeWithFullRefund(string $purchaseToken): void
    {
        $this->request('POST', $this->path('purchases/subscriptionsv2/tokens/' . rawurlencode($purchaseToken) . ':revoke'), [
            'revocationContext' => ['fullRefund' => new \stdClass()],
        ]);
    }

    /**
     * Stop the renewals - the paid period runs out, no refund (account deletion, H §17: DEVELOPER_REQUESTED_STOP_PAYMENTS,
     * "cannot be restored").
     *
     * @throws StoreApiUnavailable
     */
    public function cancel(string $purchaseToken): void
    {
        $this->request('POST', $this->path('purchases/subscriptionsv2/tokens/' . rawurlencode($purchaseToken) . ':cancel'), [
            'cancellationContext' => ['cancellationType' => 'DEVELOPER_REQUESTED_STOP_PAYMENTS'],
        ]);
    }

    private function path(string $resource): string
    {
        return self::BASE_URL . rawurlencode($this->packageName) . '/' . $resource;
    }

    /**
     * @param null|array<string, mixed> $body
     * @return array<string, mixed>
     *
     * @throws StoreApiUnavailable
     */
    private function request(string $method, string $url, null|array $body = null, bool $goneOnNotFound = false): array
    {
        if ($this->packageName === '') {
            throw new StoreApiUnavailable('The Google Play package name is not configured.');
        }

        $options = [
            'headers' => ['Authorization' => 'Bearer ' . $this->accessToken()],
            'timeout' => 10,
            'max_duration' => 15,
        ];

        if ($body !== null) {
            $options['json'] = $body;
        }

        try {
            $response = $this->httpClient->request($method, $url, $options);
            $status = $response->getStatusCode();
            $content = $response->getContent(false);
        } catch (ExceptionInterface $exception) {
            throw new StoreApiUnavailable('The Google Play Developer API did not answer.', previous: $exception);
        }

        if ($status === 401 || $status === 403) {
            $this->logger->warning('Google Play Developer API refused our service account', ['status' => $status]);
        }

        if ($goneOnNotFound && in_array($status, [400, 404, 410], true)) {
            throw new StorePurchaseGone(sprintf('The Google Play Developer API answered %d for the purchase token.', $status));
        }

        if ($status < 200 || $status >= 300) {
            throw new StoreApiUnavailable(sprintf('The Google Play Developer API answered %d.', $status));
        }

        $decoded = $content === '' ? [] : json_decode($content, true, 64, JSON_BIGINT_AS_STRING);

        if (!is_array($decoded)) {
            throw new StoreApiUnavailable('The Google Play Developer API answered no JSON.');
        }

        /** @var array<string, mixed> $decoded */
        return $decoded;
    }

    /**
     * @throws StoreApiUnavailable
     */
    private function accessToken(): string
    {
        $account = json_decode($this->serviceAccountJson, true);
        $email = is_array($account) ? ($account['client_email'] ?? null) : null;
        $privateKey = is_array($account) ? ($account['private_key'] ?? null) : null;
        $tokenUri = is_array($account) && is_string($account['token_uri'] ?? null) ? $account['token_uri'] : self::DEFAULT_TOKEN_URI;

        if (!is_string($email) || $email === '' || !is_string($privateKey) || $privateKey === '') {
            throw new StoreApiUnavailable('The Google Play service account is not configured.');
        }

        $item = $this->cache->getItem('google_play_access_token_' . hash('xxh128', $email));

        if ($item->isHit() && is_string($item->get())) {
            return $item->get();
        }

        $now = $this->clock->now()->getTimestamp();

        try {
            $assertion = JWT::encode([
                'iss' => $email,
                'scope' => self::SCOPE,
                'aud' => $tokenUri,
                'iat' => $now,
                'exp' => $now + 3600,
            ], $privateKey, 'RS256');

            $response = $this->httpClient->request('POST', $tokenUri, [
                'body' => [
                    'grant_type' => 'urn:ietf:params:oauth:grant-type:jwt-bearer',
                    'assertion' => $assertion,
                ],
                'timeout' => 10,
            ]);
            $status = $response->getStatusCode();
            $token = json_decode($response->getContent(false), true);
        } catch (\Throwable $exception) {
            throw new StoreApiUnavailable('Could not get a Google access token.', previous: $exception);
        }

        $accessToken = is_array($token) ? ($token['access_token'] ?? null) : null;

        if ($status !== 200 || !is_string($accessToken) || $accessToken === '') {
            $this->logger->warning('Google refused the Play service account token request', ['status' => $status]);

            throw new StoreApiUnavailable('Google refused the access token request.');
        }

        $expiresIn = $token['expires_in'] ?? null;
        $expiresIn = is_int($expiresIn) ? $expiresIn : 3600;
        $item->set($accessToken);
        $item->expiresAfter(max(60, $expiresIn - 300));
        $this->cache->save($item);

        return $accessToken;
    }
}
