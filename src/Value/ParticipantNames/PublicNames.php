<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value\ParticipantNames;

use SpeedPuzzling\Web\Value\SearchText;

/**
 * The names one event's public pages show (docs/features/competitions-management/participant-names-privacy.md): the
 * organiser's names as typed (full()), or shortened ("Jan M.") when the event chose so and the time came - and "Hidden
 * Puzzler" for a person whose name the organisers hid (hidden-names.md), whatever the event chose. Read through
 * GetPublicParticipantNames; organiser surfaces never use it - they always show the full names.
 */
readonly final class PublicNames
{
    // What the participant import calls a pair/team whose row names none ("Team of <first member>", PlanBuilder)
    private const string GENERATED_TEAM_PREFIX = 'Team of ';

    private function __construct(
        private null|ShortenedNames $shortened,
        public string $hiddenName,
    ) {
    }

    public static function full(string $hiddenName): self
    {
        return new self(null, $hiddenName);
    }

    public static function shortened(ShortenedNames $names, string $hiddenName): self
    {
        return new self($names, $hiddenName);
    }

    public function isShortened(): bool
    {
        return $this->shortened !== null;
    }

    /**
     * A participant's name as a public page shows it. `$isHidden`: GetPublicParticipantNames::sqlIsHidden() of the person.
     */
    public function name(string $recordedName, bool $isHidden): string
    {
        if ($isHidden) {
            return $this->hiddenName;
        }

        return $this->shortened?->shorten($recordedName) ?? $recordedName;
    }

    /**
     * A pair/team name as a public page shows it: the organiser's own words stay, only the name the import made up from
     * a member's name ("Team of Jan Mikeš") is shortened with it. A name that says who a hidden member is - made up from
     * them, or written with their name in it - is none (null): the members stand for it, as in a pair without a name.
     *
     * @param array<array{name: string, name_hidden: bool, ...}> $members the people of the pair/team
     */
    public function teamName(null|string $teamName, array $members): null|string
    {
        if ($teamName === null) {
            return null;
        }

        $madeUpFrom = str_starts_with($teamName, self::GENERATED_TEAM_PREFIX) ? substr($teamName, strlen(self::GENERATED_TEAM_PREFIX)) : null;

        if (self::namesSomebodyHidden($teamName, $madeUpFrom, $members)) {
            return null;
        }

        // The deleted name of somebody who is not among the members (any more)
        $withoutTags = DeletedName::withoutTags($teamName, $this->hiddenName);

        if ($madeUpFrom === null || $this->shortened === null || $withoutTags !== $teamName) {
            return $withoutTags;
        }

        return self::GENERATED_TEAM_PREFIX . $this->shortened->shorten($madeUpFrom);
    }

    /**
     * @param array<array{name: string, name_hidden: bool, ...}> $members
     */
    private static function namesSomebodyHidden(string $teamName, null|string $madeUpFrom, array $members): bool
    {
        $hidden = array_filter($members, static fn (array $member): bool => $member['name_hidden']);

        if ($hidden === []) {
            return false;
        }

        // Made up from nobody who is shown: from the hidden one, maybe by the name they had before a correction
        if ($madeUpFrom !== null) {
            return array_all($members, static fn (array $member): bool => $member['name_hidden'] || $member['name'] !== $madeUpFrom);
        }

        $words = self::words($teamName);

        return array_any($hidden, static function (array $member) use ($words): bool {
            $name = self::words($member['name']);

            // One word alone ("Max") may be anything in a name people chose for themselves ("Mad Max")
            return count($name) > 1 && array_diff($name, $words) === [];
        });
    }

    /**
     * @return list<string>
     */
    private static function words(string $text): array
    {
        return preg_split('/[^\p{L}\p{N}]+/u', SearchText::fold($text), flags: PREG_SPLIT_NO_EMPTY) ?: [];
    }
}
