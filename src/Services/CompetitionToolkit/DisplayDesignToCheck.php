<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\CompetitionToolkit;

/**
 * What in a display's design was made for one event by hand and stays as it is in another one (displays.md "Use a display
 * from another event") - the organiser is told to look at it - and the design without results before publishing, which
 * every event allows on its own. Pure.
 */
final readonly class DisplayDesignToCheck
{
    /** The key of a text shown only while its switch says `text` */
    private const array TEXTS_WHEN_CHOSEN = ['hiddenText' => 'whenHidden', 'unpublishedText' => 'whenUnpublished', 'emptyText' => 'whenEmpty'];

    /**
     * Every element that showed results as they are entered shows them once they are published, hidden elements too.
     *
     * @param array<string, mixed> $design a normalised design
     * @return array<string, mixed>
     */
    public static function withResultsOncePublished(array $design): array
    {
        if (!is_array($design['elements'] ?? null)) {
            return $design;
        }

        foreach ($design['elements'] as $index => $element) {
            if (is_array($element) && is_array($element['props'] ?? null) && ($element['props']['source'] ?? null) === 'live') {
                $element['props']['source'] = 'published';
                $design['elements'][$index] = $element;
            }
        }

        return $design;
    }

    /**
     * The words somebody typed, each once: the text elements first (that is where "Round 1, 13 January" stands), then what
     * the other elements say in words of their own. A mere "·" or "-" is no text.
     *
     * @param array<string, mixed> $design a normalised design
     * @return list<string>
     */
    public static function typedTexts(array $design): array
    {
        $texts = [];
        $others = [];

        foreach (self::shownElements($design) as $element) {
            $props = is_array($element['props'] ?? null) ? $element['props'] : [];

            match ($element['type'] ?? null) {
                'text' => $texts[] = $props['text'] ?? null,
                'status' => array_push($others, ...array_values(is_array($props['texts'] ?? null) ? $props['texts'] : [])),
                'field' => array_push($others, $props['prefix'] ?? null, $props['suffix'] ?? null),
                default => null,
            };

            foreach (self::TEXTS_WHEN_CHOSEN as $text => $switch) {
                if (($props[$switch] ?? null) === 'text') {
                    $others[] = $props[$text] ?? null;
                }
            }
        }

        $typed = [];

        foreach ([...$texts, ...$others] as $text) {
            $text = is_string($text) ? mb_trim((string) preg_replace('/\s+/u', ' ', $text)) : '';

            if (preg_match('/[\p{L}\p{N}]/u', $text) === 1) {
                $typed[$text] = $text;
            }
        }

        return array_values($typed);
    }

    /**
     * @param array<string, mixed> $design a normalised design
     */
    public static function hasOwnQrAddress(array $design): bool
    {
        foreach (self::shownElements($design) as $element) {
            if (($element['type'] ?? null) === 'qr' && is_array($element['props'] ?? null) && ($element['props']['target'] ?? null) === 'custom' && ($element['props']['url'] ?? null) !== null) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param array<string, mixed> $design
     * @return iterable<array<mixed>>
     */
    private static function shownElements(array $design): iterable
    {
        foreach (is_array($design['elements'] ?? null) ? $design['elements'] : [] as $element) {
            if (is_array($element) && ($element['hidden'] ?? false) !== true) {
                yield $element;
            }
        }
    }
}
