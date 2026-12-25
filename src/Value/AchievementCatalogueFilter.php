<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

/**
 * The achievements catalogue's segmented filter (?show=). "Next up" and "Earned" read the viewer's own achievements,
 * so they exist for members only; everybody can browse "All". "Rarest first" is an order: AchievementOrder.
 */
enum AchievementCatalogueFilter: string
{
    case NextUp = 'next';
    case Earned = 'earned';
    case All = 'all';

    public function isPersonal(): bool
    {
        return $this === self::NextUp || $this === self::Earned;
    }

    public function translationKey(): string
    {
        return 'badges.catalogue.filter.' . $this->value;
    }
}
