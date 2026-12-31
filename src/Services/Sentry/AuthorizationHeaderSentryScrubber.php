<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\Sentry;

use Sentry\Breadcrumb;
use Sentry\Event;
use SpeedPuzzling\Web\Value\RememberedFiltersCookie;

/**
 * No bearer credential goes to Sentry. With `send_default_pii` the SDK copies every request header into the event
 * (`HttpHeaderCollector`), so a sampled transaction or a warning during an authenticated API call would carry its
 * `Authorization: Bearer …` in clear text: the Android widget's token (`mspw1.…` on `/native/widget/me_v1.json`,
 * docs/features/mobile-apps/widget.md), a personal access token, an OAuth2 access token.
 *
 * `Authorization` and `Proxy-Authorization` (any case) are withheld in `request.headers` of every event and transaction,
 * and in `headers` / `request.headers` of a breadcrumb's metadata when one carries them. The header's name stays, so an
 * event still shows that the request was authenticated.
 *
 * The same for what Back asks for again (RequestedKeptRows): it names private filters of the player's own list. And for the cookies with
 * the filters somebody keeps in their browser (RememberedFiltersCookie): nothing of them is stored here.
 */
final readonly class AuthorizationHeaderSentryScrubber
{
    public const string WITHHELD = '[withheld]';

    private const array SECRET_HEADERS = ['authorization', 'proxy-authorization', 'x-kept-rows'];

    public function scrub(Event $event): Event
    {
        $request = $event->getRequest();

        if (isset($request['headers']) && is_array($request['headers'])) {
            $request['headers'] = self::scrubHeaders($request['headers']);
        }

        if (isset($request['cookies']) && is_array($request['cookies'])) {
            foreach (array_keys($request['cookies']) as $name) {
                if (str_starts_with((string) $name, RememberedFiltersCookie::PREFIX)) {
                    $request['cookies'][$name] = self::WITHHELD;
                }
            }
        }

        if ($request !== []) {
            $event->setRequest($request);
        }

        return $event;
    }

    public static function scrubBreadcrumb(Breadcrumb $breadcrumb): Breadcrumb
    {
        $metadata = $breadcrumb->getMetadata();

        if (isset($metadata['headers']) && is_array($metadata['headers'])) {
            $breadcrumb = $breadcrumb->withMetadata('headers', self::scrubHeaders($metadata['headers']));
        }

        if (isset($metadata['request']) && is_array($metadata['request']) && isset($metadata['request']['headers']) && is_array($metadata['request']['headers'])) {
            $request = $metadata['request'];
            $request['headers'] = self::scrubHeaders($request['headers']);
            $breadcrumb = $breadcrumb->withMetadata('request', $request);
        }

        return $breadcrumb;
    }

    /**
     * @param array<mixed> $headers
     * @return array<mixed>
     */
    private static function scrubHeaders(array $headers): array
    {
        foreach ($headers as $name => $value) {
            if (in_array(strtolower(trim((string) $name)), self::SECRET_HEADERS, true)) {
                $headers[$name] = is_array($value) ? array_map(static fn (): string => self::WITHHELD, $value) : self::WITHHELD;
            } elseif (strtolower(trim((string) $name)) === 'cookie') {
                $headers[$name] = is_array($value) ? array_map(self::scrubCookies(...), $value) : self::scrubCookies($value);
            }
        }

        return $headers;
    }

    private static function scrubCookies(mixed $value): mixed
    {
        return is_string($value) ? preg_replace('/(^|[;\s])(' . RememberedFiltersCookie::PREFIX . '\w+)=[^;]*/', '$1$2=' . self::WITHHELD, $value) : $value;
    }
}
