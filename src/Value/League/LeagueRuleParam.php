<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value\League;

use SpeedPuzzling\Web\Exceptions\InvalidLeagueRules;

/**
 * One typed param of a league rule strategy (LeagueRule::paramsSchema()): its name, type, default and bounds. The
 * settings form, the internal API and the wizard build their fields from it generically; validateAll() checks a params
 * object against a schema (writes - strict), readAll() reads stored params leniently. Translations (LeagueRule::
 * translationPrefix() = `league.rules.<family segment>.<key>`). Types: int, seconds, bool, int list, choice, text. The label `<prefix>.params.<name>`, a choice's label
 * `<prefix>.choices.<name>.<value>`.
 */
final readonly class LeagueRuleParam
{
    public const string INT = 'int';
    public const string SECONDS = 'seconds';
    public const string BOOL = 'bool';
    public const string INT_LIST = 'int_list';
    public const string CHOICE = 'choice';
    public const string TEXT = 'text';

    /**
     * @param null|int|bool|string|list<int> $default
     * @param list<string> $choices
     */
    private function __construct(
        public string $name,
        public string $type,
        public null|int|bool|string|array $default,
        public bool $nullable = false,
        public int $min = 0,
        public int $max = 0,
        public int $maxItems = 0,
        public bool $nonIncreasing = false,
        public array $choices = [],
        // The settings show `<prefix>.params_help.<name>` under the field
        public bool $withHelp = false,
    ) {
    }

    public static function int(string $name, null|int $default, int $min, int $max, bool $nullable = false, bool $withHelp = false): self
    {
        return new self($name, self::INT, $default, $nullable, $min, $max, withHelp: $withHelp);
    }

    public static function seconds(string $name, null|int $default, int $min, int $max, bool $nullable = false): self
    {
        return new self($name, self::SECONDS, $default, $nullable, $min, $max);
    }

    public static function bool(string $name, bool $default): self
    {
        return new self($name, self::BOOL, $default);
    }

    /**
     * @param null|list<int> $default
     */
    public static function intList(string $name, null|array $default, int $min, int $max, int $maxItems, bool $nonIncreasing = false, bool $nullable = false): self
    {
        return new self($name, self::INT_LIST, $default, $nullable, $min, $max, $maxItems, $nonIncreasing);
    }

    /**
     * @param list<string> $choices
     */
    public static function choice(string $name, string $default, array $choices): self
    {
        return new self($name, self::CHOICE, $default, choices: $choices);
    }

    /**
     * A short text the organiser types (e.g. the overall table's name): trimmed, at most `$maxLength` characters, empty
     * allowed (`''` = the strategy's own default words).
     */
    public static function text(string $name, string $default, int $maxLength): self
    {
        return new self($name, self::TEXT, $default, max: $maxLength, withHelp: true);
    }

    /**
     * The params checked against the schema: a missing param takes its default, an unknown one is refused.
     *
     * @param list<self> $schema
     * @param array<mixed> $params
     *
     * @return array<string, mixed>
     *
     * @throws InvalidLeagueRules
     */
    public static function validateAll(array $schema, array $params, string $field): array
    {
        $clean = [];

        foreach ($schema as $param) {
            $clean[$param->name] = array_key_exists($param->name, $params) ? $param->check($params[$param->name], $field) : $param->default;
        }

        foreach (array_keys($params) as $name) {
            if (!array_key_exists((string) $name, $clean)) {
                throw new InvalidLeagueRules($field, sprintf('%s has no param %s.', $field, $name));
            }
        }

        return $clean;
    }

    /**
     * The stored params read leniently (LeagueRulesResolver - never fails on read): an unknown param is dropped, an
     * invalid value takes the default. `dropped` names both, for the organiser's warning.
     *
     * @param list<self> $schema
     * @param array<mixed> $params
     *
     * @return array{params: array<string, mixed>, dropped: list<string>}
     */
    public static function readAll(array $schema, array $params): array
    {
        $clean = [];
        $dropped = [];

        foreach ($schema as $param) {
            if (!array_key_exists($param->name, $params)) {
                $clean[$param->name] = $param->default;

                continue;
            }

            try {
                $clean[$param->name] = $param->check($params[$param->name], 'read');
            } catch (InvalidLeagueRules) {
                $clean[$param->name] = $param->default;
                $dropped[] = $param->name;
            }
        }

        foreach (array_keys($params) as $name) {
            if (!array_key_exists((string) $name, $clean)) {
                $dropped[] = (string) $name;
            }
        }

        return ['params' => $clean, 'dropped' => $dropped];
    }

    /**
     * @return null|int|bool|string|list<int>
     *
     * @throws InvalidLeagueRules
     */
    public function check(mixed $value, string $field): null|int|bool|string|array
    {
        $name = $field . '.' . $this->name;

        if ($value === null) {
            return $this->nullable ? null : throw new InvalidLeagueRules($name, sprintf('%s is required.', $name));
        }

        return match ($this->type) {
            self::INT, self::SECONDS => $this->checkInt($value, $name),
            self::BOOL => is_bool($value) ? $value : throw new InvalidLeagueRules($name, sprintf('%s is true or false.', $name)),
            self::CHOICE => is_string($value) && in_array($value, $this->choices, true) ? $value : throw new InvalidLeagueRules($name, sprintf('%s is one of %s.', $name, implode(', ', $this->choices))),
            self::TEXT => $this->checkText($value, $name),
            default => $this->checkIntList($value, $name),
        };
    }

    /**
     * @throws InvalidLeagueRules
     */
    private function checkInt(mixed $value, string $name): int
    {
        if (!is_int($value) || $value < $this->min || $value > $this->max) {
            throw new InvalidLeagueRules($name, sprintf('%s is a whole number %d..%d.', $name, $this->min, $this->max));
        }

        return $value;
    }

    /**
     * @throws InvalidLeagueRules
     */
    private function checkText(mixed $value, string $name): string
    {
        if (!is_string($value)) {
            throw new InvalidLeagueRules($name, sprintf('%s is a text.', $name));
        }

        $value = trim(preg_replace('/\s+/u', ' ', $value) ?? '');

        if (mb_strlen($value) > $this->max) {
            throw new InvalidLeagueRules($name, sprintf('%s is at most %d characters.', $name, $this->max));
        }

        return $value;
    }

    /**
     * @return list<int>
     *
     * @throws InvalidLeagueRules
     */
    private function checkIntList(mixed $value, string $name): array
    {
        if (!is_array($value) || $value === [] || !array_is_list($value) || count($value) > $this->maxItems) {
            throw new InvalidLeagueRules($name, sprintf('%s is a list of 1..%d whole numbers.', $name, $this->maxItems));
        }

        $previous = null;
        $list = [];

        foreach ($value as $item) {
            $item = $this->checkInt($item, $name);

            if ($this->nonIncreasing && $previous !== null && $item > $previous) {
                throw new InvalidLeagueRules($name, sprintf('%s never rises.', $name));
            }

            $previous = $item;
            $list[] = $item;
        }

        return $list;
    }
}
