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

    /** The notice comes with the month or not at all: a week later it is no news */
    public const int LAST_NOTICE_DAY = 3;
    /** Told on days 1-3 anywhere in the world, so this long before it was the month it is about */
    private const string TOLD_AFTER = '10 days';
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
        $own = TimezoneIdentifier::normalize($timezone);
        $zones = $own !== null ? [$own] : TimezoneIdentifier::ofCountry($country?->name);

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

    /**
     * The month to tell them of today (docs/features/quiet-notices.md "Your month is ready"), null outside its days
     */
    public function noticeMonth(): null|DateTimeImmutable
    {
        return (int) $this->today->format('j') <= self::LAST_NOTICE_DAY ? $this->cardMonth() : null;
    }

    /**
     * The first day of the month a line of the bell is about
     */
    public static function monthToldAt(DateTimeImmutable $notifiedAt): DateTimeImmutable
    {
        $within = $notifiedAt->setTimezone(new DateTimeZone('UTC'))->modify('-' . self::TOLD_AFTER);

        return new DateTimeImmutable($within->format('Y-m-01'), new DateTimeZone('UTC'));
    }

    /**
     * The same in SQL, a date
     */
    public static function sqlMonthToldAt(string $column): string
    {
        return "date_trunc('month', {$column} - INTERVAL '" . self::TOLD_AFTER . "')::date";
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
