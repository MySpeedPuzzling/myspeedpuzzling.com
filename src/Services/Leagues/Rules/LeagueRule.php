<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\Leagues\Rules;

use SpeedPuzzling\Web\Exceptions\InvalidLeagueRules;
use SpeedPuzzling\Web\Value\League\LeagueRuleParam;
use Symfony\Component\Translation\TranslatableMessage;

/**
 * What every league rule strategy exposes (docs/features/leagues/README.md "Rules", J20) - each family interface
 * extends it. A strategy is chosen by key in `league.rules` (LeagueRuleChoice); its params are described by
 * paramsSchema(), so the settings form, the internal API and the wizard list it generically. Adding an approach = one
 * class + its translations (`league.rules.<family>.<key>.*`) + a test; no migration, no change to the calculator, the
 * forms or the API.
 */
interface LeagueRule
{
    /**
     * Stored in `league.rules` - never change a key once a league uses it.
     */
    public function key(): string;

    /**
     * `league.rules.<family segment>.<key>` - its translations: `.name`, `.help`, the explain keys, `.params.<name>`,
     * `.choices.<name>.<value>` (LeagueRulesStrategiesTest checks every one in all 6 locales).
     */
    public function translationPrefix(): string;

    /**
     * The translation of its name (e.g. in the settings' choice list).
     */
    public function nameKey(): string;

    /**
     * The translation of its one-paragraph help.
     */
    public function helpKey(): string;

    /**
     * @return list<LeagueRuleParam>
     */
    public function paramsSchema(): array;

    /**
     * The params checked and completed with defaults (most strategies: LeagueRuleParam::validateAll()).
     *
     * @param array<mixed> $params
     *
     * @return array<string, mixed>
     *
     * @throws InvalidLeagueRules
     */
    public function validate(array $params): array;

    /**
     * The rules line on the public page (e.g. "Best 4 of 5 weeks count - the slowest is dropped at the end").
     *
     * @param array<string, mixed> $params validated
     */
    public function explain(array $params): TranslatableMessage;
}
