<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\Leagues\PuzzlePlan;

use Random\Engine\Xoshiro256StarStar;
use Random\Randomizer;
use SpeedPuzzling\Web\Value\League\LeaguePuzzlePlanTask;
use Symfony\Component\DependencyInjection\Attribute\Exclude;

/**
 * Gives every open place of a league's puzzle plan a puzzle (docs/features/leagues/puzzle-plan.md "The algorithm"):
 * never one the team had already, never more than the copies on a night, as even as possible per night - and never a
 * conflict of its own: a place nothing fits stays out of the answer. Pure, the same plan for the same seed, bounded by
 * counted steps (never by a clock).
 *
 * The plan is an edge colouring of the graph "team - night" with the puzzles as colours. First with no more copies of
 * each puzzle than an even night needs (evenCopies()), then what is left with all of them:
 * 1. a place takes a puzzle that is free for both, the one used least that night;
 * 2. else a chain frees one: two puzzles swap along teams and nights (chainOfPuzzles(), Kempe) - with even copies, no
 *    fixed places and enough puzzles this always succeeds (König), so such a plan is always complete;
 * 3. else two nights swap along teams and puzzles (chainOfNights()) - what helps when nights are played already or the
 *    copies differ;
 * 4. what is left is tried by putting others out for a while (search(), counted rounds), the best plan seen is kept.
 * Then places left without a puzzle are spread so no team is left out twice while another never is, and nights with one
 * puzzle used more than another are evened out by the same chains.
 */
#[Exclude]
final class LeaguePuzzlePlanner
{
    // Steps of the search, so a hopeless plan answers in well under a second too: rounds, and attempts to place
    private const int SEARCH_ROUNDS = 4000;
    private const int SEARCH_ATTEMPTS = 40_000;
    private const int TABU_ROUNDS = 12;

    private readonly Randomizer $random;

    /** @var list<array{team: int, night: int}> */
    private array $places = [];
    /** @var array<int, int> puzzle of each place, -1 = none */
    private array $puzzleOf = [];
    /** @var list<array<int, int>> team => puzzle => place, -1 = a fixed place holds it */
    private array $placeOfTeam = [];
    /** @var list<array<int, int>> team => night => place */
    private array $placeOfNight = [];
    /** @var list<array<int, array<int, true>>> night => puzzle => open places with it */
    private array $atNight = [];
    /** @var list<array<int, int>> night => puzzle => copies in use, fixed places included */
    private array $used = [];
    /** @var list<array<int, int>> night => puzzle => copies */
    private array $copies = [];
    private readonly int $puzzleCount;

    /**
     * @return array<string, array<string, string>> team => night => puzzle; an open place missing here found none
     */
    public static function plan(LeaguePuzzlePlanTask $problem, int $seed): array
    {
        return new self($problem, $seed)->solve($problem);
    }

    private function __construct(LeaguePuzzlePlanTask $problem, int $seed)
    {
        $this->random = new Randomizer(new Xoshiro256StarStar($seed));
        $puzzleIndex = array_flip($problem->puzzles);
        $this->puzzleCount = count($problem->puzzles);
        $teamIndex = [];
        $nightIndex = [];

        foreach ($problem->open as ['team' => $team, 'night' => $night]) {
            $teamIndex[$team] ??= count($teamIndex);
            $nightIndex[$night] ??= count($nightIndex);
            $this->places[] = ['team' => $teamIndex[$team], 'night' => $nightIndex[$night]];
            $this->puzzleOf[] = -1;
        }

        foreach (array_keys($teamIndex) as $team) {
            $had = [];

            foreach ($problem->had[$team] ?? [] as $puzzle) {
                if (isset($puzzleIndex[$puzzle])) {
                    $had[$puzzleIndex[$puzzle]] = -1;
                }
            }

            $this->placeOfTeam[] = $had;
            $this->placeOfNight[] = [];
        }

        foreach (array_keys($nightIndex) as $night) {
            $copies = [];
            $used = [];

            foreach ($problem->puzzles as $index => $puzzle) {
                $copies[$index] = $problem->copies[$night][$puzzle] ?? 0;
                $used[$index] = $problem->taken[$night][$puzzle] ?? 0;
            }

            $this->copies[] = $copies;
            $this->used[] = $used;
            $this->atNight[] = array_fill_keys(array_keys($copies), []);
        }

        foreach ($this->places as $place => ['team' => $team, 'night' => $night]) {
            $this->placeOfNight[$team][$night] = $place;
        }
    }

    /**
     * @return array<string, array<string, string>>
     */
    private function solve(LeaguePuzzlePlanTask $problem): array
    {
        if ($this->puzzleCount > 0) {
            // Night after night, the teams of a night in a drawn order
            $byNight = [];

            foreach ($this->places as $place => ['night' => $night]) {
                $byNight[$night][] = $place;
            }

            $copies = $this->copies;

            foreach ($byNight as $night => $places) {
                $this->copies[$night] = $this->evenCopies($night, count($places));
            }

            foreach ($byNight as $places) {
                foreach ($this->random->shuffleArray($places) as $place) {
                    $this->place($place);
                }
            }

            $this->placeAll($this->emptyPlaces());
            $this->copies = $copies;
            $left = $this->placeAll($this->emptyPlaces());

            if ($left !== []) {
                $this->search($left);
            }

            $this->spreadLeftOut();
            $this->even();
        }

        $plan = [];

        foreach ($problem->open as $place => ['team' => $team, 'night' => $night]) {
            if ($this->puzzleOf[$place] >= 0) {
                $plan[$team][$night] = $problem->puzzles[$this->puzzleOf[$place]];
            }
        }

        return $plan;
    }

    /**
     * Again and again while it helps: a place that found nothing may fit once others are in.
     *
     * @param list<int> $left
     *
     * @return list<int> the places that still have none - a chain may have emptied another one than it filled
     */
    private function placeAll(array $left): array
    {
        do {
            $before = count($left);

            foreach ($left as $place) {
                $this->place($place);
            }

            $left = $this->emptyPlaces();
        } while ($left !== [] && count($left) < $before);

        return $left;
    }

    /**
     * @return list<int>
     */
    private function emptyPlaces(): array
    {
        return array_keys($this->puzzleOf, -1, true);
    }

    /**
     * The fewest copies of each puzzle that seat a night's open places: 12 teams on 6 puzzles need two of each, so the
     * third one stays in its box - until a place cannot do without it.
     *
     * @return array<int, int>
     */
    private function evenCopies(int $night, int $open): array
    {
        $copies = $this->copies[$night];

        for ($level = 1; $level < max(0, ...$copies); $level++) {
            $free = 0;

            foreach ($copies as $puzzle => $count) {
                $free += max(0, min($count, $level) - $this->used[$night][$puzzle]);
            }

            if ($free >= $open) {
                return array_map(static fn (int $count): int => min($count, $level), $copies);
            }
        }

        return $copies;
    }

    private function place(int $place): bool
    {
        if ($this->puzzleOf[$place] >= 0) {
            return true;
        }

        ['team' => $team, 'night' => $night] = $this->places[$place];
        $best = null;
        $bestUse = PHP_INT_MAX;

        foreach ($this->drawnPuzzles() as $puzzle) {
            if (!isset($this->placeOfTeam[$team][$puzzle]) && $this->isFree($night, $puzzle) && $this->used[$night][$puzzle] < $bestUse) {
                $best = $puzzle;
                $bestUse = $this->used[$night][$puzzle];
            }
        }

        if ($best !== null) {
            $this->put($place, $best);

            return true;
        }

        $missing = array_values(array_filter($this->drawnPuzzles(), fn (int $puzzle): bool => !isset($this->placeOfTeam[$team][$puzzle])));

        foreach ($missing as $instead) {
            foreach ($this->drawnPuzzles() as $puzzle) {
                if ($this->isFree($night, $puzzle) && ($this->placeOfTeam[$team][$puzzle] ?? -1) >= 0 && $this->chainOfPuzzles($place, $puzzle, $instead, even: false)) {
                    return true;
                }
            }
        }

        foreach ($missing as $puzzle) {
            foreach ($this->placeOfNight[$team] as $otherNight => $otherPlace) {
                if ($otherNight !== $night && $this->puzzleOf[$otherPlace] >= 0 && $this->isFree($otherNight, $puzzle) && $this->chainOfNights($place, $otherPlace, $puzzle)) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * The place takes `$puzzle`, which its team has on another night: there the team takes `$instead`, and where that
     * is one copy too many another team swaps the same two puzzles, and so on - until a team does not have `$puzzle`
     * elsewhere or a night has a copy of `$instead` to spare. The shortest such chain, each night passed once.
     *
     * `$even` = the place has `$instead` now (evening a night out): the chain may also end only where it makes no other
     * night less even.
     */
    private function chainOfPuzzles(int $place, int $puzzle, int $instead, bool $even): bool
    {
        $start = $this->places[$place]['team'];
        /** @var array<int, array{from: int, place: int}> $cameFrom team => the team before it and the place where it takes $puzzle */
        $cameFrom = [$start => ['from' => -1, 'place' => $place]];
        $passed = $even ? [$this->places[$place]['night'] => true] : [];
        $queue = [$start];
        $end = null;

        for ($head = 0; $head < count($queue); $head++) {
            $team = $queue[$head];
            $elsewhere = $this->placeOfTeam[$team][$puzzle] ?? null;

            if ($elsewhere === null) {
                $end = $team;

                break;
            }

            if ($elsewhere < 0) {
                continue;
            }

            $night = $this->places[$elsewhere]['night'];

            if (isset($passed[$night])) {
                continue;
            }

            $passed[$night] = true;

            if ($this->isFree($night, $instead) && ($even === false || $this->used[$night][$instead] < $this->used[$night][$puzzle])) {
                $end = $team;

                break;
            }

            foreach (array_keys($this->atNight[$night][$instead]) as $next) {
                $nextTeam = $this->places[$next]['team'];

                if (!isset($cameFrom[$nextTeam])) {
                    $cameFrom[$nextTeam] = ['from' => $team, 'place' => $next];
                    $queue[] = $nextTeam;
                }
            }
        }

        if ($end === null) {
            return false;
        }

        $changes = [];

        for ($team = $end; $team !== -1; $team = $cameFrom[$team]['from']) {
            $elsewhere = $this->placeOfTeam[$team][$puzzle] ?? null;

            if ($elsewhere !== null) {
                $changes[$elsewhere] = $instead;
            }

            $changes[$cameFrom[$team]['place']] = $puzzle;
        }

        // A place both ends of a step name is the next team's - never the same one: each team has a puzzle once
        $this->change($changes);

        return true;
    }

    /**
     * The team plays `$puzzle` on its other night, where a copy is free, and the puzzle it had there on this one; where
     * that is one copy too many another team swaps the same two nights, and so on - or just moves there, when its other
     * night is empty.
     */
    private function chainOfNights(int $place, int $otherPlace, int $puzzle): bool
    {
        ['team' => $start, 'night' => $night] = $this->places[$place];
        $otherNight = $this->places[$otherPlace]['night'];
        $brought = $this->puzzleOf[$otherPlace];
        /** @var array<int, array{from: int, team: int}> $cameFrom puzzle brought to $night => the puzzle brought before it, the team bringing it */
        $cameFrom = [$brought => ['from' => -1, 'team' => $start]];
        $queue = [$brought];
        $end = null;
        $moves = null;

        for ($head = 0; $head < count($queue); $head++) {
            $current = $queue[$head];

            if ($this->isFree($night, $current)) {
                $end = $current;

                break;
            }

            foreach (array_keys($this->atNight[$night][$current]) as $next) {
                $team = $this->places[$next]['team'];
                $nextOther = $this->placeOfNight[$team][$otherNight] ?? null;

                if ($team === $start || $nextOther === null) {
                    continue;
                }

                if ($this->puzzleOf[$nextOther] < 0) {
                    $end = $current;
                    $moves = ['from' => $next, 'to' => $nextOther];

                    break 2;
                }

                if (isset($cameFrom[$this->puzzleOf[$nextOther]])) {
                    continue;
                }

                $cameFrom[$this->puzzleOf[$nextOther]] = ['from' => $current, 'team' => $team];
                $queue[] = $this->puzzleOf[$nextOther];
            }
        }

        if ($end === null) {
            return false;
        }

        $changes = $moves !== null ? [$moves['from'] => -1, $moves['to'] => $end] : [];

        for ($current = $end; $current !== -1; $current = $cameFrom[$current]['from']) {
            $team = $cameFrom[$current]['team'];
            $changes[$this->placeOfNight[$team][$night]] = $current;
            $changes[$this->placeOfNight[$team][$otherNight]] = $team === $start ? $puzzle : $cameFrom[$current]['from'];
        }

        $this->change($changes);

        return true;
    }

    /**
     * The places nothing fits: one of them takes a puzzle anyway and puts the places in its way out, which look for
     * another one. A counted number of rounds; the fullest plan seen stays.
     *
     * @param list<int> $left
     */
    private function search(array $left): void
    {
        $fewest = $this->fewestLeft();
        $best = $this->puzzleOf;
        $bestLeft = count($left);
        /** @var array<string, int> $tabu "place|puzzle" => until this round */
        $tabu = [];
        $attempts = 0;

        for ($round = 0; $round < self::SEARCH_ROUNDS && $attempts < self::SEARCH_ATTEMPTS && $bestLeft > $fewest && $left !== []; $round++) {
            $pick = $this->random->getInt(0, count($left) - 1);
            $place = $left[$pick];
            ['team' => $team, 'night' => $night] = $this->places[$place];
            $chosen = null;
            $chosenOut = [];

            foreach ($this->drawnPuzzles() as $puzzle) {
                $mine = $this->placeOfTeam[$team][$puzzle] ?? null;

                if ($mine === -1 || $this->copies[$night][$puzzle] === 0 || ($tabu[$place . '|' . $puzzle] ?? 0) > $round) {
                    continue;
                }

                $out = $mine !== null ? [$mine] : [];

                if ($this->isFree($night, $puzzle) === false) {
                    $holders = array_keys($this->atNight[$night][$puzzle]);

                    if ($holders === []) {
                        continue;
                    }

                    $out[] = $holders[$this->random->getInt(0, count($holders) - 1)];
                }

                if ($chosen === null || count($out) < count($chosenOut)) {
                    $chosen = $puzzle;
                    $chosenOut = $out;
                }
            }

            if ($chosen === null) {
                continue;
            }

            array_splice($left, $pick, 1);

            foreach ($chosenOut as $out) {
                $tabu[$out . '|' . $this->puzzleOf[$out]] = $round + self::TABU_ROUNDS;
                $this->take($out);
                $left[] = $out;
            }

            $this->put($place, $chosen);
            $attempts += count($left);

            foreach ($left as $one) {
                $this->place($one);
            }

            $left = $this->emptyPlaces();

            if (count($left) < $bestLeft) {
                $best = $this->puzzleOf;
                $bestLeft = count($left);
            }
        }

        if ($best !== $this->puzzleOf) {
            $this->change(array_combine(array_keys($best), $best));
        }
    }

    /**
     * How many places stay empty whatever the plan: per night the teams beyond its free copies, per team the nights
     * beyond the puzzles it has not had - the larger of the two sums. The search stops there.
     */
    private function fewestLeft(): int
    {
        $openOfNight = array_count_values(array_column($this->places, 'night'));
        $nights = 0;

        foreach ($openOfNight as $night => $open) {
            $free = 0;

            foreach ($this->copies[$night] as $puzzle => $copies) {
                $free += max(0, $copies - $this->used[$night][$puzzle]) + count($this->atNight[$night][$puzzle]);
            }

            $nights += max(0, $open - $free);
        }

        $teams = 0;

        foreach ($this->placeOfNight as $team => $places) {
            $had = count(array_filter($this->placeOfTeam[$team], static fn (int $place): bool => $place === -1));
            $teams += max(0, count($places) - ($this->puzzleCount - $had));
        }

        return max($nights, $teams);
    }

    /**
     * A team with two more empty places than another hands one on: it takes the puzzle of a team of that night, which may
     * take one of a third team on another, until a team with fewer gaps ends without one. The shortest such chain; every
     * one makes the gaps more equal, so it ends.
     */
    private function spreadLeftOut(): void
    {
        $empty = array_map(fn (array $places): int => count(array_filter($places, fn (int $place): bool => $this->puzzleOf[$place] < 0)), $this->placeOfNight);

        do {
            $changed = false;

            foreach (array_keys($empty) as $team) {
                $end = $empty[$team] > 1 ? $this->handOn($team, $empty) : null;

                if ($end !== null) {
                    $empty[$team]--;
                    $empty[$end]++;
                    $changed = true;
                }
            }
        } while ($changed);
    }

    /**
     * @param array<int, int> $empty
     */
    private function handOn(int $start, array $empty): null|int
    {
        /** @var array<int, array{from: int, place: int, takes: int}> $cameFrom team => who takes its puzzle, for which empty place, from which place */
        $cameFrom = [$start => ['from' => -1, 'place' => -1, 'takes' => -1]];
        $queue = [$start];

        for ($head = 0; $head < count($queue); $head++) {
            $team = $queue[$head];

            if ($empty[$team] + 1 < $empty[$start]) {
                $steps = [];

                for ($current = $team; $current !== $start; $current = $cameFrom[$current]['from']) {
                    $steps[] = $cameFrom[$current];
                }

                foreach (array_reverse($steps) as ['place' => $place, 'takes' => $takes]) {
                    $puzzle = $this->puzzleOf[$takes];
                    $this->take($takes);
                    $this->put($place, $puzzle);
                }

                return $team;
            }

            foreach ($this->placeOfNight[$team] as $night => $place) {
                if ($this->puzzleOf[$place] >= 0) {
                    continue;
                }

                foreach ($this->atNight[$night] as $puzzle => $holders) {
                    if (isset($this->placeOfTeam[$team][$puzzle])) {
                        continue;
                    }

                    foreach (array_keys($holders) as $takes) {
                        $next = $this->places[$takes]['team'];

                        if (!isset($cameFrom[$next])) {
                            $cameFrom[$next] = ['from' => $team, 'place' => $place, 'takes' => $takes];
                            $queue[] = $next;
                        }
                    }
                }
            }
        }

        return null;
    }

    /**
     * While a night uses one puzzle two times more than another that has a copy to spare, a team changes from the one to
     * the other (with the chain that keeps its other nights right). Every step makes the uses more equal, so it ends.
     */
    private function even(): void
    {
        foreach (array_keys($this->used) as $night) {
            do {
                $changed = false;
                $order = $this->drawnPuzzles();
                usort($order, fn (int $one, int $other): int => $this->used[$night][$other] <=> $this->used[$night][$one]);

                foreach ($order as $more) {
                    foreach (array_reverse($order) as $less) {
                        if ($this->used[$night][$more] - $this->used[$night][$less] < 2 || $this->isFree($night, $less) === false) {
                            continue;
                        }

                        foreach (array_keys($this->atNight[$night][$more]) as $place) {
                            if ($this->chainOfPuzzles($place, $less, $more, even: true)) {
                                $changed = true;

                                break 3;
                            }
                        }
                    }
                }
            } while ($changed);
        }
    }

    /**
     * @return list<int>
     */
    private function drawnPuzzles(): array
    {
        return $this->random->shuffleArray(range(0, $this->puzzleCount - 1));
    }

    private function isFree(int $night, int $puzzle): bool
    {
        return $this->used[$night][$puzzle] < $this->copies[$night][$puzzle];
    }

    /**
     * @param array<int, int> $changes place => puzzle (-1 = none)
     */
    private function change(array $changes): void
    {
        foreach (array_keys($changes) as $place) {
            $this->take($place);
        }

        foreach ($changes as $place => $puzzle) {
            if ($puzzle >= 0) {
                $this->put($place, $puzzle);
            }
        }
    }

    private function put(int $place, int $puzzle): void
    {
        ['team' => $team, 'night' => $night] = $this->places[$place];
        $this->puzzleOf[$place] = $puzzle;
        $this->placeOfTeam[$team][$puzzle] = $place;
        $this->atNight[$night][$puzzle][$place] = true;
        $this->used[$night][$puzzle]++;
    }

    private function take(int $place): void
    {
        $puzzle = $this->puzzleOf[$place];

        if ($puzzle < 0) {
            return;
        }

        ['team' => $team, 'night' => $night] = $this->places[$place];
        $this->puzzleOf[$place] = -1;
        unset($this->placeOfTeam[$team][$puzzle], $this->atNight[$night][$puzzle][$place]);
        $this->used[$night][$puzzle]--;
    }
}
