<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\Leagues;

use SpeedPuzzling\Web\Query\GetLeagueStructure;
use SpeedPuzzling\Web\Results\League\LeaguePart;
use SpeedPuzzling\Web\Results\League\LeagueResolvedRules;
use SpeedPuzzling\Web\Value\League\LeaguePartKind;
use SpeedPuzzling\Web\Value\League\LeagueRules;
use SpeedPuzzling\Web\Value\League\LeagueSideTables;
use Symfony\Component\String\Slugger\AsciiSlugger;

/**
 * The parts of a league (docs/features/leagues/side-tables.md): with "Each side is ranked on its own" one per side, with
 * a table of everybody that one, too - none for every other league, which is then read exactly as before.
 *
 * A part is not another calculation: it is the league's own reader and calculator over a part of the season. A side's
 * is the season of its nights only; everybody's is the whole season as one field - every night once, no divisions, the
 * rules its strategy gives (LeagueEverybodyRule).
 *
 * @phpstan-import-type LeagueStructure from GetLeagueStructure
 */
final readonly class LeagueParts
{
    /**
     * @param list<array{id: string, name: string}> $groups the league's sides in their order
     *
     * @return list<LeaguePart> in the order they are shown; empty = the league is one whole
     */
    public static function of(LeagueRules $rules, LeagueResolvedRules $resolved, array $groups, int $divisions): array
    {
        $sides = count($groups) >= 2 && $rules->sideTables === LeagueSideTables::Own;
        $rule = $resolved->everybody;
        $everybody = $rule !== null
            && $rule->rule->makesTable($rule->params)
            && ($divisions >= 2 || count($groups) >= 2)
            ? $rule
            : null;

        if ($sides === false && $everybody === null) {
            return [];
        }

        $whole = $divisions >= 2 ? LeaguePartKind::Divisions : LeaguePartKind::League;
        $parts = $sides ? self::sides($groups) : [new LeaguePart($whole, $whole->value)];

        if ($everybody !== null) {
            $part = new LeaguePart(LeaguePartKind::Everybody, LeaguePartKind::Everybody->value, $everybody->rule->name($everybody->params));
            $parts = $everybody->rule->first($everybody->params) ? [$part, ...$parts] : [...$parts, $part];
        }

        return $parts;
    }

    /**
     * The part of that key - an unknown one (an old link to a renamed side) opens the first.
     *
     * @param list<LeaguePart> $parts
     */
    public static function choose(array $parts, null|string $key): null|LeaguePart
    {
        return array_find($parts, static fn (LeaguePart $part): bool => $part->key === $key) ?? $parts[0] ?? null;
    }

    public static function rules(LeaguePart $part, LeagueRules $rules, LeagueResolvedRules $resolved): LeagueRules
    {
        if ($part->kind !== LeaguePartKind::Everybody || $resolved->everybody === null) {
            return $rules;
        }

        return $resolved->everybody->rule->rules($rules, $resolved->everybody->params);
    }

    /**
     * The season as the part sees it.
     *
     * @param LeagueStructure $structure
     *
     * @return LeagueStructure
     */
    public static function structure(LeaguePart $part, array $structure): array
    {
        if ($part->kind === LeaguePartKind::Side) {
            $playedByAnybody = array_fill_keys(array_column($structure['rounds'], 'week_id'), true);
            $structure['rounds'] = array_values(array_filter(
                $structure['rounds'],
                static fn (array $round): bool => $round['side_id'] !== null && strtolower($round['side_id']) === $part->sideId,
            ));
            $playedHere = array_fill_keys(array_column($structure['rounds'], 'week_id'), true);
            // A week only other sides play is no week of this side's season; one without any night yet still may be
            $structure['weeks'] = array_values(array_filter($structure['weeks'], static fn (array $week): bool => isset($playedHere[$week['id']]) || !isset($playedByAnybody[$week['id']])));
            // One side has nobody to compete with as a side
            $structure['groups'] = [];
        }

        if ($part->kind === LeaguePartKind::Everybody) {
            $nights = [];

            foreach ($structure['rounds'] as $round) {
                $key = strtolower($round['week_id'] . '|' . $round['round_id']);
                // A night shared by divisions is one night; a make-up for one of them only is a regular one for the rest
                $nights[$key] = ['division_id' => null, 'make_up' => ($nights[$key]['make_up'] ?? true) && $round['make_up']] + $round;
            }

            $structure['rounds'] = array_values($nights);
            $structure['divisions'] = [];
            $structure['division_puzzles'] = [];
        }

        return $structure;
    }

    /**
     * @param list<array{id: string, name: string}> $groups
     *
     * @return list<LeaguePart>
     */
    private static function sides(array $groups): array
    {
        $slugger = new AsciiSlugger();
        $parts = [];
        $taken = [LeaguePartKind::Everybody->value => true, LeaguePartKind::Divisions->value => true, LeaguePartKind::League->value => true];

        foreach ($groups as $index => $group) {
            $key = $slugger->slug($group['name'])->lower()->toString();

            if ($key === '' || isset($taken[$key])) {
                $key = ($key !== '' ? $key : 'side') . '-' . ($index + 1);
            }

            while (isset($taken[$key])) {
                $key .= '-' . ($index + 1);
            }

            $taken[$key] = true;
            $parts[] = new LeaguePart(LeaguePartKind::Side, $key, $group['name'], strtolower($group['id']));
        }

        return $parts;
    }
}
