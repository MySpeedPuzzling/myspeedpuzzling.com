<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

/**
 * One navigation an app's page measured (NativeNavTimingController, docs/features/mobile-apps/native-chrome.md
 * "Navigation timing"): a Turbo visit inside the web view (`visit`) or the full load of a web view's first page
 * (`cold`). Built only from what the beacon may carry, and cleaned here whatever the page sent: known kinds, actions and
 * sources only, whole milliseconds between 0 and 60 s (anything else is dropped - a phone asleep mid-visit, a clock
 * jump), and parts that do not fit into the whole drop the sample. `hidden_ms` - how long the document was hidden while
 * it was measured (the app in the background, or a shell hiding the web view while it moves it) - is kept as measured,
 * capped at 60 s, to filter by. The page's path is there only to find its route name - it is never kept.
 */
final readonly class NativeNavTiming
{
    public const int MAX_SAMPLES_PER_REPORT = 10;

    public const array KINDS = ['visit', 'cold'];

    /** Turbo's visit actions: a new page, a page in place of the current one, Back */
    public const array ACTIONS = ['advance', 'replace', 'restore'];

    /** What started a visit: a tapped link, a submitted form, anything else (the shell, Back, a script) */
    public const array SOURCES = ['tap', 'form', 'other'];

    /** PerformanceNavigationTiming types of a cold load */
    public const array NAVIGATION_TYPES = ['navigate', 'reload', 'back_forward'];

    private const int MAX_MS = 60_000;

    /** Parts measured by two clocks of whole milliseconds: a few of them over the whole are rounding */
    private const int ROUNDING_SLACK_MS = 5;

    private const int MAX_PATH_LENGTH = 500;

    /**
     * @param array<string, int> $durations milliseconds by name (`tap_ms`, `fetch_ms`, …) - only those the page measured
     */
    private function __construct(
        public string $kind,
        /** Turbo's action of a visit, null for a cold load */
        public null|string $action,
        /** What started a visit, null for a cold load */
        public null|string $source,
        /** A cold load's navigation type, null for a visit */
        public null|string $navigationType,
        /** The page's path - only to find its route name, never logged */
        public string $path,
        public array $durations,
    ) {
    }

    /**
     * @return list<self> at most MAX_SAMPLES_PER_REPORT, the unusable ones left out
     */
    public static function listFromPayload(mixed $payload): array
    {
        if (!is_array($payload) || !is_array($payload['samples'] ?? null) || !array_is_list($payload['samples'])) {
            return [];
        }

        $samples = [];

        foreach (array_slice($payload['samples'], 0, self::MAX_SAMPLES_PER_REPORT) as $sample) {
            $timing = self::fromSample($sample);

            if ($timing !== null) {
                $samples[] = $timing;
            }
        }

        return $samples;
    }

    public static function fromSample(mixed $sample): null|self
    {
        if (!is_array($sample)) {
            return null;
        }

        return match ($sample['kind'] ?? null) {
            'visit' => self::visit($sample),
            'cold' => self::cold($sample),
            default => null,
        };
    }

    /**
     * @param array<mixed> $sample
     */
    private static function visit(array $sample): null|self
    {
        $action = self::oneOf($sample['action'] ?? null, self::ACTIONS);

        if ($action === null) {
            return null;
        }

        $source = self::oneOf($sample['source'] ?? null, self::SOURCES) ?? 'other';
        $total = self::milliseconds($sample['total'] ?? null);

        if ($total === null) {
            return null;
        }

        $durations = array_filter([
            'tap_ms' => self::milliseconds($sample['tap'] ?? null),
            'fetch_ms' => self::milliseconds($sample['fetch'] ?? null),
            'render_ms' => self::milliseconds($sample['render'] ?? null),
            'preview_ms' => self::milliseconds($sample['preview'] ?? null),
            'total_ms' => $total,
            'hidden_ms' => self::hiddenMilliseconds($sample['hidden'] ?? null),
        ], static fn (null|int $value): bool => $value !== null);

        $parts = ($durations['tap_ms'] ?? 0) + ($durations['fetch_ms'] ?? 0) + ($durations['render_ms'] ?? 0);

        if ($parts > $total + self::ROUNDING_SLACK_MS || ($durations['preview_ms'] ?? 0) > $total + self::ROUNDING_SLACK_MS) {
            return null;
        }

        return new self('visit', $action, $source, null, self::path($sample['path'] ?? null), $durations);
    }

    /**
     * @param array<mixed> $sample
     */
    private static function cold(array $sample): null|self
    {
        $response = self::milliseconds($sample['response'] ?? null);

        if ($response === null) {
            return null;
        }

        $durations = ['response_ms' => $response];
        $domContentLoaded = self::milliseconds($sample['dom'] ?? null);
        $firstContentfulPaint = self::milliseconds($sample['fcp'] ?? null);

        // The document is parsed and painted after its first byte - an earlier one is a broken clock, not a fast phone
        if ($domContentLoaded !== null && $domContentLoaded >= $response) {
            $durations['dom_ms'] = $domContentLoaded;
        }

        if ($firstContentfulPaint !== null && $firstContentfulPaint >= $response) {
            $durations['fcp_ms'] = $firstContentfulPaint;
        }

        $hidden = self::hiddenMilliseconds($sample['hidden'] ?? null);

        if ($hidden !== null) {
            $durations['hidden_ms'] = $hidden;
        }

        $type = self::oneOf($sample['type'] ?? null, self::NAVIGATION_TYPES) ?? 'other';

        return new self('cold', null, null, $type, self::path($sample['path'] ?? null), $durations);
    }

    /**
     * @param list<string> $allowed
     */
    private static function oneOf(mixed $value, array $allowed): null|string
    {
        return is_string($value) && in_array($value, $allowed, true) ? $value : null;
    }

    private static function milliseconds(mixed $value): null|int
    {
        if (!is_int($value) && !is_float($value)) {
            return null;
        }

        if (!is_finite((float) $value) || $value < 0 || $value > self::MAX_MS) {
            return null;
        }

        return (int) round($value);
    }

    /**
     * A page hidden for minutes is still a page that was hidden: capped, never dropped
     */
    private static function hiddenMilliseconds(mixed $value): null|int
    {
        if ((is_int($value) || is_float($value)) && is_finite((float) $value) && $value > self::MAX_MS) {
            return self::MAX_MS;
        }

        return self::milliseconds($value);
    }

    private static function path(mixed $path): string
    {
        if (!is_string($path) || !str_starts_with($path, '/') || strlen($path) > self::MAX_PATH_LENGTH) {
            return '';
        }

        return $path;
    }
}
