<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\MonthRecap;

use DateTimeImmutable;
use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Query\GetMonthRecapCardAnswers;
use SpeedPuzzling\Web\Query\GetPlayerMonthRecap;
use SpeedPuzzling\Web\Results\PlayerProfile;
use SpeedPuzzling\Web\Services\PlatformDetector;
use SpeedPuzzling\Web\Value\MonthRecapCalendar;

/**
 * Which months a player may open as a recap, and whether its card is on the page (docs/features/month-recap.md). $player is
 * always the signed-in player's own profile - only that one carries a time zone.
 */
readonly final class MonthRecapAvailability
{
    public function __construct(
        private ClockInterface $clock,
        private PlatformDetector $platformDetector,
        private GetPlayerMonthRecap $getPlayerMonthRecap,
        private GetMonthRecapCardAnswers $getMonthRecapCardAnswers,
    ) {
    }

    /**
     * The month the card is about, null for no card. The cheapest questions first: outside days 1-10 nothing is asked
     */
    public function cardMonth(PlayerProfile $player): null|DateTimeImmutable
    {
        $month = $this->platformDetector->isWeb() ? $this->calendarOf($player)->cardMonth() : null;

        if (
            $month === null
            || $this->getMonthRecapCardAnswers->isCardOver($player->playerId, $month)
            || $this->getPlayerMonthRecap->hasSolve($player->playerId, $month) === false
        ) {
            return null;
        }

        return $month;
    }

    /**
     * Whether the recap of this month may be opened: finished, with a solve, on the web (the apps can not hand over several
     * pictures at once yet)
     */
    public function canOpen(PlayerProfile $player, DateTimeImmutable $month): bool
    {
        return $this->platformDetector->isWeb()
            && $this->calendarOf($player)->isOpen($month, early: $player->isAdmin)
            && $this->getPlayerMonthRecap->hasSolve($player->playerId, $month);
    }

    /**
     * Sharing an older month says nothing about the card
     */
    public function isCardsMonth(PlayerProfile $player, DateTimeImmutable $month): bool
    {
        return $this->calendarOf($player)->cardMonth()?->format('Y-m') === $month->format('Y-m');
    }

    private function calendarOf(PlayerProfile $player): MonthRecapCalendar
    {
        return MonthRecapCalendar::at($this->clock->now(), $player->timezone, $player->countryCode);
    }
}
