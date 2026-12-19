<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\FormData;

use SpeedPuzzling\Web\Services\Leagues\LeagueRuleFamilies;
use SpeedPuzzling\Web\Value\League\LeagueRuleChoice;
use SpeedPuzzling\Web\Value\League\LeagueRuleParam;
use SpeedPuzzling\Web\Value\League\LeagueRules;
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
 */
final readonly class LeagueRulesFormData
{
    /**
     * @return array<string, mixed>
     */
    public static function fromRules(LeagueRules $rules, LeagueRuleFamilies $families): array
    {
        $data = [];

        foreach (LeagueRuleFamilies::SINGLE as $family) {
            $chosen = $families->chosenKey($rules, $family);
            $stored = self::singleChoice($rules, $family);
            $params = [];

            foreach ($families->strategies($family) as $strategy) {
                $params[$strategy->key()] = $strategy->key() === $chosen && $stored->key === $chosen
                    ? LeagueRuleParam::readAll($strategy->paramsSchema(), $stored->params)['params']
                    : self::defaults($strategy->paramsSchema());
            }

            $data[$family] = ['key' => $chosen, 'params' => $params];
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

        $data['penaltySecondsPerPiece'] = $rules->penaltySecondsPerPiece;
        $data['penaliseFinishedMissing'] = $rules->penaliseFinishedMissing;
        $data['order'] = $rules->order;

        return $data;
    }

    /**
     * @param array<mixed> $data the submitted form data
     */
    public static function toRules(array $data, LeagueRules $current, LeagueRuleFamilies $families): LeagueRules
    {
        $rules = $current;

        foreach (LeagueRuleFamilies::SINGLE as $family) {
            $familyData = is_array($data[$family] ?? null) ? $data[$family] : [];
            $key = is_string($familyData['key'] ?? null) ? $familyData['key'] : $families->chosenKey($current, $family);
            $allParams = is_array($familyData['params'] ?? null) ? $familyData['params'] : [];
            $params = is_array($allParams[$key] ?? null) ? $allParams[$key] : [];

            $rules = $rules->withChoice($family, new LeagueRuleChoice($key, self::schemaParams($families, $family, $key, $params)));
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
        $order = $data['order'] ?? null;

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

        if (in_array($family, ['penaltySecondsPerPiece', 'penaliseFinishedMissing', 'order'], true)) {
            return [$family];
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

        $key = in_array($path[0], LeagueRuleFamilies::SINGLE, true) ? $path[2] : $path[1];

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

                // An unticked checkbox is false, never "no value"
                $clean[$param->name] = $param->type === LeagueRuleParam::BOOL ? $value === true : $value;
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
