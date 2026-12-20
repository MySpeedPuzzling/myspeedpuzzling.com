<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\OnlineVenue;

use SpeedPuzzling\Web\Results\VenueTogetherQuestion;
use SpeedPuzzling\Web\Services\EventsPage\EventsPageDates;
use SpeedPuzzling\Web\Services\PuzzlingTimeFormatter;
use SpeedPuzzling\Web\Services\ZonedDateTimeFormatter;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * What a host reads before somebody joins a pair/team that plays or has finished (VenueTogetherNotConfirmed) - the page's
 * question dialog and the page shown without JavaScript say the same
 */
readonly final class VenueTogetherWords
{
    public function __construct(
        private TranslatorInterface $translator,
        private PuzzlingTimeFormatter $timeFormatter,
        private EventsPageDates $dates,
        private ZonedDateTimeFormatter $zones,
    ) {
    }

    /**
     * @param list<VenueTogetherQuestion> $questions
     *
     * @return array{title: string, lines: list<string>, yes: string, keys: list<string>}
     */
    public function of(array $questions): array
    {
        return [
            'title' => $this->translator->trans('online_venue.attendance.together.title'),
            'lines' => array_map(fn (VenueTogetherQuestion $one): string => $this->translator->trans('online_venue.attendance.together.' . ($one->seconds === null ? 'playing' : 'finished'), [
                '%round%' => $one->round,
                '%who%' => implode(', ', $one->playing),
                '%time%' => $one->seconds === null
                    ? sprintf('%s (%s)', $this->dates->time($one->startedAt, $one->timezone), $this->zones->timezoneName($one->timezone))
                    : $this->timeFormatter->plainTime($one->seconds),
                '%names%' => implode(', ', $one->joining),
            ]), $questions),
            'yes' => $this->translator->trans('online_venue.attendance.together.yes'),
            'keys' => array_map(static fn (VenueTogetherQuestion $one): string => $one->key, $questions),
        ];
    }
}
