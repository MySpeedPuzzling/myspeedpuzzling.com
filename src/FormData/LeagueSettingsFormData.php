<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\FormData;

use SpeedPuzzling\Web\Value\RoundCategory;

/**
 * A league's own settings (league_new, league_settings): name, address, description, who plays, its home
 * (LeagueHomeChoice::value()) and - on the settings page - its rules (LeagueRulesFormData's array).
 */
final class LeagueSettingsFormData
{
    public null|string $name = null;

    public null|string $slug = null;

    public null|string $description = null;

    public null|RoundCategory $category = null;

    public null|string $home = null;

    /**
     * @var array<string, mixed>
     */
    public array $rules = [];
}
