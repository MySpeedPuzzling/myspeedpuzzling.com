<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value\League;

use Symfony\Component\String\Slugger\AsciiSlugger;

/**
 * A league's address part - unique over the whole site (the URL has no home part), generated from the name on create and
 * kept on rename; changed only when the organiser sets one.
 */
final readonly class LeagueSlug
{
    public const int MAX_LENGTH = 100;
    private const string PATTERN = '/^[a-z0-9]+(?:-[a-z0-9]+)*$/';

    public static function isValid(string $slug): bool
    {
        return strlen($slug) <= self::MAX_LENGTH && preg_match(self::PATTERN, $slug) === 1;
    }

    /**
     * Lower case ASCII words joined by hyphens, never empty ("league" for a name without a letter or digit).
     */
    public static function fromName(string $name): string
    {
        $slug = strtolower(new AsciiSlugger()->slug($name)->toString());
        $slug = trim(substr($slug, 0, self::MAX_LENGTH - 6), '-');

        return $slug === '' ? 'league' : $slug;
    }

    /**
     * The next candidate while the wanted one is taken: "winter-league" → "winter-league-2", "-3", …
     */
    public static function withSuffix(string $slug, int $number): string
    {
        return $number < 2 ? $slug : $slug . '-' . $number;
    }
}
