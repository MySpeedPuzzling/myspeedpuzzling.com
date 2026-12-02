<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\Sentry;

use Sentry\Event;
use Sentry\Stacktrace;
use SpeedPuzzling\Web\Services\Native\NativeAuthBinding;

/**
 * Nothing of the apps' social sign-in hand-off goes to Sentry (docs/features/mobile-apps/social-sign-in.md). With
 * `send_default_pii` the SDK attaches the request's body and cookies to every event, so an exception during
 * `POST /native/auth/complete` would send the hand-off token (body) together with its verifier (cookie) - both halves
 * of a sign-in, valid for two minutes.
 *
 * - **Cookies:** the verifier and the confirmation cookies (NativeAuthBinding::COOKIE_NAMES) are withheld in
 *   `request.cookies` and in a `Cookie` header, on every request.
 * - **`/native/auth/*`:** the body's `token`, `_nonce` and `error`, the query string (challenge, return) of the URL
 *   and of a Referer pointing there.
 * - **Stack frames:** the arguments of a frame inside the hand-off's own code (`NativeAuthHandoffStore::peek($token)`,
 *   the confirm / complete controllers, the binding) are withheld, the frame stays.
 *
 * Runs in `before_send` and `before_send_transaction` (SentryBeforeSend).
 */
final readonly class NativeAuthSentryScrubber
{
    public const string WITHHELD = '[withheld]';

    private const string NATIVE_AUTH_PATH = '/native/auth/';

    /** Body fields of the native auth endpoints */
    private const array SECRET_FIELDS = ['token', '_nonce', 'error'];

    /** Functions whose arguments carry a token, a verifier or a nonce, by a part of their class name */
    private const string NATIVE_AUTH_CODE = '/NativeAuth|NativeSocialSignIn/';

    public function scrub(Event $event): Event
    {
        $request = $event->getRequest();

        if ($request !== []) {
            $event->setRequest(self::scrubRequest($request));
        }

        foreach ($event->getExceptions() as $exception) {
            self::scrubFrames($exception->getStacktrace());
        }

        self::scrubFrames($event->getStacktrace());

        return $event;
    }

    /**
     * @param array<string, mixed> $request
     * @return array<string, mixed>
     */
    private static function scrubRequest(array $request): array
    {
        if (isset($request['cookies']) && is_array($request['cookies'])) {
            foreach (NativeAuthBinding::COOKIE_NAMES as $name) {
                if (array_key_exists($name, $request['cookies'])) {
                    $request['cookies'][$name] = self::WITHHELD;
                }
            }
        }

        if (isset($request['headers']) && is_array($request['headers'])) {
            foreach ($request['headers'] as $header => $value) {
                $lower = strtolower((string) $header);

                if ($lower === 'cookie') {
                    $request['headers'][$header] = self::scrubCookieHeader($value);
                } elseif ($lower === 'referer') {
                    $request['headers'][$header] = self::scrubReferer($value);
                }
            }
        }

        $url = $request['url'] ?? null;

        if (!is_string($url) || !str_contains($url, self::NATIVE_AUTH_PATH)) {
            return $request;
        }

        $request['url'] = self::withoutQuery($url);

        if (array_key_exists('query_string', $request)) {
            $request['query_string'] = self::WITHHELD;
        }

        if (array_key_exists('data', $request)) {
            $data = $request['data'];

            if (is_array($data)) {
                foreach (self::SECRET_FIELDS as $field) {
                    if (array_key_exists($field, $data)) {
                        $data[$field] = self::WITHHELD;
                    }
                }
            } elseif ($data !== null) {
                // A raw body: there is no telling where a value ends in every encoding
                $data = self::WITHHELD;
            }

            $request['data'] = $data;
        }

        return $request;
    }

    private static function scrubCookieHeader(mixed $value): mixed
    {
        if (is_array($value)) {
            return array_map(self::scrubCookieHeader(...), $value);
        }

        if (!is_string($value)) {
            return $value;
        }

        foreach (NativeAuthBinding::COOKIE_NAMES as $name) {
            $value = (string) preg_replace('/(^|[;\s])(' . preg_quote($name, '/') . ')=[^;]*/', '$1$2=' . self::WITHHELD, $value);
        }

        return $value;
    }

    private static function scrubReferer(mixed $value): mixed
    {
        if (is_array($value)) {
            return array_map(self::scrubReferer(...), $value);
        }

        return is_string($value) && str_contains($value, self::NATIVE_AUTH_PATH) ? self::withoutQuery($value) : $value;
    }

    private static function withoutQuery(string $url): string
    {
        $position = strpos($url, '?');

        return $position === false ? $url : substr($url, 0, $position) . '?' . self::WITHHELD;
    }

    private static function scrubFrames(null|Stacktrace $stacktrace): void
    {
        foreach ($stacktrace?->getFrames() ?? [] as $frame) {
            $function = $frame->getRawFunctionName() ?? $frame->getFunctionName();

            if ($function === null || $frame->getVars() === [] || preg_match(self::NATIVE_AUTH_CODE, $function) !== 1) {
                continue;
            }

            $frame->setVars(array_fill_keys(array_keys($frame->getVars()), self::WITHHELD));
        }
    }
}
