<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\FormData;

use SpeedPuzzling\Web\Value\League\LeagueKind;
use SpeedPuzzling\Web\Value\RoundCategory;
use Symfony\Component\HttpFoundation\File\UploadedFile;

/**
 * A league's own settings (league_new, league_settings): name, address, description, who plays, its home
 * (LeagueHomeChoice::value()) and - on the settings page - its rules (LeagueRulesFormData's array).
 */
final class LeagueSettingsFormData
{
    public null|string $name = null;

    public null|string $slug = null;

    public null|string $description = null;

    // What is being created - a season of weeks or a ranking over time (ManageLeagueNewController)
    public LeagueKind $kind = LeagueKind::Season;

    public null|RoundCategory $category = null;

    public null|string $home = null;

    /**
     * @var array<string, mixed>
     */
    public array $rules = [];

    // The settings page: the league's logo, stored on its series (ChangeSeriesLogo) - a league with a series only
    public null|UploadedFile $logo = null;

    // "Use the logo of … instead": the series' own logo goes, its organization's shows
    public bool $removeLogo = false;
}
