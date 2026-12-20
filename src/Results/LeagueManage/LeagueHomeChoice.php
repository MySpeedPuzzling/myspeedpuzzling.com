<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results\LeagueManage;

/**
 * A home a league can live in, as the organiser's "Where does the league live?" select offers it: a series or an
 * organization the player may edit. `value` = `series:<id>` / `organization:<id>` (the form's choice value).
 */
readonly final class LeagueHomeChoice
{
    public const string SERIES = 'series';
    public const string ORGANIZATION = 'organization';

    public function __construct(
        public string $kind,
        public string $id,
        public string $name,
        public bool $isDraft,
        // Its own logo (the wizard's Logo card: a series' logo a new league's events show, an organization's)
        public null|string $logo = null,
    ) {
    }

    public function value(): string
    {
        return $this->kind . ':' . $this->id;
    }

    /**
     * @return null|array{string, string} [kind, id] of a choice value, null = not one
     */
    public static function parse(null|string $value): null|array
    {
        if ($value === null || preg_match('/^(series|organization):([0-9a-f-]{36})$/', strtolower($value), $match) !== 1) {
            return null;
        }

        return [$match[1], $match[2]];
    }
}
