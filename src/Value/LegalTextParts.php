<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

/**
 * Passages of a legal text that are true only where something is switched on: `[[name]]…[[/name]]` in the translation
 * (docs/features/online-competitions/venue.md §7). `keep()` keeps the passages whose name is on and takes the others
 * out, the markers go either way. Passages of different names may lie inside each other.
 */
final readonly class LegalTextParts
{
    /** Time-lapses and solving in advance, which needs them (OnlineTimelapseSettings) */
    public const string TIMELAPSE = 'timelapse';
    /** The photos of online rounds go to the online media's own bucket in the EU (OnlineMediaStores::isDedicatedInCloudflareEu()) */
    public const string CLOUDFLARE_STORAGE = 'cloudflare_storage';

    /** The cookie with the chosen look, once everybody can choose (DarkModeAudience, docs/features/dark-mode.md) */
    public const string DARK_LOOK = 'dark_look';

    /** @var list<string> */
    public const array NAMES = [self::TIMELAPSE, self::CLOUDFLARE_STORAGE, self::DARK_LOOK];

    /**
     * @param list<string> $on the names switched on
     */
    public static function keep(string $text, array $on): string
    {
        foreach (self::NAMES as $name) {
            $text = in_array($name, $on, true)
                ? str_replace(["[[{$name}]]", "[[/{$name}]]"], '', $text)
                : (preg_replace('~\[\[' . $name . '\]\].*?\[\[/' . $name . '\]\]~su', '', $text) ?? throw new \LogicException('Not a UTF-8 text'));
        }

        return $text;
    }
}
