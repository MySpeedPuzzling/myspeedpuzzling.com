<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\Sentry;

use Sentry\Breadcrumb;
use Sentry\Event;

/**
 * No phone's push token reaches Sentry (docs/features/mobile-apps/push-notifications.md). A token is a long-lived
 * address of one phone: whoever holds it and our provider key can send to it.
 *
 * - **`/native/push/*`, `/native/live-card/*`** (a lock screen card's token is as good as a push token)**:** the body's `token` (a raw body as a whole) - the SDK attaches the request body to every event.
 * - **Anywhere in text:** an APNs URL `/3/device/<hex>`, a bare APNs token (64 hex characters or more; a card's
 *   are longer than a phone's, and the secret of the app's own calls and its hash have 64) and an FCM
 *   registration token (`…:APA91…`) in exception values, the message and breadcrumbs (messages and data) - a database
 *   error quotes its parameters, an HTTP client's log line its URL.
 *
 * Runs in `before_send` / `before_send_transaction` (SentryBeforeSend) and `before_breadcrumb`.
 */
final readonly class PushTokenSentryScrubber
{
    public const string WITHHELD = '[push token]';

    private const array TOKEN_PATHS = ['/native/push/', '/native/live-card/'];

    private const array PATTERNS = [
        // APNs: the device URL, then a bare token
        '~/3/device/[0-9a-fA-F]+~' => '/3/device/' . self::WITHHELD,
        '~\b[0-9a-fA-F]{64,}\b~' => self::WITHHELD,
        // FCM registration token: an instance id, a colon, then "APA91" and base64url
        '~[A-Za-z0-9_-]{8,}:APA91[A-Za-z0-9_-]{20,}~' => self::WITHHELD,
    ];

    public static function redact(string $text): string
    {
        return (string) preg_replace(array_keys(self::PATTERNS), array_values(self::PATTERNS), $text);
    }

    public function scrub(Event $event): Event
    {
        $request = $event->getRequest();

        if ($request !== []) {
            $event->setRequest(self::scrubRequest($request));
        }

        foreach ($event->getExceptions() as $exception) {
            $exception->setValue(self::redact($exception->getValue()));
        }

        $message = $event->getMessage();

        if ($message !== null) {
            $event->setMessage(
                self::redact($message),
                array_map(self::redact(...), $event->getMessageParams()),
                $event->getMessageFormatted() !== null ? self::redact($event->getMessageFormatted()) : null,
            );
        }

        $event->setBreadcrumb(array_map(self::scrubBreadcrumb(...), $event->getBreadcrumbs()));

        return $event;
    }

    public static function scrubBreadcrumb(Breadcrumb $breadcrumb): Breadcrumb
    {
        $message = $breadcrumb->getMessage();

        if ($message !== null) {
            $breadcrumb = $breadcrumb->withMessage(self::redact($message));
        }

        /** @var array<string, mixed> $metadata */
        $metadata = self::redactValue($breadcrumb->getMetadata());

        foreach ($metadata as $name => $value) {
            $breadcrumb = $breadcrumb->withMetadata($name, $value);
        }

        return $breadcrumb;
    }

    private static function redactValue(mixed $value): mixed
    {
        if (is_string($value)) {
            return self::redact($value);
        }

        if (is_array($value)) {
            return array_map(self::redactValue(...), $value);
        }

        return $value;
    }

    /**
     * @param array<string, mixed> $request
     * @return array<string, mixed>
     */
    private static function scrubRequest(array $request): array
    {
        $url = $request['url'] ?? null;

        if (!is_string($url) || array_any(self::TOKEN_PATHS, static fn (string $path): bool => str_contains($url, $path)) === false || !array_key_exists('data', $request)) {
            return $request;
        }

        $data = $request['data'];

        if (is_array($data)) {
            if (array_key_exists('token', $data)) {
                $data['token'] = self::WITHHELD;
            }
        } elseif ($data !== null) {
            // A raw body: there is no telling where a value ends in every encoding
            $data = self::WITHHELD;
        }

        $request['data'] = $data;

        return $request;
    }
}
