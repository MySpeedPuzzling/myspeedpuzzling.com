<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\CompetitionToolkit;

/**
 * A display's design taken to another event (displays.md "Duplicate event, convert to series"): what in it belongs to
 * one event alone - its uploaded pictures, a leaderboard's or ticker's division, a certain standing - points at the other
 * event's own. Everything else stays as it was designed. Pure: whoever copies says what each of them becomes.
 */
final readonly class DisplayDesignForAnotherEvent
{
    /**
     * @param array<string, mixed> $design a normalised design
     * @param callable(string): (null|string) $picture an uploaded picture => its copy; null = none, dropped the way the
     *     sanitizer drops a missing one
     * @param callable(string): (null|string) $division a division's id => the other event's; null = the whole round
     * @param callable(string): string $standing a standing's id => the other event's, or `auto`
     * @return array<string, mixed>
     */
    public static function of(array $design, callable $picture, callable $division, callable $standing): array
    {
        if (is_array($design['canvas'] ?? null) && is_array($design['canvas']['background'] ?? null) && is_array($design['canvas']['background']['image'] ?? null)) {
            $image = $design['canvas']['background']['image'];
            $image['path'] = is_string($image['path'] ?? null) ? $picture($image['path']) : null;
            $design['canvas']['background']['image'] = $image['path'] !== null ? $image : null;
        }

        if (!is_array($design['elements'] ?? null)) {
            return $design;
        }

        foreach ($design['elements'] as $index => $element) {
            if (!is_array($element) || !is_array($element['props'] ?? null)) {
                continue;
            }

            $props = $element['props'];
            $type = $element['type'] ?? null;

            if ($type === 'image' && ($props['path'] ?? null) !== null) {
                $props['path'] = is_string($props['path']) ? $picture($props['path']) : null;
            }

            if ($type === 'rotator' && is_array($props['images'] ?? null)) {
                $images = [];

                foreach ($props['images'] as $image) {
                    $path = is_array($image) && is_string($image['path'] ?? null) ? $picture($image['path']) : null;

                    if ($path !== null) {
                        $images[] = ['path' => $path];
                    }
                }

                $props['images'] = $images;
            }

            if (in_array($type, DisplayDesignSanitizer::RESULTS_VIEW_TYPES, true) && is_string($props['division'] ?? null)) {
                $props['division'] = $division($props['division']);

                // Stored only when set
                if ($props['division'] === null) {
                    unset($props['division']);
                }
            }

            if ($type === 'standings' && is_string($props['standingId'] ?? null) && $props['standingId'] !== 'auto') {
                $props['standingId'] = $standing($props['standingId']);
            }

            $element['props'] = $props;
            $design['elements'][$index] = $element;
        }

        return $design;
    }
}
