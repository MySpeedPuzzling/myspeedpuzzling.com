<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value\ParticipantNames;

/**
 * The names one event's public pages show (docs/features/competitions-management/participant-names-privacy.md): the
 * organiser's names as typed (full()), or shortened ("Jan M.") when the event chose so and the time came. Read through
 * GetPublicParticipantNames; organiser surfaces never use it - they always show the full names.
 */
readonly final class PublicNames
{
    // What the participant import calls a pair/team whose row names none ("Team of <first member>", PlanBuilder)
    private const string GENERATED_TEAM_PREFIX = 'Team of ';

    private function __construct(
        private null|ShortenedNames $shortened,
    ) {
    }

    public static function full(): self
    {
        return new self(null);
    }

    public static function shortened(ShortenedNames $names): self
    {
        return new self($names);
    }

    public function isShortened(): bool
    {
        return $this->shortened !== null;
    }

    /**
     * A participant's name as a public page shows it.
     */
    public function name(string $recordedName): string
    {
        return $this->shortened?->shorten($recordedName) ?? $recordedName;
    }

    /**
     * A pair/team name as a public page shows it: the organiser's own words stay, only the name the import made up from
     * a member's name ("Team of Jan Mikeš") is shortened with it.
     */
    public function teamName(null|string $teamName): null|string
    {
        if ($teamName === null || $this->shortened === null || !str_starts_with($teamName, self::GENERATED_TEAM_PREFIX)) {
            return $teamName;
        }

        return self::GENERATED_TEAM_PREFIX . $this->shortened->shorten(substr($teamName, strlen(self::GENERATED_TEAM_PREFIX)));
    }
}
