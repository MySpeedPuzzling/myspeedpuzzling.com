<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\Push;

use DateTimeImmutable;
use Firebase\JWT\JWT;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use SpeedPuzzling\Web\Value\LiveCardDelivery;
use SpeedPuzzling\Web\Value\LiveCardEvent;
use SpeedPuzzling\Web\Value\LiveCardPush;
use SpeedPuzzling\Web\Value\PushEnvironment;
use SpeedPuzzling\Web\Value\PushMessage;
use Symfony\Contracts\Cache\CacheInterface;
use Symfony\Contracts\Cache\ItemInterface;
use Symfony\Contracts\HttpClient\Exception\TransportExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Symfony\Contracts\HttpClient\ResponseInterface;

/**
 * Apple Push Notification service, token-based (docs/features/mobile-apps/push-notifications.md): an ES256 JWT signed
 * with the team's .p8 key - Apple wants it renewed at most every 20 and at least every 60 minutes, so it is kept for 50.
 * HTTP/2 only (curl). The device's environment picks the endpoint: Debug builds hold sandbox tokens.
 */
final readonly class ApnsClient
{
    private const string PRODUCTION = 'https://api.push.apple.com';
    private const string SANDBOX = 'https://api.sandbox.push.apple.com';

    // 410 or one of these reasons: the token will never work again. Not DeviceTokenNotForTopic: every device answers that
    // when APNS_TOPIC is wrong - a configuration error must never wipe all phones
    private const array DEAD_TOKEN_REASONS = ['BadDeviceToken', 'Unregistered', 'ExpiredToken'];

    public function __construct(
        private HttpClientInterface $httpClient,
        private PushCredentials $credentials,
        private CacheInterface $pushProviderTokenCache,
        private ClockInterface $clock,
        private LoggerInterface $logger,
        // The hosts - other only in the test of what reaches the logs (PushTokensNeverLoggedTest)
        private string $productionUrl = self::PRODUCTION,
        private string $sandboxUrl = self::SANDBOX,
    ) {
    }

    public function send(string $token, PushEnvironment $environment, PushMessage $message, DateTimeImmutable $expiresAt, string $deviceId, null|int $iconNumber = null): PushDeliveryResult
    {
        return $this->deliver($token, $environment, $deviceId, [
            'apns-topic' => $this->credentials->apnsTopic,
            'apns-push-type' => 'alert',
            'apns-priority' => '10',
            'apns-expiration' => (string) $expiresAt->getTimestamp(),
            // At most 64 bytes; a newer push with the same id replaces the shown one
            'apns-collapse-id' => substr($message->threadId, 0, 64),
        ], self::payload($message, $iconNumber));
    }

    /**
     * A card on the lock screen (a Live Activity, docs/features/mobile-apps/lock-screen.md "Tokens"): $token is the card's own, or
     * for a start the phone's that starts cards - never the phone's push token
     */
    public function sendLiveCard(string $token, PushEnvironment $environment, LiveCardPush $push, DateTimeImmutable $expiresAt, string $tokenId): PushDeliveryResult
    {
        return $this->sendLiveCards([$tokenId => new LiveCardDelivery($token, $environment, $push)], $expiresAt)[$tokenId];
    }

    /**
     * Side by side over one connection: all requests are on their way before the first answer is read
     *
     * @param array<string, LiveCardDelivery> $deliveries by the id of the token's row
     * @return array<string, PushDeliveryResult> by the same ids
     */
    public function sendLiveCards(array $deliveries, DateTimeImmutable $expiresAt): array
    {
        $requests = [];

        foreach ($deliveries as $tokenId => $delivery) {
            $requests[$tokenId] = $this->request($delivery->token, $delivery->environment, $tokenId, [
                'apns-topic' => $this->credentials->apnsTopic . '.push-type.liveactivity',
                'apns-push-type' => 'liveactivity',
                'apns-priority' => $delivery->push->isUrgent ? '10' : '5',
                'apns-expiration' => (string) $expiresAt->getTimestamp(),
            ], self::liveCardPayload($delivery->push, $this->clock->now()));
        }

        $results = [];

        foreach ($requests as $tokenId => $request) {
            $results[$tokenId] = $request instanceof PushDeliveryResult ? $request : $this->resultOf($request, $deliveries[$tokenId]->token, $tokenId);
        }

        return $results;
    }

    /**
     * @param array<string, string> $headers
     * @param array<string, mixed> $payload
     */
    private function deliver(string $token, PushEnvironment $environment, string $deviceId, array $headers, array $payload): PushDeliveryResult
    {
        $request = $this->request($token, $environment, $deviceId, $headers, $payload);

        return $request instanceof PushDeliveryResult ? $request : $this->resultOf($request, $token, $deviceId);
    }

    /**
     * @param array<string, string> $headers
     * @param array<string, mixed> $payload
     */
    private function request(string $token, PushEnvironment $environment, string $deviceId, array $headers, array $payload): ResponseInterface|PushDeliveryResult
    {
        if ($this->credentials->hasApns() === false) {
            return PushDeliveryResult::NotConfigured;
        }

        $url = ($environment === PushEnvironment::Sandbox ? $this->sandboxUrl : $this->productionUrl) . '/3/device/' . rawurlencode($token);

        try {
            return $this->httpClient->request('POST', $url, [
                'http_version' => '2.0',
                'timeout' => 10,
                'max_duration' => 20,
                'headers' => [
                    'authorization' => 'bearer ' . $this->providerToken(),
                    ...$headers,
                ],
                'json' => $payload,
            ]);
        } catch (\Throwable $exception) {
            $this->logger->info('APNs request failed', self::context($deviceId, $token, $exception));

            return PushDeliveryResult::Transient;
        }
    }

    private function resultOf(ResponseInterface $response, string $token, string $deviceId): PushDeliveryResult
    {
        try {
            $status = $response->getStatusCode();
            $body = $status === 200 ? [] : $response->toArray(false);
        } catch (TransportExceptionInterface $exception) {
            $this->logger->info('APNs request failed', self::context($deviceId, $token, $exception));

            return PushDeliveryResult::Transient;
        } catch (\Throwable $exception) {
            // An answer that is no JSON
            $this->logger->info('APNs answered something unreadable', self::context($deviceId, $token, $exception));

            return PushDeliveryResult::Transient;
        }

        if ($status === 200) {
            return PushDeliveryResult::Delivered;
        }

        $reason = is_string($body['reason'] ?? null) ? $body['reason'] : 'unknown';

        if ($status === 410 || in_array($reason, self::DEAD_TOKEN_REASONS, true)) {
            $this->logger->info('APNs: dead device token', ['device' => $deviceId, 'status' => $status, 'reason' => $reason]);

            return PushDeliveryResult::DeadToken;
        }

        if ($status === 429 || $status >= 500) {
            $this->logger->info('APNs busy', ['device' => $deviceId, 'status' => $status, 'reason' => $reason]);

            return PushDeliveryResult::Transient;
        }

        if ($status === 403 && $reason === 'ExpiredProviderToken') {
            // A fresh JWT on the next try. Not on InvalidProviderToken: a wrong key stays wrong, and a new JWT for every
            // push would run into TooManyProviderTokenUpdates
            $this->pushProviderTokenCache->delete($this->cacheKey());
        }

        $this->logger->warning('APNs refused a push', ['device' => $deviceId, 'status' => $status, 'reason' => $reason]);

        return PushDeliveryResult::Refused;
    }

    /**
     * What the phone gets: the alert, the thread it groups under, and where a tap leads (the shells read `path`/`tab`).
     * `badge` = the number on the app's icon, only where IconNumber has one (0 takes it away).
     *
     * @return array<string, mixed>
     */
    public static function payload(PushMessage $message, null|int $iconNumber = null): array
    {
        return [
            'aps' => [
                'alert' => [
                    'title' => $message->title,
                    'body' => $message->body,
                ],
                'sound' => 'default',
                'thread-id' => $message->threadId,
                ...($iconNumber !== null ? ['badge' => $iconNumber] : []),
            ],
            'path' => $message->path,
            'tab' => $message->tab(),
            'category' => $message->category->value,
        ];
    }

    /**
     * Apple takes the newest `timestamp` and drops what comes late. The names of a start are fixed for good: an installed app
     * knows no others.
     *
     * @return array<string, mixed>
     */
    public static function liveCardPayload(LiveCardPush $push, DateTimeImmutable $now): array
    {
        return [
            'aps' => [
                'timestamp' => $now->getTimestamp(),
                'event' => $push->event->value,
                'content-state' => $push->card,
                ...($push->alertTitle !== null && $push->alertBody !== null
                    ? ['alert' => ['title' => $push->alertTitle, 'body' => $push->alertBody, ...($push->hasSound ? ['sound' => 'default'] : [])]]
                    : []),
                ...match ($push->event) {
                    LiveCardEvent::Start => [
                        'attributes-type' => 'LiveCardAttributes',
                        'attributes' => ['id' => $push->card->id, 'kind' => $push->card->kind],
                        // iOS 18 gives a card started by a push its own token only when asked
                        'input-push-token' => 1,
                    ],
                    LiveCardEvent::Update => [],
                    // At once: without it an ended card stays for up to four hours
                    LiveCardEvent::End => ['dismissal-date' => $now->getTimestamp()],
                },
            ],
        ];
    }

    private function providerToken(): string
    {
        return $this->pushProviderTokenCache->get($this->cacheKey(), function (ItemInterface $item): string {
            $item->expiresAfter(50 * 60);

            return JWT::encode(
                ['iss' => $this->credentials->apnsTeamId, 'iat' => $this->clock->now()->getTimestamp()],
                $this->credentials->apnsPrivateKey,
                'ES256',
                $this->credentials->apnsKeyId,
            );
        });
    }

    private function cacheKey(): string
    {
        return 'apns_jwt_' . $this->credentials->apnsKeyId;
    }

    /**
     * Never the exception object itself: a transport error's message carries the request URL, and an APNs URL ends in
     * the device token (the token must never reach a log or Sentry)
     *
     * @return array<string, string>
     */
    private static function context(string $deviceId, string $token, \Throwable $exception): array
    {
        return [
            'device' => $deviceId,
            'error_class' => $exception::class,
            'error' => str_replace([$token, rawurlencode($token)], '<token>', $exception->getMessage()),
        ];
    }
}
