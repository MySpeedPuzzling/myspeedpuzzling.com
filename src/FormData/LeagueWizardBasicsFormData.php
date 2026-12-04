<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\FormData;

use SpeedPuzzling\Web\Value\RoundCategory;

/**
 * The league wizard's first step, "What's your league called, and who plays?" (LeagueWizardBasicsFormType): the name,
 * solo / pairs / teams, where the league lives (`new` = a new series named like the league, else
 * LeagueHomeChoice::value()) and the new series' country. `leagueId` / `seriesId` are generated when the page is
 * first shown, so a double submit creates nothing twice (StartLeagueWizard).
 */
final class LeagueWizardBasicsFormData
{
    public const string NEW_SERIES = 'new';

    public null|string $name = null;

    public null|RoundCategory $category = null;

    public null|string $home = self::NEW_SERIES;

    public null|string $country = null;

    public null|string $leagueId = null;

    public null|string $seriesId = null;
}
