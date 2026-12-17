<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\Leagues\PuzzlePlan;

use SpeedPuzzling\Web\Query\GetLeaguePuzzlePlanRows;
use SpeedPuzzling\Web\Results\League\LeagueEntryResolution;
use SpeedPuzzling\Web\Value\League\LeagueIdentity;
use Symfony\Component\DependencyInjection\Attribute\Exclude;

/**
 * The puzzle each team of a make-up night missed (docs/features/leagues/puzzle-plan.md "On the night") - the one planned
 * for its regular night of the week the night makes up for. Pure, over one read of a league's nights; it never guesses:
 * a team that has a result of that week, has nothing planned, or could mean two puzzles gets none.
 *
 * Decided per team, not per night: a night may be a make-up of different weeks for different divisions, or a regular
 * night of one and a make-up of another.
 *
 * @phpstan-import-type LeaguePlanEntry from GetLeaguePuzzlePlanRows
 */
#[Exclude]
final class MissedNightPuzzles
{
    /** @var array<string, list<null|string>> round id => the divisions it is for */
    private array $divisionsOfRound = [];
    /** @var array<string, array<string, list<string>>> round id => division ('' = none) => the weeks it makes up for */
    private array $makeUpWeeks = [];
    /** @var array<string, array<string, list<string>>> division => week id => its regular nights */
    private array $regularNights = [];
    /** @var array<string, array<string, list<array{ref: string, result: bool, weekId: null|string}>>> round id => team id => its entries */
    private array $entriesOfTeams = [];

    /**
     * @param array{nights: list<array{roundId: string, weekId: string, divisionId: null|string, makeUp: bool}>, planned: array<string, string>, roundPuzzles: array<string, array<string, string>>} $season GetLeaguePuzzlePlanRows::makeUpNights()
     * @param array<string, list<LeaguePlanEntry>> $entries by round id
     * @param array<string, array{name: string, divisionId: null|string, groupId: null|string, removed: bool}> $teams
     */
    public function __construct(
        private readonly array $season,
        private readonly array $entries,
        private readonly LeagueIdentity $identity,
        private readonly array $teams,
    ) {
        $regular = [];

        foreach ($season['nights'] as $night) {
            if ($night['makeUp'] === false) {
                $regular[$night['roundId']][(string) $night['divisionId']] = true;
                $this->regularNights[(string) $night['divisionId']][$night['weekId']][] = $night['roundId'];
            }

            if (in_array($night['divisionId'], $this->divisionsOfRound[$night['roundId']] ?? [], true) === false) {
                $this->divisionsOfRound[$night['roundId']][] = $night['divisionId'];
            }
        }

        foreach ($season['nights'] as $night) {
            // A regular night of the division makes up for nothing
            if ($night['makeUp'] && isset($regular[$night['roundId']][(string) $night['divisionId']]) === false) {
                $this->makeUpWeeks[$night['roundId']][(string) $night['divisionId']][] = $night['weekId'];
            }
        }
    }

    /**
     * @return array<string, string> entry ref => round puzzle id of this night
     */
    public function ofMakeUpNight(string $roundId): array
    {
        $puzzles = [];

        foreach ($this->entriesOf($roundId) as $teamId => $entries) {
            foreach ($entries as $entry) {
                $candidates = [];

                foreach ($this->weeksMadeUp($roundId, (string) $teamId, $entry['weekId']) as $weekId) {
                    $candidates = [...$candidates, ...$this->missedIn($weekId, (string) $teamId, $roundId)];
                }

                $candidates = array_values(array_unique($candidates));
                $roundPuzzleId = count($candidates) === 1 ? $this->season['roundPuzzles'][$roundId][$candidates[0]] ?? null : null;

                if ($roundPuzzleId !== null) {
                    $puzzles[$entry['ref']] = $roundPuzzleId;
                }
            }
        }

        return $puzzles;
    }

    /**
     * The weeks a team's entry of a make-up night counts for: the one the organiser set for the entry, else the night's.
     *
     * @return list<string>
     */
    private function weeksMadeUp(string $roundId, string $teamId, null|string $weekSetByHand): array
    {
        $weeks = $this->makeUpWeeks[$roundId][$this->divisionOf($teamId)] ?? [];

        return $weeks !== [] && $weekSetByHand !== null ? [$weekSetByHand] : $weeks;
    }

    /**
     * The puzzles planned for the team's regular night of the week - of the nights it is entered in, else (it was taken
     * off the night) of any night of its division. None once it has a result of the week, on a regular night or on
     * another make-up.
     *
     * @return list<string>
     */
    private function missedIn(string $weekId, string $teamId, string $makeUpRoundId): array
    {
        $nights = array_unique($this->regularNights[$this->divisionOf($teamId)][$weekId] ?? []);
        $entered = [];

        foreach ($nights as $roundId) {
            $entries = $this->entriesOf($roundId)[$teamId] ?? [];

            if (array_any($entries, static fn (array $entry): bool => $entry['result'])) {
                return [];
            }

            if ($entries !== []) {
                $entered[] = $roundId;
            }
        }

        foreach (array_keys($this->makeUpWeeks) as $roundId) {
            if ((string) $roundId === $makeUpRoundId) {
                continue;
            }

            foreach ($this->entriesOf((string) $roundId)[$teamId] ?? [] as $entry) {
                if ($entry['result'] && in_array($weekId, $this->weeksMadeUp((string) $roundId, $teamId, $entry['weekId']), true)) {
                    return [];
                }
            }
        }

        return array_values(array_filter(array_map(
            fn (string $roundId): null|string => $this->season['planned'][$teamId . '|' . $roundId] ?? null,
            $entered !== [] ? $entered : $nights,
        )));
    }

    /**
     * @return array<string, list<array{ref: string, result: bool, weekId: null|string}>> by team id
     */
    private function entriesOf(string $roundId): array
    {
        if (isset($this->entriesOfTeams[$roundId])) {
            return $this->entriesOfTeams[$roundId];
        }

        $ofTeams = [];

        foreach ($this->entries[$roundId] ?? [] as $entry) {
            $resolution = $this->identity->resolve($entry['ref'], $entry['participantIds'], $this->divisionsOfRound[$roundId] ?? []);

            if ($resolution->outcome === LeagueEntryResolution::TEAM && $resolution->entrantId !== null) {
                $ofTeams[$resolution->entrantId][] = [
                    'ref' => $entry['ref'],
                    // As the plan's page says it (LeaguePuzzlePlanReader): "did not start" is no result
                    'result' => ($entry['recorded'] && $entry['didNotStart'] === false) || $entry['roundPuzzleIds'] !== [],
                    'weekId' => $resolution->weekId !== null ? strtolower($resolution->weekId) : null,
                ];
            }
        }

        return $this->entriesOfTeams[$roundId] = $ofTeams;
    }

    private function divisionOf(string $teamId): string
    {
        return (string) ($this->teams[$teamId]['divisionId'] ?? null);
    }
}
