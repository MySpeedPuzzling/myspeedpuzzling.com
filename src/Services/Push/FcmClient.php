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
use Symfony\Contracts\HttpClient\Exception\ServerExceptionInterface;
use Symfony\Contracts\HttpClient\Exception\TransportExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Symfony\Contracts\HttpClient\ResponseInterface;

/**
 * Firebase Cloud Messaging HTTP v1 (docs/features/mobile-apps/push-notifications.md): an OAuth2 access token from the
 * service account (RS256 JWT bearer grant, an hour long, kept for 50 minutes), then one messages:send per device.
 * Android only - the iOS app talks to APNs directly.
 */
final readonly class FcmClient
{
    private const string SCOPE = 'https://www.googleapis.com/auth/firebase.messaging';

    public function __construct(
        private HttpClientInterface $httpClient,
        private PushCredentials $credentials,
        private CacheInterface $pushProviderTokenCache,
        private ClockInterface $clock,
        private LoggerInterface $logger,
        // The hosts - other only in the test of what reaches the logs (PushTokensNeverLoggedTest)
        private string $fcmUrl = 'https://fcm.googleapis.com',
        private null|string $tokenUrl = null,
    ) {
    }

    public function send(string $token, PushMessage $message, DateTimeImmutable $expiresAt, string $deviceId): PushDeliveryResult
    {
        return $this->deliver($token, $deviceId, self::message($token, $message, $this->secondsUntil($expiresAt)));
    }

    /**
     * A card on the lock screen: the app draws it (docs/features/mobile-apps/lock-screen.md "Tokens")
     */
    public function sendLiveCard(string $token, LiveCardPush $push, DateTimeImmutable $expiresAt, string $deviceId): PushDeliveryResult
    {
        return $this->sendLiveCards([$deviceId => new LiveCardDelivery($token, PushEnvironment::Production, $push)], $expiresAt)[$deviceId];
    }

    /**
     * Side by side: all requests are on their way before the first answer is read
     *
     * @param array<string, LiveCardDelivery> $deliveries by the device's id
     * @return array<string, PushDeliveryResult> by the same ids
     */
    public function sendLiveCards(array $deliveries, DateTimeImmutable $expiresAt): array
    {
        $requests = [];

        foreach ($deliveries as $deviceId => $delivery) {
            $requests[$deviceId] = $this->request($delivery->token, $deviceId, self::liveCardMessage($delivery->token, $delivery->push, $this->secondsUntil($expiresAt)));
        }

        $results = [];

        foreach ($requests as $deviceId => $request) {
            $results[$deviceId] = $request instanceof PushDeliveryResult ? $request : $this->resultOf($request, $deliveries[$deviceId]->token, $deviceId);
        }

        return $results;
    }

    /**
     * @param array<string, mixed> $message
     */
    private function deliver(string $token, string $deviceId, array $message): PushDeliveryResult
    {
        $request = $this->request($token, $deviceId, $message);

        return $request instanceof PushDeliveryResult ? $request : $this->resultOf($request, $token, $deviceId);
    }

    /**
     * @param array<string, mixed> $message
     */
    private function request(string $token, string $deviceId, array $message): ResponseInterface|PushDeliveryResult
    {
        $account = $this->credentials->fcmServiceAccount;

        if ($account === null) {
            return PushDeliveryResult::NotConfigured;
        }

        try {
            $accessToken = $this->accessToken($account);
        } catch (TransportExceptionInterface | ServerExceptionInterface $exception) {
            $this->logger->info('FCM access token request failed', self::context($deviceId, $token, $exception));

            return PushDeliveryResult::Transient;
        } catch (\Throwable $exception) {
            // The service account is refused (revoked key, wrong project) - a person must look
            $this->logger->warning('FCM access token refused', self::context($deviceId, $token, $exception));

            return PushDeliveryResult::Refused;
        }

        try {
            return $this->httpClient->request(
                'POST',
                $this->fcmUrl . '/v1/projects/' . rawurlencode($account['project_id']) . '/messages:send',
                [
                    'timeout' => 10,
                    'max_duration' => 20,
                    'auth_bearer' => $accessToken,
                    'json' => ['message' => $message],
                ],
            );
        } catch (\Throwable $exception) {
            $this->logger->info('FCM request failed', self::context($deviceId, $token, $exception));

            return PushDeliveryResult::Transient;
        }
    }

    private function resultOf(ResponseInterface $response, string $token, string $deviceId): PushDeliveryResult
    {
        try {
            $status = $response->getStatusCode();
            $body = $status === 200 ? [] : $response->toArray(false);
        } catch (TransportExceptionInterface $exception) {
            $this->logger->info('FCM request failed', self::context($deviceId, $token, $exception));

            return PushDeliveryResult::Transient;
        } catch (\Throwable $exception) {
            $this->logger->info('FCM answered something unreadable', self::context($deviceId, $token, $exception));

            return PushDeliveryResult::Transient;
        }

        if ($status === 200) {
            return PushDeliveryResult::Delivered;
        }

        $error = is_array($body['error'] ?? null) ? $body['error'] : [];
        $errorStatus = is_string($error['status'] ?? null) ? $error['status'] : 'unknown';
        $errorCode = self::fcmErrorCode($error);
        $errorMessage = is_string($error['message'] ?? null) ? $error['message'] : '';

        // UNREGISTERED: the app is gone or the token expired. INVALID_ARGUMENT covers a bad message field too, so it
        // counts only when Google says it is the registration token - a payload bug must never wipe all phones
        $tokenRefused = $status === 400 && $errorStatus === 'INVALID_ARGUMENT' && stripos($errorMessage, 'registration token') !== false;

        // A bare 404 without UNREGISTERED is a wrong URL or project - never a reason to remove a phone
        if ($errorCode === 'UNREGISTERED' || $tokenRefused) {
            $this->logger->info('FCM: dead device token', ['device' => $deviceId, 'status' => $status, 'reason' => $errorCode ?? $errorStatus]);

            return PushDeliveryResult::DeadToken;
        }

        if ($status === 429 || $status >= 500) {
            $this->logger->info('FCM busy', ['device' => $deviceId, 'status' => $status, 'reason' => $errorCode ?? $errorStatus]);

            return PushDeliveryResult::Transient;
        }

        if ($status === 401) {
            $this->pushProviderTokenCache->delete($this->cacheKey($this->credentials->fcmServiceAccount['client_email'] ?? ''));
        }

        $this->logger->warning('FCM refused a push', ['device' => $deviceId, 'status' => $status, 'reason' => $errorCode ?? $errorStatus]);

        return PushDeliveryResult::Refused;
    }

    /**
     * A notification message the system shows when the app is in the background, with the tap target as data (the app
     * reads `path` / `tab` from the tap's intent) and the category's channel.
     *
     * @return array<string, mixed>
     */
    public static function message(string $token, PushMessage $message, int $ttlSeconds): array
    {
        return [
            'token' => $token,
            'notification' => [
                'title' => $message->title,
                'body' => $message->body,
            ],
            'data' => [
                'path' => $message->path,
                'tab' => $message->tab(),
                'category' => $message->category->value,
                'thread' => $message->threadId,
            ],
            'android' => [
                'priority' => 'high',
                'ttl' => $ttlSeconds . 's',
                'collapse_key' => substr($message->threadId, 0, 64),
                'notification' => [
                    'channel_id' => $message->category->androidChannel(),
                    // A newer push of the same thread replaces the shown one
                    'tag' => $message->threadId,
                    'click_action' => 'com.myspeedpuzzling.app.OPEN_PUSH',
                ],
            ],
        ];
    }

    /**
     * Data only: with a `notification` the system would show that one itself and not wake the app. One key with JSON text -
     * the values of `data` are strings.
     *
     * @return array<string, mixed>
     */
    public static function liveCardMessage(string $token, LiveCardPush $push, int $ttlSeconds): array
    {
        $said = $push->event === LiveCardEvent::End
            ? ['event' => $push->event->value, 'id' => $push->card->id, 'rev' => $push->card->rev]
            : ['event' => $push->event->value, 'card' => $push->card];

        return [
            'token' => $token,
            'data' => [
                'live_card' => json_encode($said, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            ],
            'android' => [
                // A count may wait until a sleeping phone wakes up
                'priority' => $push->isUrgent ? 'high' : 'normal',
                'ttl' => $ttlSeconds . 's',
                // A phone that was offline gets only the newest
                'collapse_key' => $push->card->id,
            ],
        ];
    }

    private function secondsUntil(DateTimeImmutable $expiresAt): int
    {
        return max(0, $expiresAt->getTimestamp() - $this->clock->now()->getTimestamp());
    }

    /**
     * @param array<mixed> $error
     */
    private static function fcmErrorCode(array $error): null|string
    {
        $details = is_array($error['details'] ?? null) ? $error['details'] : [];

        foreach ($details as $detail) {
            if (is_array($detail) && is_string($detail['errorCode'] ?? null)) {
                return $detail['errorCode'];
            }
        }

        return null;
    }

    /**
     * @param array{project_id: string, client_email: string, private_key: string, token_uri: string} $account
     */
    private function accessToken(array $account): string
    {
        return $this->pushProviderTokenCache->get($this->cacheKey($account['client_email']), function (ItemInterface $item) use ($account): string {
            $now = $this->clock->now()->getTimestamp();
            $assertion = JWT::encode([
                'iss' => $account['client_email'],
                'scope' => self::SCOPE,
                'aud' => $account['token_uri'],
                'iat' => $now,
                'exp' => $now + 3600,
            ], $account['private_key'], 'RS256');

            $answer = $this->httpClient->request('POST', $this->tokenUrl ?? $account['token_uri'], [
                'timeout' => 10,
                'body' => [
                    'grant_type' => 'urn:ietf:params:oauth:grant-type:jwt-bearer',
                    'assertion' => $assertion,
                ],
            ])->toArray();

            $accessToken = $answer['access_token'] ?? null;

            if (!is_string($accessToken) || $accessToken === '') {
                throw new \RuntimeException('Google answered no access token for the FCM service account');
            }

            $expiresIn = is_int($answer['expires_in'] ?? null) ? $answer['expires_in'] : 3600;
            $item->expiresAfter(max(60, min(50 * 60, $expiresIn - 300)));

            return $accessToken;
        });
    }

    private function cacheKey(string $clientEmail): string
    {
        return 'fcm_token_' . md5($clientEmail);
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
