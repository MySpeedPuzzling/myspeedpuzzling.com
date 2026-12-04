<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results\LeagueManage;

use DateTimeImmutable;
use SpeedPuzzling\Web\Value\League\LeagueRules;
use SpeedPuzzling\Web\Value\RoundCategory;
use SpeedPuzzling\Web\Value\RoundTimezone;

/**
 * A league as its wizard reads it (GetLeagueWizardState) - the wizard keeps no state of its own: every step reads the
 * league, its home, its divisions, sides and nights (creation-wizard.md "A league").
 */
final readonly class LeagueWizardState
{
    /**
     * @param list<array{id: string, name: string}> $divisions in order
     * @param list<array{id: string, name: string}> $sides in order
     * @param list<LeagueWizardNightState> $nights by week, then event, then start
     */
    public function __construct(
        public string $leagueId,
        public string $name,
        public null|string $description,
        public RoundCategory $category,
        public LeagueRules $rules,
        public bool $published,
        public null|string $seriesId,
        public null|string $organizationId,
        public string $homeName,
        public bool $homeDraft,
        public null|string $homeCountryCode,
        public int $weeksCount,
        public null|DateTimeImmutable $firstWeekStartsOn,
        public int $teamsCount,
        public array $divisions,
        public array $sides,
        public array $nights,
    ) {
    }

    public function hasNights(): bool
    {
        return $this->nights !== [];
    }

    /**
     * Nights holding at least one puzzle
     */
    public function nightsWithPuzzles(): int
    {
        return count(array_filter($this->nights, static fn (LeagueWizardNightState $night): bool => $night->puzzleIds !== []));
    }

    /**
     * The events holding the league's nights, in the order of their first night (local days)
     *
     * @return array<string, array{name: string, draft: bool, nights: int, first: DateTimeImmutable, last: DateTimeImmutable}>
     */
    public function events(): array
    {
        $events = [];

        foreach ($this->nights as $night) {
            $local = RoundTimezone::toLocal($night->startsAt, $night->timezone);
            $event = $events[$night->competitionId] ?? ['name' => $night->competitionName, 'draft' => $night->competitionDraft, 'nights' => 0, 'rounds' => [], 'first' => $local, 'last' => $local];
            $event['rounds'][$local->format('Y-m-d')] = true;
            $event['nights'] = count($event['rounds']);
            $event['first'] = min($event['first'], $local);
            $event['last'] = max($event['last'], $local);
            $events[$night->competitionId] = $event;
        }

        uasort($events, static fn (array $a, array $b): int => $a['first'] <=> $b['first']);

        return array_map(static fn (array $event): array => [
            'name' => $event['name'],
            'draft' => $event['draft'],
            'nights' => $event['nights'],
            'first' => $event['first'],
            'last' => $event['last'],
        ], $events);
    }

    public function divisionName(null|string $divisionId): null|string
    {
        foreach ($this->divisions as $division) {
            if ($division['id'] === $divisionId) {
                return $division['name'];
            }
        }

        return null;
    }
}
