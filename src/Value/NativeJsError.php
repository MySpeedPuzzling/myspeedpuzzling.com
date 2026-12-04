<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

/**
 * One JavaScript error a page reported from inside the apps (NativeJsErrorController, docs/features/mobile-apps/
 * native-chrome.md "JS error beacon"). Built only from what the beacon may carry, and cleaned here whatever the page
 * sent: the message without query strings, e-mail addresses, UUIDs, token-like strings or long numbers (a message can
 * quote a URL or a value), at most 200 characters - a few characters of page data quoted by the browser (e.g. a JSON
 * parse error's "Unexpected token") can still remain; the script's file name only, and only a `.js` / `.mjs` one (never
 * a path, a query or the page's own URL); the page's path only to find its route name - the path itself is never kept (paths carry tokens:
 * displays, personal links, password resets).
 */
final readonly class NativeJsError
{
    public const array KINDS = ['error', 'unhandledrejection'];

    private const int MAX_MESSAGE_LENGTH = 200;

    /**
     * Failures of the phone's network surfacing as unhandled rejections (fetch in WebKit / Chromium) - nobody's task,
     * counted in Loki only, like the visit-error beacon's offline failures
     */
    private const string NETWORK_NOISE = '~^(?:TypeError: )?(?:Load failed|Failed to fetch|NetworkError when attempting to fetch resource\.?|The network connection was lost\.?|The Internet connection appears to be offline\.?|cancelled|AbortError: .*|The operation was aborted\.?)$~i';

    /**
     * A lazy webpack chunk (or its CSS) that did not load - webpack's ChunkLoadError. Seen from Google Play's pre-launch
     * robot leaving pages mid-load (WEB-HJ/HK/HM, the chunks were never requested); a real stale page after a deploy
     * looks the same. Counted in Loki, never a Sentry issue
     */
    private const string CHUNK_LOAD_FAILURE = '~\bChunkLoadError\b|\bLoading (?:CSS )?chunk \S+ failed~i';

    private function __construct(
        public string $kind,
        public string $message,
        /** The script's file name, `''` when the error did not say */
        public string $file,
        public int $line,
        public int $column,
        /** The page's path - only to find its route name, never logged */
        public string $path,
    ) {
    }

    public static function fromPayload(mixed $payload): null|self
    {
        if (!is_array($payload) || !in_array($payload['kind'] ?? null, self::KINDS, true) || !is_string($payload['message'] ?? null)) {
            return null;
        }

        $message = self::cleanMessage($payload['message']);

        if ($message === '') {
            return null;
        }

        return new self(
            kind: $payload['kind'],
            message: $message,
            file: self::fileName($payload['file'] ?? null),
            line: self::position($payload['line'] ?? null),
            column: self::position($payload['column'] ?? null),
            path: self::path($payload['path'] ?? null),
        );
    }

    public function isNetworkNoise(): bool
    {
        return preg_match(self::NETWORK_NOISE, $this->message) === 1;
    }

    public function isChunkLoadFailure(): bool
    {
        return preg_match(self::CHUNK_LOAD_FAILURE, $this->message) === 1;
    }

    /**
     * Sentry groups by this (NativeJsErrorSentryGrouping): the message and the file without the build's content hash,
     * so one bug stays one issue across deploys and lines
     *
     * @return list<string>
     */
    public function fingerprint(): array
    {
        return ['native-js-error', $this->message, (string) preg_replace('~\.[0-9a-f]{8,}(?=\.m?js$)~', '', $this->file)];
    }

    public static function cleanMessage(string $message): string
    {
        // Cut first: the patterns below never run over a megabyte
        $message = mb_substr($message, 0, 1000);
        $message = (string) preg_replace(
            [
                // A URL keeps scheme, host and path - never its query or fragment
                '~(\b[a-z][a-z0-9+.-]*://[^\s?#\'"<>]*)[?#][^\s\'"<>]*~i',
                // A build file without its content hash (`/build/123.7d864b41.js` → `/build/123.js`, `runtime.<hash>.js` →
                // `runtime.js`): one error is one Sentry issue across deploys. Before the number rule below, which would
                // cut an all-digit hash
                '~\b([A-Za-z0-9_-]+)\.[0-9a-f]{8,}(?=\.(?:m?js|css)\b)~i',
                // The chunk's number - a chunk that failed to load is one kind of error, whichever chunk it was
                '~(/build/)\d+(?=\.(?:m?js|css)\b)~',
                '~\b(Loading (?:CSS )?chunk )\d+(?= failed)~i',
                '~[^\s@\'"<>(),;:]+@[^\s@\'"<>(),;:]+\.[a-z]{2,}~i',
                '~\b[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}\b~i',
                // Token-like: 16+ letters, digits, `_` or `-` with at least one digit
                '~(?=[A-Za-z0-9_-]*[0-9])[A-Za-z0-9_-]{16,}~',
                '~\d{4,}~',
                '~\s+~u',
            ],
            ['$1', '$1', '$1<n>', '$1<n>', '<email>', '<uuid>', '<token>', '<n>', ' '],
            $message,
        );

        return trim(mb_substr(trim($message), 0, self::MAX_MESSAGE_LENGTH));
    }

    private static function fileName(mixed $file): string
    {
        if (!is_string($file) || $file === '') {
            return '';
        }

        $file = (string) preg_replace('~[?#].*$~s', '', $file);
        $name = substr($file, (int) strrpos('/' . $file, '/'));

        // A script file only: an error of an inline script names the page's own URL, whose last segment can be a token
        return preg_match('~^[A-Za-z0-9._-]{1,100}\.m?js$~', $name) === 1 ? $name : '';
    }

    private static function position(mixed $value): int
    {
        return is_int($value) && $value > 0 && $value < 10_000_000 ? $value : 0;
    }

    private static function path(mixed $path): string
    {
        if (!is_string($path) || !str_starts_with($path, '/') || strlen($path) > 500) {
            return '';
        }

        return (string) preg_replace('~[?#].*$~s', '', $path);
    }
}
