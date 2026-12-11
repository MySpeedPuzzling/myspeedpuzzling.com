<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services;

use DateTimeImmutable;
use DateTimeZone;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Query\GetEventDayFacts;
use SpeedPuzzling\Web\Results\EventDaySuggestion;
use SpeedPuzzling\Web\Services\SeriesEditions\SeriesEditionResolver;
use SpeedPuzzling\Web\Value\CompetitionPick;
use SpeedPuzzling\Web\Value\EventDaySource;
use SpeedPuzzling\Web\Value\PuzzlingType;
use SpeedPuzzling\Web\Value\SeriesEditionMatchKind;
use SpeedPuzzling\Web\Value\TimezoneIdentifier;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Throwable;

/**
 * The add/edit form's "When was it?" suggestion (docs/features/event-day-hint.md, Jan 2026-12-11): the player picked an
 * event for a puzzle, and the event used that puzzle on an earlier day than the form's date - the form offers that day,
 * so a late entry keeps its real date (left at today it reads as today's solve: leaderboards, the event's results,
 * "At events this week"). It only offers: the player's date changes only by their tap, a save never depends on it.
 *
 * The event's day, first that answers:
 * 1. A revealed round of the event (a one-time event, an explicitly picked edition, or the edition a series pick
 *    matches by its puzzle) holding the puzzle - solo/pair/team's own first. Its start in the player's time zone (their
 *    saved zone, else the browser's, else the round's own); a round whose start time is unknown (a backfilled event) is
 *    its own local day.
 * 2. The event's one day: its dates and its rounds' local days are all one day (only one date set is one day, as on
 *    the events page) - a multi-day event, or a date with rounds on another day, names no single day.
 * 3. The day most other players' results of the puzzle at the event carry: at least 2 of them, and more than half of
 *    the results there (an undated listing, a series-level pick).
 *
 * Offered only for a day before the form's date (today when empty) and not in the future. Never throws: the values are
 * user input and the add form must never break - anything unexpected answers null and is logged. The kill switch
 * EVENT_DAY_HINT (docs/features/feature_flags.md) off: always null.
 */
readonly final class EventDayHint
{
    private const int MIN_RESULTS_ON_DAY = 2;

    public function __construct(
        private GetEventDayFacts $getEventDayFacts,
        private SeriesEditionResolver $seriesEditionResolver,
        private SecretPuzzleAccess $secretPuzzleAccess,
        private ClockInterface $clock,
        private LoggerInterface $logger,
        #[Autowire(param: 'eventDayHint')]
        private bool $enabled,
    ) {
    }

    /**
     * @param null|string $competitionPick the picker's value: `<uuid>`, `edition:<uuid>` or `series:<uuid>`
     * @param null|DateTimeImmutable $formDay the form's day, null = today
     * @param null|string $playerZone the player's saved time zone
     * @param null|string $browserZone the browser's time zone (Intl), used while the player saved none
     */
    public function forPick(
        null|string $competitionPick,
        null|string $puzzleId,
        int $puzzlersCount,
        null|DateTimeImmutable $formDay,
        null|string $playerId,
        null|string $playerZone,
        null|string $browserZone,
    ): null|EventDaySuggestion {
        if ($this->enabled === false) {
            return null;
        }

        try {
            return $this->resolve($competitionPick, $puzzleId, $puzzlersCount, $formDay, $playerId, $playerZone, $browserZone);
        } catch (Throwable $e) {
            $this->logger->warning('Event day hint failed - the form suggests nothing', [
                'exception' => $e,
            ]);

            return null;
        }
    }

    private function resolve(
        null|string $competitionPick,
        null|string $puzzleId,
        int $puzzlersCount,
        null|DateTimeImmutable $formDay,
        null|string $playerId,
        null|string $playerZone,
        null|string $browserZone,
    ): null|EventDaySuggestion {
        $pick = CompetitionPick::tryFrom($competitionPick);

        if ($pick === null || $puzzleId === null || Uuid::isValid($puzzleId) === false) {
            return null;
        }

        $puzzleId = strtolower($puzzleId);

        // A puzzle the viewer may not see yet (a coming round's secret) answers nothing - not even that it was used
        if ($this->secretPuzzleAccess->isHiddenFromViewer($puzzleId)) {
            return null;
        }

        $now = $this->clock->now();
        $today = $now->setTime(0, 0);
        $formDay = ($formDay ?? $now)->setTime(0, 0);
        $category = PuzzlingType::fromPuzzlersCount(max(1, $puzzlersCount));
        $zone = $this->zone($playerZone, $browserZone);

        $seriesId = $pick->seriesId();
        $competitionId = $pick->competitionId();
        $eventName = null;

        if ($seriesId !== null) {
            $eventName = $this->getEventDayFacts->seriesName($seriesId);

            if ($eventName === null) {
                return null;
            }

            // The edition a save would match - by its puzzle only: a date match would only echo the form's own date
            $resolution = $this->seriesEditionResolver->preview($seriesId, $puzzleId, $formDay, $category);
            $competitionId = $resolution->kind === SeriesEditionMatchKind::Puzzle ? $resolution->competitionId : null;
        }

        $suggestion = null;

        if ($competitionId !== null) {
            $competition = $this->getEventDayFacts->competition($competitionId);

            if ($competition === null) {
                return null;
            }

            $eventName = $competition['name'];
            $suggestion = $this->fromRounds($competitionId, $puzzleId, $category, $now, $zone, $eventName)
                ?? $this->fromEventDays($this->eventDays($competitionId, $competition['date_from'], $competition['date_to'], $zone), $eventName);
        }

        if ($suggestion === null && $eventName !== null) {
            $suggestion = $this->fromResults(
                $seriesId === null ? $competitionId : null,
                $seriesId,
                $puzzleId,
                $playerId,
                $eventName,
            );
        }

        $day = $suggestion?->day->format('Y-m-d');

        if ($suggestion === null || $day >= $formDay->format('Y-m-d') || $day > $today->format('Y-m-d')) {
            return null;
        }

        return $suggestion;
    }

    private function fromRounds(string $competitionId, string $puzzleId, PuzzlingType $category, DateTimeImmutable $now, null|DateTimeZone $zone, string $eventName): null|EventDaySuggestion
    {
        $rounds = $this->getEventDayFacts->roundsWithPuzzle($competitionId, $puzzleId, $category->value, $now);
        $round = $rounds[0] ?? null;

        if ($round === null) {
            return null;
        }

        return new EventDaySuggestion(
            day: new DateTimeImmutable($this->roundDay($round, $zone)),
            eventName: $eventName,
            source: EventDaySource::Round,
        );
    }

    /**
     * A round's day (Y-m-d): its start in the player's zone ($zone - saved or the browser's), else the round's own; a
     * start time nobody knows (noon of the day, a backfilled event) is the round's own day - no zone moves it.
     * Rules 1 and 2 both read rounds through it, so one round is one day whichever rule answers.
     *
     * @param array{starts_at: string, timezone: null|string, start_time_known: bool, ...} $round
     */
    private function roundDay(array $round, null|DateTimeZone $zone): string
    {
        $roundZone = new DateTimeZone(TimezoneIdentifier::normalize($round['timezone']) ?? 'Europe/Prague');
        $start = new DateTimeImmutable($round['starts_at'], new DateTimeZone('UTC'));

        return $start->setTimezone($round['start_time_known'] ? ($zone ?? $roundZone) : $roundZone)->format('Y-m-d');
    }

    /**
     * The event's days: its dates and every round's day (roundDay())
     *
     * @return list<null|string>
     */
    private function eventDays(string $competitionId, null|string $dateFrom, null|string $dateTo, null|DateTimeZone $zone): array
    {
        $days = [$dateFrom, $dateTo];

        foreach ($this->getEventDayFacts->roundStarts($competitionId) as $round) {
            $days[] = $this->roundDay($round, $zone);
        }

        return $days;
    }

    /**
     * The event's one day: its span - the dates and its rounds' local days together - is a single day
     *
     * @param list<null|string> $days Y-m-d (or null)
     */
    private function fromEventDays(array $days, string $eventName): null|EventDaySuggestion
    {
        $days = array_values(array_unique(array_filter($days, static fn (null|string $day): bool => $day !== null)));

        if (count($days) !== 1) {
            return null;
        }

        return new EventDaySuggestion(
            day: new DateTimeImmutable($days[0]),
            eventName: $eventName,
            source: EventDaySource::Event,
        );
    }

    private function fromResults(null|string $competitionId, null|string $seriesId, string $puzzleId, null|string $playerId, string $eventName): null|EventDaySuggestion
    {
        $facts = $this->getEventDayFacts->mostCommonResultDay($competitionId, $seriesId, $puzzleId, $playerId);

        // A strict majority: two days carrying as many results each name neither
        if ($facts === null || $facts['on_day'] < self::MIN_RESULTS_ON_DAY || $facts['on_day'] * 2 <= $facts['results']) {
            return null;
        }

        return new EventDaySuggestion(
            day: new DateTimeImmutable($facts['day']),
            eventName: $eventName,
            source: EventDaySource::Results,
        );
    }

    private function zone(null|string $playerZone, null|string $browserZone): null|DateTimeZone
    {
        $zone = TimezoneIdentifier::normalize($playerZone) ?? TimezoneIdentifier::normalize($browserZone);

        return $zone !== null ? new DateTimeZone($zone) : null;
    }
}
