<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

use DateTimeImmutable;
use DateTimeZone;

/**
 * When a player's month recap opens (docs/features/month-recap.md "When a month opens"), in the player's own day: the card
 * on days 1-10 about the month before, the editor for every finished month - the first one is December 2026, so nothing
 * of it is there before 1 January 2027.
 */
readonly final class MonthRecapCalendar
{
    public const string FIRST_CARD_MONTH = '2026-12-01';
    public const int LAST_CARD_DAY = 10;

    private const string LAST_ZONE = 'Etc/GMT+12';

    private function __construct(
        private DateTimeImmutable $today,
    ) {
    }

    /**
     * Without a known time zone the latest day it can be for them: the last zone of their country, else of the world
     */
    public static function at(DateTimeImmutable $now, null|string $timezone, null|CountryCode $country): self
    {
        $zones = $timezone !== null && TimezoneIdentifier::isListed($timezone)
            ? [$timezone]
            : ($country !== null ? DateTimeZone::listIdentifiers(DateTimeZone::PER_COUNTRY, strtoupper($country->name)) : []);

        $latest = null;

        foreach ($zones !== [] ? $zones : [self::LAST_ZONE] as $zone) {
            $local = $now->setTimezone(new DateTimeZone($zone));

            if ($latest === null || $local->getOffset() < $latest->getOffset()) {
                $latest = $local;
            }
        }

        // The calendar day alone: months are compared as dates, never as instants
        return new self(new DateTimeImmutable($latest->format('Y-m-d'), new DateTimeZone('UTC')));
    }

    /**
     * The month the card is about today, null outside its days
     */
    public function cardMonth(): null|DateTimeImmutable
    {
        $month = $this->lastMonth();

        return $month->format('Y-m-d') >= self::FIRST_CARD_MONTH && (int) $this->today->format('j') <= self::LAST_CARD_DAY ? $month : null;
    }

    public function lastMonth(): DateTimeImmutable
    {
        return $this->today->modify('first day of last month');
    }

    /**
     * $early: an admin looks before the first recap is out
     */
    public function isOpen(DateTimeImmutable $month, bool $early = false): bool
    {
        $last = $this->lastMonth()->format('Y-m');

        return $month->format('Y-m') <= $last && ($early || $last >= substr(self::FIRST_CARD_MONTH, 0, 7));
    }
}
