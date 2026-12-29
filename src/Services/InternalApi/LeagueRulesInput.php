<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\InternalApi;

use SpeedPuzzling\Web\Exceptions\InvalidLeagueRules;
use SpeedPuzzling\Web\Services\Leagues\LeagueRuleFamilies;
use SpeedPuzzling\Web\Services\Leagues\Rules\LeagueRule;
use SpeedPuzzling\Web\Value\League\LeaguePointsFrom;
use SpeedPuzzling\Web\Value\League\LeagueRuleParam;
use SpeedPuzzling\Web\Value\League\LeagueRules;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * A league's `rules` in an internal API body (docs/features/internal-api.md "Leagues", J20), read against the rule
 * registries - so a strategy registered tomorrow is accepted and listed with no change here:
 *
 * - every family is `{"key", "params"}` (tieBreaks / awards: a list of them); a family left out keeps the rules it is
 *   merged onto (create: the defaults, PATCH: the stored ones), a family sent replaces its choice whole;
 * - an unknown field → 422 `unknown_rule_field`, a key no strategy of its family takes → 422 `unknown_rule` (`family`,
 *   `key`), a param the strategy does not have → 422 `unknown_rule_param` (`family`, `key`, `param`), a wrong shape → 422
 *   `invalid_rule` (`field`). A value out of a param's bounds is the handler's refusal (LeagueRulesValidator →
 *   `invalid_rule`, `field` = `family.param`).
 *
 * `divisionScoring` (moving-divisions.md Part 2) = `{"<league division id>": {<params of the scoring mode>}}`, replaced
 * whole when sent; a param the mode does not have → 422 `unknown_rule_param` (`family` = divisionScoring, `division`). A
 * `scoring` of another mode sent without `divisionScoring` clears it (those params were the old mode's).
 *
 * `overall` (moving-divisions.md Part 3) is a single family like the others, told only when the league has one; a
 * text param says its `maxLength`.
 *
 * `seasonWord` (moving-divisions.md Part 4) = `week` | `round`, told only when `round` (as stored); another value → 422
 * `invalid_rule` (`field` = seasonWord).
 *
 * `pointsFrom` (moving-divisions.md Part 7) = `division` | `whole_round`, told only when `whole_round`. The other answer to
 * the same question as `divisionScoring`: sending one of the two takes the stored other away, both at once → 422
 * `invalid_rule` (`field` = pointsFrom).
 *
 * strategies() lists every family with its strategies and their paramsSchema(), for a client building its own form.
 */
readonly final class LeagueRulesInput
{
    public const array FIELDS = [
        'v',
        LeagueRules::SCORING,
        LeagueRules::COUNT,
        LeagueRules::MISSED_WEEK,
        LeagueRules::TIE_BREAKS,
        LeagueRules::SIDES,
        LeagueRules::AWARDS,
        'penaltySecondsPerPiece',
        'penaliseFinishedMissing',
        'order',
        LeagueRules::DIVISIONS_FROM,
        LeagueRules::DIVISION_TABLES,
        LeagueRules::DIVISION_SCORING,
        LeagueRules::OVERALL,
        LeagueRules::SEASON_WORD,
        LeagueRules::SIDE_TABLES,
        LeagueRules::EVERYBODY,
        LeagueRules::POINTS_FROM,
    ];

    public function __construct(
        private LeagueRuleFamilies $families,
        private TranslatorInterface $translator,
    ) {
    }

    /**
     * @param mixed $rules the body's `rules`
     */
    public function read(mixed $rules, LeagueRules $onto): LeagueRules|JsonResponse
    {
        if (!is_array($rules) || ($rules !== [] && array_is_list($rules))) {
            return self::refused('invalid_rule', 'rules must be an object {' . implode(', ', self::FIELDS) . '}.', ['field' => 'rules']);
        }

        $merged = $onto->toArray();
        $scoringKey = is_array($rules[LeagueRules::SCORING] ?? null) && is_string($rules[LeagueRules::SCORING]['key'] ?? null) ? $rules[LeagueRules::SCORING]['key'] : $onto->scoring->key;

        // Another scoring mode: the params per division were the old one's
        if ($scoringKey !== $onto->scoring->key && !array_key_exists(LeagueRules::DIVISION_SCORING, $rules)) {
            unset($merged[LeagueRules::DIVISION_SCORING]);
        }

        if (($rules[LeagueRules::POINTS_FROM] ?? null) === LeaguePointsFrom::WholeRound->value && !array_key_exists(LeagueRules::DIVISION_SCORING, $rules)) {
            unset($merged[LeagueRules::DIVISION_SCORING]);
        }

        if (($rules[LeagueRules::DIVISION_SCORING] ?? []) !== [] && !array_key_exists(LeagueRules::POINTS_FROM, $rules)) {
            unset($merged[LeagueRules::POINTS_FROM]);
        }

        if (is_array($rules[LeagueRules::DIVISION_SCORING] ?? null) && $this->families->registry(LeagueRules::SCORING)->has($scoringKey)) {
            foreach ($rules[LeagueRules::DIVISION_SCORING] as $divisionId => $params) {
                $unknown = $this->unknownIn(LeagueRules::SCORING, ['key' => $scoringKey, 'params' => $params], (string) $divisionId);

                if ($unknown !== null) {
                    return $unknown;
                }
            }
        }

        foreach ($rules as $field => $value) {
            $field = (string) $field;

            if (!in_array($field, self::FIELDS, true)) {
                return self::refused('unknown_rule_field', sprintf('rules has no field "%s" (known: %s).', $field, implode(', ', self::FIELDS)), ['field' => $field]);
            }

            $unknown = match (true) {
                in_array($field, LeagueRuleFamilies::SINGLE, true) => $this->unknownIn($field, $value),
                in_array($field, LeagueRuleFamilies::LISTS, true) => is_array($value) && array_is_list($value)
                    ? array_reduce($value, fn (null|JsonResponse $carry, mixed $item): null|JsonResponse => $carry ?? $this->unknownIn($field, $item))
                    : null,
                default => null,
            };

            if ($unknown !== null) {
                return $unknown;
            }

            $merged[$field] = $value;
        }

        try {
            return LeagueRules::fromArray($merged);
        } catch (InvalidLeagueRules $invalid) {
            return self::refused('invalid_rule', $invalid->getMessage(), ['field' => $invalid->field]);
        }
    }

    /**
     * Every rule family with its strategies and their params - what a client needs to offer the choices itself.
     *
     * @return list<array{family: string, list: bool, default: mixed, strategies: list<array<string, mixed>>}>
     */
    public function strategies(): array
    {
        // What a new league starts with: {key, params} for a single family, the list for tieBreaks / awards
        $defaults = LeagueApiReader::rules(new LeagueRules());
        $families = [];

        foreach ([...LeagueRuleFamilies::SINGLE, ...LeagueRuleFamilies::LISTS] as $family) {
            $families[] = [
                'family' => $family,
                'list' => LeagueRuleFamilies::isList($family),
                // A family stored only when set (the overall table) starts at its default key
                'default' => $defaults[$family] ?? ['key' => $this->families->chosenKey(new LeagueRules(), $family), 'params' => new \stdClass()],
                'strategies' => array_map($this->strategy(...), $this->families->strategies($family)),
            ];
        }

        return $families;
    }

    /**
     * @return array<string, mixed>
     */
    private function strategy(LeagueRule $rule): array
    {
        return [
            'key' => $rule->key(),
            'name' => $this->translator->trans($rule->nameKey(), locale: 'en'),
            'help' => $this->translator->trans($rule->helpKey(), locale: 'en'),
            'params' => array_map(fn (LeagueRuleParam $param): array => [
                'name' => $param->name,
                'label' => $this->translator->trans($rule->translationPrefix() . '.params.' . $param->name, locale: 'en'),
                'type' => $param->type,
                'default' => $param->default,
                'nullable' => $param->nullable,
            ] + match ($param->type) {
                LeagueRuleParam::INT, LeagueRuleParam::SECONDS => ['min' => $param->min, 'max' => $param->max],
                LeagueRuleParam::INT_LIST => ['min' => $param->min, 'max' => $param->max, 'maxItems' => $param->maxItems, 'nonIncreasing' => $param->nonIncreasing],
                LeagueRuleParam::CHOICE => ['choices' => $param->choices],
                LeagueRuleParam::TEXT => ['maxLength' => $param->max],
                default => [],
            }, $rule->paramsSchema()),
        ];
    }

    /**
     * A `{key, params}` naming a strategy or a param its family does not have - null when it does (or when the shape is
     * wrong: LeagueRules::fromArray() says so).
     */
    private function unknownIn(string $family, mixed $choice, null|string $divisionId = null): null|JsonResponse
    {
        if (!is_array($choice) || !is_string($choice['key'] ?? null)) {
            return null;
        }

        $key = $choice['key'];
        $registry = $this->families->registry($family);

        if (!$registry->has($key)) {
            return self::refused('unknown_rule', sprintf('No %s rule "%s" (known: %s).', $family, $key, implode(', ', array_map(
                static fn (LeagueRule $rule): string => $rule->key(),
                $registry->all(),
            ))), ['family' => $family, 'key' => $key]);
        }

        $params = $choice['params'] ?? [];

        if (!is_array($params)) {
            return null;
        }

        $known = array_map(static fn (LeagueRuleParam $param): string => $param->name, $registry->get($key)->paramsSchema());

        foreach (array_keys($params) as $param) {
            if (!in_array((string) $param, $known, true)) {
                return self::refused('unknown_rule_param', sprintf('The %s rule "%s" has no param "%s" (known: %s).', $family, $key, $param, implode(', ', $known)), [
                    'family' => $divisionId !== null ? LeagueRules::DIVISION_SCORING : $family,
                    'key' => $key,
                    'param' => (string) $param,
                ] + ($divisionId !== null ? ['division' => $divisionId] : []));
            }
        }

        return null;
    }

    /**
     * @param array<string, mixed> $extra
     */
    private static function refused(string $code, string $error, array $extra): JsonResponse
    {
        return new JsonResponse(['error' => $error, 'code' => $code] + $extra, Response::HTTP_UNPROCESSABLE_ENTITY);
    }
}
