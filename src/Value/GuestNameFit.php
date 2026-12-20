<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

/**
 * Which guest names may be a player (docs/features/pairs-and-teams/guest-claims.md "Whose name fits"): the names the
 * player goes by - their profile name, the names they are linked under at events, a name they type - folded like a
 * guest's member key (TeamComposition) and cut into words. A guest fits when their whole name is one of the names, or
 * their first word is one of the words ("Katie" and "Katie G" both fit "PuzzlingDocKatie" and "Katie Green").
 *
 * A fit is never proof - it only decides what the player is shown. The other person always confirms.
 */
readonly final class GuestNameFit
{
    /** Shorter words are initials and abbreviations ("J", "Jo") - they would fit half of everybody */
    private const int MIN_WORD_LENGTH = 3;
    private const int MAX_NAMES = 8;

    /**
     * @param list<string> $fullNames folded whole names
     * @param list<string> $words folded words, at least MIN_WORD_LENGTH long
     */
    private function __construct(
        public array $fullNames,
        public array $words,
    ) {
    }

    /**
     * @param list<null|string> $names
     */
    public static function of(array $names): self
    {
        $fullNames = [];
        $words = [];

        foreach (array_slice(array_values(array_filter($names, static fn (null|string $name): bool => $name !== null && trim($name) !== '')), 0, self::MAX_NAMES) as $name) {
            // "PuzzlingDocKatie", "Katie2024" - a nickname written as one word is still made of words
            $spaced = (string) preg_replace(['/(?<=\p{Ll})(?=\p{Lu})/u', '/(?<=\p{L})(?=\d)|(?<=\d)(?=\p{L})/u', '/[^\p{L}\p{N}\']+/u'], [' ', ' ', ' '], $name);

            $full = self::fold($name);

            if ($full !== '') {
                $fullNames[$full] = true;
            }

            foreach (explode(' ', self::fold($spaced)) as $word) {
                if (mb_strlen($word) >= self::MIN_WORD_LENGTH && preg_match('/^\d+$/', $word) !== 1) {
                    $words[$word] = true;
                }
            }
        }

        return new self(array_keys($fullNames), array_keys($words));
    }

    public function isEmpty(): bool
    {
        return $this->fullNames === [] && $this->words === [];
    }

    /**
     * Whether a guest name (as typed, or a member key "g:katie#2") fits - the PHP twin of sqlFits().
     */
    public function fits(string $guestNameOrKey): bool
    {
        $folded = str_starts_with($guestNameOrKey, 'g:')
            ? (string) preg_replace('/#\d+$/', '', substr($guestNameOrKey, 2))
            : self::fold($guestNameOrKey);

        if (in_array($folded, $this->fullNames, true)) {
            return true;
        }

        return in_array(explode(' ', $folded)[0], $this->words, true);
    }

    /**
     * SQL condition on a guest's member key column, with the two lists bound as text arrays (`:fitNames`, `:fitWords`
     * - see parameters()).
     */
    public static function sqlFits(string $memberKeyColumn): string
    {
        $name = "SUBSTRING(REGEXP_REPLACE({$memberKeyColumn}, '#[0-9]+$', '') FROM 3)";

        return "({$memberKeyColumn} LIKE 'g:%' AND ({$name} = ANY(CAST(:fitNames AS TEXT[])) OR SPLIT_PART({$name}, ' ', 1) = ANY(CAST(:fitWords AS TEXT[]))))";
    }

    /**
     * @return array{fitNames: string, fitWords: string}
     */
    public function parameters(): array
    {
        return [
            'fitNames' => self::textArray($this->fullNames),
            'fitWords' => self::textArray($this->words),
        ];
    }

    /**
     * Exactly what a guest's member key holds after "g:" (TeamComposition::guestMemberKey()).
     */
    private static function fold(string $name): string
    {
        $key = TeamComposition::guestMemberKey($name);

        return trim(substr($key, 2));
    }

    /**
     * @param list<string> $values
     */
    private static function textArray(array $values): string
    {
        return '{' . implode(',', array_map(
            static fn (string $value): string => '"' . str_replace(['\\', '"'], ['\\\\', '\\"'], $value) . '"',
            $values,
        )) . '}';
    }
}
