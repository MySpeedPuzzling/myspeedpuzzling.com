<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value\League;

use SpeedPuzzling\Web\Value\RoundCategory;
use SpeedPuzzling\Web\Results\LeagueManage\LeagueWizardNightState;
use SpeedPuzzling\Web\Results\LeagueManage\LeagueWizardState;

/**
 * The league wizard's steps in order (creation-wizard.md "A league") - its own rail, not the event wizard's: a league is
 * set up across several events. Whether a step is done is read from the league (done()), the wizard stores nothing.
 */
enum LeagueWizardStep: string
{
    case Basics = 'basics';
    case Places = 'places';
    case Scoring = 'scoring';
    case Puzzles = 'puzzles';
    case Teams = 'teams';
    case Review = 'review';

    public function route(): string
    {
        return 'league_wizard_' . $this->value;
    }

    /**
     * The step's name - "Players" / "Pairs" / "Teams" for the teams step of a league of that kind (null before the
     * league exists)
     */
    public function labelKey(null|RoundCategory $category = null): string
    {
        if ($this === self::Teams && $category !== null) {
            return 'league_wizard.step.teams_' . $category->value;
        }

        return 'league_wizard.step.' . $this->value;
    }

    /**
     * Scoring has sensible defaults, so it is done with the nights; puzzles once every night has one; teams once any.
     */
    public function done(null|LeagueWizardState $state): bool
    {
        if ($state === null) {
            return false;
        }

        return match ($this) {
            self::Basics => true,
            self::Places, self::Scoring => $state->hasNights(),
            self::Puzzles => $state->editableNights() !== [] && array_all($state->editableNights(), static fn (LeagueWizardNightState $night): bool => $night->puzzleIds !== []),
            self::Teams => $state->teamsCount > 0,
            self::Review => $state->published,
        };
    }

    /**
     * A step can be opened once the league exists - the ones that work on its nights once they exist
     */
    public function reachable(null|LeagueWizardState $state): bool
    {
        if ($state === null) {
            return $this === self::Basics;
        }

        return match ($this) {
            self::Basics, self::Places, self::Review => true,
            self::Scoring, self::Puzzles, self::Teams => $state->hasNights(),
        };
    }
}
