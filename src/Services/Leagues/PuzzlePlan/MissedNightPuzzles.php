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
    /** @var array<string, array<string, list<array{ref: string, result: bool, absent: bool, weekId: null|string}>>> round id => team id => its entries */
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
                $missed = $this->missed($roundId, (string) $teamId, $entry['weekId']);

                if ($missed !== null) {
                    $puzzles[$entry['ref']] = $this->season['roundPuzzles'][$roundId][$missed['puzzleId']];
                }
            }
        }

        return $puzzles;
    }

    /**
     * The make-up nights a team is entered in (one it did not come to is none), for "Your puzzle" (TeamPuzzlesNow): the
     * week, the puzzle it starts from - null when none is certain - and the weeks whose regular night it stands for.
     *
     * @return list<array{roundId: string, weekId: string, standsFor: list<string>, puzzleId: null|string, played: bool}>
     */
    public function nightsOf(string $teamId): array
    {
        $nights = [];

        foreach (array_keys($this->makeUpWeeks) as $roundId) {
            $roundId = (string) $roundId;
            $entries = array_values(array_filter($this->entriesOf($roundId)[$teamId] ?? [], static fn (array $entry): bool => $entry['absent'] === false));
            $entry = array_find($entries, static fn (array $entry): bool => $entry['result']) ?? $entries[0] ?? null;
            $weeks = $entry !== null ? $this->weeksMadeUp($roundId, $teamId, $entry['weekId']) : [];

            if ($entry === null || $weeks === []) {
                continue;
            }

            $missed = $entry['result'] ? null : $this->missed($roundId, $teamId, $entry['weekId']);
            $nights[] = [
                'roundId' => $roundId,
                'weekId' => $missed['weekId'] ?? $weeks[0],
                'standsFor' => match (true) {
                    $missed !== null => [$missed['weekId']],
                    // Played, and nobody said for which of the weeks: their own nights go on as planned
                    $entry['result'] && count($weeks) > 1 => [],
                    default => $weeks,
                },
                'puzzleId' => $missed['puzzleId'] ?? null,
                'played' => $entry['result'],
            ];
        }

        return $nights;
    }

    /**
     * The one puzzle a make-up night can mean for a team, when the night holds it.
     *
     * @return null|array{weekId: string, puzzleId: string}
     */
    private function missed(string $roundId, string $teamId, null|string $weekSetByHand): null|array
    {
        $weekOfPuzzle = [];

        foreach ($this->weeksMadeUp($roundId, $teamId, $weekSetByHand) as $weekId) {
            foreach ($this->missedIn($weekId, $teamId, $roundId) as $puzzleId) {
                $weekOfPuzzle[$puzzleId] ??= $weekId;
            }
        }

        $puzzleId = array_key_first($weekOfPuzzle);

        return $puzzleId !== null && count($weekOfPuzzle) === 1 && isset($this->season['roundPuzzles'][$roundId][$puzzleId])
            ? ['weekId' => $weekOfPuzzle[$puzzleId], 'puzzleId' => (string) $puzzleId]
            : null;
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
     * @return array<string, list<array{ref: string, result: bool, absent: bool, weekId: null|string}>> by team id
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
                    'absent' => $entry['recorded'] && $entry['didNotStart'] && $entry['roundPuzzleIds'] === [],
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
