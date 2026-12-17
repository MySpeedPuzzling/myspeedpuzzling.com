<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results\LeagueManage;

/**
 * The regular nights of one division (or of the whole league without divisions) as the league wizard's "Which puzzle
 * each night?" reads them back. Which puzzles a night holds counts, never their order: a puzzle typed as new stands
 * first on the night it was made with and last on the others. A puzzle kept secret on its night belongs to that night
 * alone: no part of the pool, never offered to another night.
 */
final readonly class LeagueWizardPuzzleGroup
{
    /**
     * @param non-empty-list<LeagueWizardNightState> $nights
     * @param list<int> $weeks in order
     */
    public function __construct(
        public null|string $divisionId,
        public null|string $name,
        public array $nights,
        public array $weeks,
    ) {
    }

    /**
     * Every night offers the same puzzles. One alone is a pool only when it was said to be ($poolChosen) - else it is one
     * puzzle played every week.
     */
    public function isPool(bool $poolChosen = false): bool
    {
        $open = $this->nights[0]->openPuzzleIds();

        return count($open) >= ($poolChosen ? 1 : 2)
            && array_all($this->nights, static fn (LeagueWizardNightState $night): bool => self::same($night->openPuzzleIds(), $open));
    }

    /**
     * At most one puzzle a week, the same at every place
     */
    public function isWeekly(): bool
    {
        return array_all($this->weeks, function (int $week): bool {
            $nights = $this->ofWeek($week);

            return count($nights[0]->puzzleIds) <= 1
                && array_all($nights, static fn (LeagueWizardNightState $night): bool => self::same($night->puzzleIds, $nights[0]->puzzleIds));
        });
    }

    /**
     * The nights hold different puzzles: neither a pool nor a puzzle a week says what is there
     */
    public function differs(): bool
    {
        return $this->isPool() === false && $this->isWeekly() === false;
    }

    /**
     * The puzzle of a round puzzle of these nights - null when none of them has it
     */
    public function puzzleOfRow(string $roundPuzzleId): null|string
    {
        foreach ($this->nights as $night) {
            if (isset($night->puzzleRows[strtolower($roundPuzzleId)])) {
                return $night->puzzleRows[strtolower($roundPuzzleId)];
            }
        }

        return null;
    }

    public function hasPuzzles(): bool
    {
        return array_any($this->nights, static fn (LeagueWizardNightState $night): bool => $night->puzzleIds !== []);
    }

    public function hasSecretPuzzles(): bool
    {
        return array_any($this->nights, static fn (LeagueWizardNightState $night): bool => $night->secretPuzzleIds !== []);
    }

    /**
     * Every puzzle the nights hold now, each once, without the secret ones
     *
     * @return array<string, string> id → name
     */
    public function openPuzzles(): array
    {
        $puzzles = [];
        $secret = array_merge(...array_map(static fn (LeagueWizardNightState $night): array => $night->secretPuzzleIds, $this->nights));

        foreach ($this->nights as $night) {
            foreach ($night->openPuzzleIds() as $index => $id) {
                if (in_array($id, $secret, true) === false) {
                    $puzzles[$id] ??= $night->puzzleNames[$index] ?? '';
                }
            }
        }

        return $puzzles;
    }

    /**
     * @return non-empty-list<LeagueWizardNightState>
     */
    public function ofWeek(int $week): array
    {
        $nights = array_values(array_filter($this->nights, static fn (LeagueWizardNightState $night): bool => $night->week === $week));
        assert($nights !== []);

        return $nights;
    }

    /**
     * What a week's nights hold now: one line when every place has the same, else a line for each place. Nothing yet = none.
     *
     * @return list<array{place: null|string, puzzles: string}>
     */
    public function weekNow(int $week): array
    {
        $nights = $this->ofWeek($week);

        if (array_all($nights, static fn (LeagueWizardNightState $night): bool => self::same($night->puzzleIds, $nights[0]->puzzleIds))) {
            return $nights[0]->puzzleIds === [] ? [] : [['place' => null, 'puzzles' => implode(', ', $nights[0]->puzzleNames)]];
        }

        return array_map(static fn (LeagueWizardNightState $night): array => [
            'place' => $night->place ?? $night->competitionName,
            'puzzles' => $night->puzzleNames === [] ? '-' : implode(', ', $night->puzzleNames),
        ], $nights);
    }

    /**
     * @param array<string> $one
     * @param array<string> $other
     */
    private static function same(array $one, array $other): bool
    {
        sort($one);
        sort($other);

        return $one === $other;
    }
}
