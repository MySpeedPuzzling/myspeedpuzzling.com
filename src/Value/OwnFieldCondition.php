<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

/**
 * What one own field is filtered by (docs/features/own-field-filters.md "The address carries no value text"):
 *
 * - `set` / `none` - the field is filled / not filled
 * - a list of tokens, any of which matches: `y`, `n` (yes / no), `1`-`5` (a rating), `none` (not filled), `c<code>`
 *   (a value of "one of a list" or a tag - OwnFieldCodes; never the value's text)
 * - a range `<from>~<to>` of numbers or days, either side open
 *
 * The syntax alone - whether it fits the field is OwnFieldCondition::fits(), whether a code is one of the player's
 * values is OwnFieldFilterSetup's.
 */
readonly final class OwnFieldCondition
{
    public const string SET = 'set';
    public const string NONE = 'none';
    public const string YES = 'y';
    public const string NO = 'n';
    public const int MAX_TOKENS = 40;

    private const string NUMBER = '/^-?\d{1,12}(?:\.\d{1,6})?$/';
    private const string DAY = '/^(\d{4})-(\d{2})-(\d{2})$/';
    private const string CODE = '/^c[A-Za-z0-9_-]{10}$/';

    /**
     * @param list<string> $tokens
     */
    private function __construct(
        public null|string $presence,
        public array $tokens,
        public null|string $from,
        public null|string $to,
    ) {
    }

    public static function filled(): self
    {
        return new self(self::SET, [], null, null);
    }

    public static function notFilled(): self
    {
        return new self(self::NONE, [], null, null);
    }

    /**
     * @param array<mixed> $tokens
     */
    public static function anyOf(array $tokens): null|self
    {
        // A list, never keys: PHP turns the key "3" into the integer 3
        $valid = [];

        foreach ($tokens as $token) {
            if (is_string($token) && self::isToken($token) && in_array($token, $valid, true) === false) {
                $valid[] = $token;
            }
        }

        if ($valid === []) {
            return null;
        }

        // One canonical address for one choice: yes / no, the ratings, the codes, "not filled" last
        usort($valid, static fn (string $a, string $b): int => [self::rank($a), $a] <=> [self::rank($b), $b]);

        return new self(null, array_slice($valid, 0, self::MAX_TOKENS), null, null);
    }

    public static function between(null|string $from, null|string $to): null|self
    {
        $from = self::bound($from);
        $to = self::bound($to);

        if ($from === null && $to === null) {
            return null;
        }

        // A number and a day never make one range
        if ($from !== null && $to !== null && self::isDay($from) !== self::isDay($to)) {
            return null;
        }

        // Typed the other way round: the same range
        if ($from !== null && $to !== null && self::compare($from, $to) > 0) {
            [$from, $to] = [$to, $from];
        }

        return new self(null, [], $from, $to);
    }

    /**
     * The value of `f[<field id>]` as the address or the form brings it: a string spec, a list of tokens (check
     * boxes) or `{from, to}` (two inputs).
     */
    public static function fromInput(mixed $input): null|self
    {
        if (is_array($input)) {
            if (array_key_exists('from', $input) || array_key_exists('to', $input)) {
                $from = $input['from'] ?? null;
                $to = $input['to'] ?? null;

                return self::between(is_string($from) ? $from : null, is_string($to) ? $to : null);
            }

            return self::anyOf(array_values($input));
        }

        if (is_string($input) === false || $input === '' || strlen($input) > 1000) {
            return null;
        }

        return match (true) {
            $input === self::SET => self::filled(),
            $input === self::NONE => self::notFilled(),
            str_contains($input, '~') => self::between(...self::halves($input)),
            default => self::anyOf(explode(',', $input)),
        };
    }

    public function spec(): string
    {
        if ($this->presence !== null) {
            return $this->presence;
        }

        if ($this->tokens !== []) {
            return implode(',', $this->tokens);
        }

        return ($this->from ?? '') . '~' . ($this->to ?? '');
    }

    public function isRange(): bool
    {
        return $this->presence === null && $this->tokens === [];
    }

    public function isDayRange(): bool
    {
        return $this->isRange() && self::isDay($this->from ?? $this->to ?? '');
    }

    public function has(string $token): bool
    {
        return in_array($token, $this->tokens, true);
    }

    /**
     * The same filter with a token added or taken away - a chip tapped. Null when nothing is left.
     */
    public static function toggled(null|self $condition, string $token): null|self
    {
        $tokens = $condition !== null && $condition->tokens !== [] ? $condition->tokens : [];

        $tokens = in_array($token, $tokens, true)
            ? array_values(array_diff($tokens, [$token]))
            : [...$tokens, $token];

        return self::anyOf($tokens);
    }

    /**
     * @param list<string> $knownCodes the `c<code>` tokens of the player's values of the field
     */
    public function fits(CustomFieldType $type, array $knownCodes): null|self
    {
        if ($this->presence !== null) {
            return $this;
        }

        if ($this->isRange()) {
            return match ($type) {
                CustomFieldType::Number => $this->isDayRange() ? null : $this,
                CustomFieldType::Date => $this->isDayRange() ? $this : null,
                default => null,
            };
        }

        $allowed = match ($type) {
            CustomFieldType::YesNo => [self::YES, self::NO],
            CustomFieldType::Rating => ['1', '2', '3', '4', '5'],
            CustomFieldType::Choice, CustomFieldType::Tags => $knownCodes,
            default => [],
        };

        if ($allowed === []) {
            return null;
        }

        return self::anyOf(array_values(array_filter(
            $this->tokens,
            static fn (string $token): bool => $token === self::NONE || in_array($token, $allowed, true),
        )));
    }

    private static function isToken(string $token): bool
    {
        return in_array($token, [self::YES, self::NO, self::NONE, '1', '2', '3', '4', '5'], true)
            || preg_match(self::CODE, $token) === 1;
    }

    private static function rank(string $token): int
    {
        return match (true) {
            $token === self::YES => 0,
            $token === self::NO => 1,
            $token === self::NONE => 4,
            preg_match('/^\d$/', $token) === 1 => 2,
            default => 3,
        };
    }

    /**
     * @return array{null|string, null|string}
     */
    private static function halves(string $spec): array
    {
        $parts = explode('~', $spec, 2);

        return [$parts[0], $parts[1] ?? null];
    }

    /**
     * A bound as typed: a number (a decimal comma is a point) or a day; anything else is no bound.
     */
    private static function bound(null|string $text): null|string
    {
        if ($text === null) {
            return null;
        }

        $text = trim($text);

        if (preg_match('/^-?\d+,\d+$/', $text) === 1) {
            $text = str_replace(',', '.', $text);
        }

        if (preg_match(self::NUMBER, $text) === 1) {
            return $text;
        }

        if (preg_match(self::DAY, $text, $day) === 1 && checkdate((int) $day[2], (int) $day[3], (int) $day[1])) {
            return $text;
        }

        return null;
    }

    private static function isDay(string $bound): bool
    {
        return preg_match(self::DAY, $bound) === 1;
    }

    private static function compare(string $a, string $b): int
    {
        return self::isDay($a) ? strcmp($a, $b) : ((float) $a <=> (float) $b);
    }
}
