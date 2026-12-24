<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

use Closure;
use DateTimeImmutable;

/**
 * The filters above the Records as pills (templates/filters/_bar.html.twig). Every state is an address: a yes/no pill is a
 * link, a chosen one's × too. The period is everybody's; the others are for members and get no pill for anybody else.
 */
final readonly class RecordsFilterPills
{
    /**
     * @param string $ownDates the members' own range in words, for the period "custom"
     * @param Closure(RecordsFilter): string $address of the board with that filter
     *
     * @return list<FilterPill>
     */
    public static function of(RecordsFilter $filter, bool $isMember, DateTimeImmutable $now, string $ownDates, string $locale, Closure $address): array
    {
        $year = (int) $now->format('Y');

        $pills = [match ($filter->period) {
            RecordsPeriod::AllTime => FilterPill::opens('period', 'period', 'records.filters.period'),
            RecordsPeriod::Custom => FilterPill::chosen('period', 'period', $ownDates, isName: true, removeUrl: $address($filter->withPeriod(RecordsPeriod::AllTime))),
            default => FilterPill::chosen(
                'period',
                'period',
                'records.period.' . $filter->period->value,
                ['%year%' => (string) $year, '%last_year%' => (string) ($year - 1)],
                removeUrl: $address($filter->withPeriod(RecordsPeriod::AllTime)),
            ),
        }];

        if ($isMember === false) {
            return $pills;
        }

        $pills[] = $filter->country === null
            ? FilterPill::opens('country', 'country', 'ladder.country')
            : FilterPill::chosen('country', 'country', $filter->country->localizedName($locale), isName: true, flag: $filter->country->name, removeUrl: $address($filter->withoutCountry()));
        $pills[] = FilterPill::link('first_try', 'first', 'records.first_try_only', $filter->firstTryOnly, $address($filter->withFirstTryOnly($filter->firstTryOnly === false)));
        $pills[] = FilterPill::link('unboxed', 'unboxed', 'records.unboxed_only', $filter->unboxedOnly, $address($filter->withUnboxedOnly($filter->unboxedOnly === false)));

        return $pills;
    }
}
