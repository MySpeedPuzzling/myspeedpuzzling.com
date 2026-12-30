<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\FormData;

use SpeedPuzzling\Web\FormType\LeagueRulesFormType;
use SpeedPuzzling\Web\Services\Leagues\LeagueRuleFamilies;
use SpeedPuzzling\Web\Value\League\LeaguePointsFrom;
use SpeedPuzzling\Web\Value\League\LeagueRuleChoice;
use SpeedPuzzling\Web\Value\League\LeagueRuleParam;
use SpeedPuzzling\Web\Value\League\LeagueRules;
use SpeedPuzzling\Web\Value\League\LeagueSeasonWord;
use SpeedPuzzling\Web\Value\League\LeagueSideTables;
use SpeedPuzzling\Web\Value\StandingOrder;

/**
 * The bridge between a league's LeagueRules and the generic rules form (LeagueRulesFormType, J20) - generic as the form
 * is: it walks the families and their registered strategies, never a strategy key.
 *
 * - fromRules(): the stored rules as the form's data. A family whose stored key no strategy takes any more opens on the
 *   family default (the page warns `unknown_rule`); stored params are read leniently (LeagueRuleParam::readAll());
 *   every other strategy's fields start at their schema defaults.
 * - toRules(): the submitted data on top of the stored rules (withChoice()/withList()), so `v` and anything the form
 *   does not show survive. Only the chosen strategy's params are read; the handler validates them
 *   (LeagueRulesValidator) - a refusal names `family.param`, which fieldPath() turns into the field to mark.
 * - Points per division (moving-divisions.md Part 2): `scoring.perDivision` + `scoring.divisions.<id>.<key>.<param>` -
 *   a division's fields start at its stored params, else the league's (so "Each division has its own" starts from the
 *   table the league has now); `same` stores none, `whole` stores `pointsFrom` instead.
 */
final readonly class LeagueRulesFormData
{
    /**
     * @param list<string> $divisionIds the league's divisions - from 2 the form has points per division
     *
     * @return array<string, mixed>
     */
    public static function fromRules(LeagueRules $rules, LeagueRuleFamilies $families, array $divisionIds = [], int $sides = 0): array
    {
        $data = [];

        foreach (LeagueRuleFamilies::SINGLE as $family) {
            if (LeagueRuleFamilies::isOffered($family, count($divisionIds), $sides) === false) {
                continue;
            }

            $chosen = $families->chosenKey($rules, $family);
            $stored = self::singleChoice($rules, $family);
            $params = [];

            foreach ($families->strategies($family) as $strategy) {
                $params[$strategy->key()] = $strategy->key() === $chosen && $stored->key === $chosen
                    ? LeagueRuleParam::readAll($strategy->paramsSchema(), $stored->params)['params']
                    : self::defaults($strategy->paramsSchema());
            }

            $data[$family] = ['key' => $chosen, 'params' => $params];

            if ($family === LeagueRules::SCORING && count($divisionIds) >= 2) {
                $data[$family]['perDivision'] = $stored->key === $chosen ? self::divisionPoints($rules) : LeagueRulesFormType::SAME_FOR_EVERY_DIVISION;
                $data[$family]['divisions'] = [];

                foreach ($divisionIds as $divisionId) {
                    $divisionStored = $stored->key === $chosen ? $rules->divisionScoring[strtolower($divisionId)] ?? null : null;

                    foreach ($families->strategies($family) as $strategy) {
                        if ($strategy->paramsSchema() === []) {
                            continue;
                        }

                        $data[$family]['divisions'][$divisionId][$strategy->key()] = $strategy->key() === $chosen && $divisionStored !== null
                            ? LeagueRuleParam::readAll($strategy->paramsSchema(), $divisionStored)['params']
                            : $params[$strategy->key()];
                    }
                }
            }
        }

        foreach (LeagueRuleFamilies::LISTS as $family) {
            $storedByKey = [];

            foreach (self::listChoices($rules, $family) as $position => $choice) {
                $storedByKey[$choice->key] = [$position + 1, $choice];
            }

            $data[$family] = [];

            foreach ($families->strategies($family) as $strategy) {
                $stored = $storedByKey[$strategy->key()] ?? null;
                $data[$family][$strategy->key()] = [
                    'on' => $stored !== null,
                    'position' => $stored[0] ?? null,
                    'params' => $stored !== null
                        ? LeagueRuleParam::readAll($strategy->paramsSchema(), $stored[1]->params)['params']
                        : self::defaults($strategy->paramsSchema()),
                ];
            }
        }

        $data[LeagueRules::SEASON_WORD] = $rules->seasonWord;

        if ($sides >= 2) {
            $data[LeagueRules::SIDE_TABLES] = $rules->sideTables;
        }

        $data['penaltySecondsPerPiece'] = $rules->penaltySecondsPerPiece;
        $data['penaliseFinishedMissing'] = $rules->penaliseFinishedMissing;
        $data['order'] = $rules->order;

        return $data;
    }

    /**
     * The stored answer to "Points for each division" (`scoring.perDivision`)
     */
    public static function divisionPoints(LeagueRules $rules): string
    {
        return match (true) {
            $rules->pointsFrom === LeaguePointsFrom::WholeRound => LeagueRulesFormType::WHOLE_ROUND,
            $rules->divisionScoring !== [] => LeagueRulesFormType::OWN_PER_DIVISION,
            default => LeagueRulesFormType::SAME_FOR_EVERY_DIVISION,
        };
    }

    /**
     * @param array<mixed> $data the submitted form data
     */
    public static function toRules(array $data, LeagueRules $current, LeagueRuleFamilies $families): LeagueRules
    {
        $rules = $current;

        foreach (LeagueRuleFamilies::SINGLE as $family) {
            // A family the form does not have (the overall below 2 divisions) keeps what is stored
            if (!array_key_exists($family, $data)) {
                continue;
            }

            $familyData = is_array($data[$family] ?? null) ? $data[$family] : [];
            $key = is_string($familyData['key'] ?? null) ? $familyData['key'] : $families->chosenKey($current, $family);
            $allParams = is_array($familyData['params'] ?? null) ? $familyData['params'] : [];
            $params = is_array($allParams[$key] ?? null) ? $allParams[$key] : [];

            $rules = $rules->withChoice($family, new LeagueRuleChoice($key, self::schemaParams($families, $family, $key, $params)));

            // Points per division - only when the form has them (from 2 divisions); another mode cleared the stored ones
            if ($family === LeagueRules::SCORING && array_key_exists('perDivision', $familyData)) {
                $divisionScoring = [];
                $divisions = is_array($familyData['divisions'] ?? null) ? $familyData['divisions'] : [];

                // A mode without params has nothing per division, whatever the (hidden) switch still says
                if ($familyData['perDivision'] === LeagueRulesFormType::OWN_PER_DIVISION && $families->registry($family)->has($key) && $families->registry($family)->get($key)->paramsSchema() !== []) {
                    foreach ($divisions as $divisionId => $divisionData) {
                        $divisionParams = is_array($divisionData) && is_array($divisionData[$key] ?? null) ? $divisionData[$key] : [];
                        $divisionScoring[strtolower((string) $divisionId)] = self::schemaParams($families, $family, $key, $divisionParams);
                    }

                    // Another mode than the stored one clears the points per division, as the internal API does: a
                    // division's fields of the new mode start at the league's values, so only one the organiser changed
                    // in this save stays (a switch left on "own" keeps nothing of the old mode)
                    if ($key !== $current->scoring->key) {
                        $leagues = self::schemaParams($families, $family, $key, $params);
                        $divisionScoring = array_filter($divisionScoring, static fn (array $own): bool => $own != $leagues);
                    }
                }

                $rules = $rules
                    ->withDivisionScoring($divisionScoring)
                    ->withPointsFrom($familyData['perDivision'] === LeagueRulesFormType::WHOLE_ROUND ? LeaguePointsFrom::WholeRound : LeaguePointsFrom::Division);
            }
        }

        foreach (LeagueRuleFamilies::LISTS as $family) {
            $familyData = is_array($data[$family] ?? null) ? $data[$family] : [];
            $on = [];
            $index = 0;

            foreach ($families->strategies($family) as $strategy) {
                $index++;
                $strategyData = is_array($familyData[$strategy->key()] ?? null) ? $familyData[$strategy->key()] : [];

                if (($strategyData['on'] ?? false) !== true) {
                    continue;
                }

                $position = is_int($strategyData['position'] ?? null) ? $strategyData['position'] : PHP_INT_MAX;
                $params = is_array($strategyData['params'] ?? null) ? $strategyData['params'] : [];
                $on[] = [$position, $index, new LeagueRuleChoice($strategy->key(), self::schemaParams($families, $family, $strategy->key(), $params))];
            }

            // Tie-breaks in the organiser's order (then as listed), award lines as listed
            usort($on, static fn (array $a, array $b): int => [$a[0], $a[1]] <=> [$b[0], $b[1]]);
            $rules = $rules->withList($family, array_map(static fn (array $item): LeagueRuleChoice => $item[2], $on));
        }

        $penalty = $data['penaltySecondsPerPiece'] ?? null;
        $seasonWord = $data[LeagueRules::SEASON_WORD] ?? null;
        $order = $data['order'] ?? null;
        $sideTables = $data[LeagueRules::SIDE_TABLES] ?? null;

        return new LeagueRules(
            scoring: $rules->scoring,
            count: $rules->count,
            missedWeek: $rules->missedWeek,
            tieBreaks: $rules->tieBreaks,
            sides: $rules->sides,
            awards: $rules->awards,
            penaltySecondsPerPiece: is_int($penalty) ? $penalty : $current->penaltySecondsPerPiece,
            penaliseFinishedMissing: ($data['penaliseFinishedMissing'] ?? false) === true,
            order: $order instanceof StandingOrder ? $order : $current->order,
            version: $current->version,
            // Set on the divisions page, never by this form
            divisionsFrom: $current->divisionsFrom,
            divisionTables: $current->divisionTables,
            divisionScoring: $rules->divisionScoring,
            overall: $rules->overall,
            seasonWord: $seasonWord instanceof LeagueSeasonWord ? $seasonWord : $current->seasonWord,
            sideTables: $sideTables instanceof LeagueSideTables ? $sideTables : $current->sideTables,
            everybody: $rules->everybody,
            pointsFrom: $rules->pointsFrom,
        );
    }

    /**
     * The form field a refusal of the rules (InvalidLeagueRules::$field = `family`, `family.param` or a plain setting)
     * belongs to, as a path of child names under the rules form - null = the rules form itself (e.g. `v`).
     *
     * @param array<mixed> $data the submitted form data
     *
     * @return null|list<string>
     */
    public static function fieldPath(string $field, array $data, LeagueRuleFamilies $families): null|array
    {
        $parts = explode('.', $field, 2);
        $family = $parts[0];
        $param = $parts[1] ?? null;

        if (in_array($family, ['penaltySecondsPerPiece', 'penaliseFinishedMissing', 'order', LeagueRules::SEASON_WORD, LeagueRules::SIDE_TABLES], true)) {
            return [$family];
        }

        if ($family === LeagueRules::POINTS_FROM) {
            return [LeagueRules::SCORING, 'perDivision'];
        }

        // `divisionScoring.<division id>.<param>` - the division's field of the chosen mode
        if ($family === LeagueRules::DIVISION_SCORING) {
            $familyData = is_array($data[LeagueRules::SCORING] ?? null) ? $data[LeagueRules::SCORING] : [];
            $key = is_string($familyData['key'] ?? null) ? $familyData['key'] : null;
            $parts = explode('.', (string) $param, 2);
            $divisionId = $parts[0];
            $divisionParam = $parts[1] ?? null;

            if ($key === null || $divisionParam === null || $families->registry(LeagueRules::SCORING)->has($key) === false || !self::hasParam($families, LeagueRules::SCORING, $key, $divisionParam)) {
                return [LeagueRules::SCORING, 'perDivision'];
            }

            return [LeagueRules::SCORING, 'divisions', $divisionId, $key, $divisionParam];
        }

        if (in_array($family, LeagueRuleFamilies::SINGLE, true)) {
            $familyData = is_array($data[$family] ?? null) ? $data[$family] : [];
            $key = is_string($familyData['key'] ?? null) ? $familyData['key'] : null;

            if ($param === null || $key === null || $families->registry($family)->has($key) === false) {
                return [$family, 'key'];
            }

            return self::hasParam($families, $family, $key, $param) ? [$family, 'params', $key, $param] : [$family, 'key'];
        }

        if (in_array($family, LeagueRuleFamilies::LISTS, true)) {
            $familyData = is_array($data[$family] ?? null) ? $data[$family] : [];

            // A list family's refusal names the param only - the first switched-on strategy that has it
            foreach ($families->strategies($family) as $strategy) {
                $on = is_array($familyData[$strategy->key()] ?? null) && ($familyData[$strategy->key()]['on'] ?? false) === true;

                if ($on && $param !== null && self::hasParam($families, $family, $strategy->key(), $param)) {
                    return [$family, $strategy->key(), 'params', $param];
                }
            }

            return [$family];
        }

        return null;
    }

    /**
     * The schema param a refusal names (`family.param`) - for its bounds in the error text.
     *
     * @param array<mixed> $data the submitted form data
     */
    public static function param(string $field, array $data, LeagueRuleFamilies $families): null|LeagueRuleParam
    {
        $path = self::fieldPath($field, $data, $families);

        if ($path === null || count($path) < 4) {
            return null;
        }

        $key = match (true) {
            $path[1] === 'divisions' => $path[3],
            in_array($path[0], LeagueRuleFamilies::SINGLE, true) => $path[2],
            default => $path[1],
        };

        foreach ($families->registry($path[0])->get($key)->paramsSchema() as $param) {
            if ($param->name === $path[count($path) - 1]) {
                return $param;
            }
        }

        return null;
    }

    private static function singleChoice(LeagueRules $rules, string $family): LeagueRuleChoice
    {
        return match ($family) {
            LeagueRules::SCORING => $rules->scoring,
            LeagueRules::COUNT => $rules->count,
            LeagueRules::MISSED_WEEK => $rules->missedWeek,
            LeagueRules::OVERALL => $rules->overall,
            LeagueRules::EVERYBODY => $rules->everybody,
            default => $rules->sides,
        };
    }

    /**
     * @return list<LeagueRuleChoice>
     */
    private static function listChoices(LeagueRules $rules, string $family): array
    {
        return $family === LeagueRules::TIE_BREAKS ? $rules->tieBreaks : $rules->awards;
    }

    /**
     * @param list<LeagueRuleParam> $schema
     *
     * @return array<string, mixed>
     */
    private static function defaults(array $schema): array
    {
        $defaults = [];

        foreach ($schema as $param) {
            $defaults[$param->name] = $param->default;
        }

        return $defaults;
    }

    /**
     * The submitted params of one strategy, only the names its schema has (the form has no others).
     *
     * @param array<mixed> $params
     *
     * @return array<string, mixed>
     */
    private static function schemaParams(LeagueRuleFamilies $families, string $family, string $key, array $params): array
    {
        if ($families->registry($family)->has($key) === false) {
            return [];
        }

        $clean = [];

        foreach ($families->registry($family)->get($key)->paramsSchema() as $param) {
            if (array_key_exists($param->name, $params)) {
                $value = $params[$param->name];

                // A choice nobody picked (a field added after the page was opened) is not sent: its default
                if ($value === null && $param->type === LeagueRuleParam::CHOICE) {
                    continue;
                }

                // An unticked checkbox is false, never "no value"; an empty text field is ''
                $clean[$param->name] = match ($param->type) {
                    LeagueRuleParam::BOOL => $value === true,
                    LeagueRuleParam::TEXT => is_string($value) ? $value : '',
                    default => $value,
                };
            }
        }

        return $clean;
    }

    private static function hasParam(LeagueRuleFamilies $families, string $family, string $key, string $param): bool
    {
        foreach ($families->registry($family)->get($key)->paramsSchema() as $schemaParam) {
            if ($schemaParam->name === $param) {
                return true;
            }
        }

        return false;
    }
}
