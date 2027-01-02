<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

/**
 * How a bag of a big puzzle is called: "C", "Bag C" and "The Great Harbour, Bag C" are all the bag marked C, and a bag with
 * nothing printed on it has one word for its picture (docs/features/bag-question.md).
 */
final class PuzzleBagName
{
    public const int MARK_MAX_LENGTH = 30;

    private const string WORDS = 'bag|section|beutel|abschnitt|sachet|sac|bolsa|sección|sáček|pytlík|sekce';
    private const string PRINTED = '\d{1,3}|(?-i:[A-Z]{1,2})';

    /**
     * What the player typed, null = nothing
     */
    public static function typed(string $text): null|string
    {
        $mark = trim((string) preg_replace('/\s+/u', ' ', $text));
        $mark = trim((string) preg_replace('~^(?:' . self::WORDS . ')\s+~iu', '', $mark), ' ,.:"\'#');

        return $mark === '' ? null : self::written(mb_substr($mark, 0, self::MARK_MAX_LENGTH));
    }

    /**
     * The mark of a puzzle that is a bag, by its label in the box or its name. Null = nothing says it is one ("Day 7").
     */
    public static function markOf(null|string $label, string $name, string $wholeName): null|string
    {
        $label = trim($label ?? '');

        if (preg_match('~^(?:(?:' . self::WORDS . ')\s+(?<mark>.+)|(?<bare>\d{1,3}|[A-Z]))$~iu', $label, $match, PREG_UNMATCHED_AS_NULL) === 1) {
            return self::written($match['mark'] ?? $match['bare'] ?? '');
        }

        if (preg_match('~\b(?:' . self::WORDS . ')\s+(?<mark>' . self::PRINTED . ')(?![\w\'’])~iu', $name, $match) === 1) {
            return $match['mark'];
        }

        // One word for its picture: only where the name goes on from the name of the whole
        $rest = mb_stripos($name, $wholeName) === 0 ? mb_substr($name, mb_strlen($wholeName)) : '';

        return preg_match('~^[\s,:\-–]+(?:' . self::WORDS . ')\s+(?<mark>.+)$~iu', $rest, $match) === 1 ? self::written($match['mark']) : null;
    }

    /**
     * The name of a new bag in the catalogue, never longer than a name can be
     */
    public static function inCatalogue(string $wholeName, string $mark): string
    {
        $ending = ', Bag ' . $mark;

        return mb_substr($wholeName, 0, PuzzleNames::MAX_NAME_LENGTH - mb_strlen($ending)) . $ending;
    }

    public static function same(string $markA, string $markB): bool
    {
        return mb_strtolower($markA) === mb_strtolower($markB);
    }

    /**
     * 2 before 10, C before AA, words last
     */
    public static function compare(string $markA, string $markB): int
    {
        $rank = static fn (string $mark): array => match (true) {
            preg_match('/^\d+$/', $mark) === 1 => [0, (int) $mark, ''],
            preg_match('/^[A-Z]{1,2}$/', $mark) === 1 => [1, strlen($mark), $mark],
            default => [2, 0, mb_strtolower($mark)],
        };

        return $rank($markA) <=> $rank($markB);
    }

    private static function written(string $mark): string
    {
        $mark = trim($mark);

        return preg_match('/^[a-z]$/i', $mark) === 1 ? strtoupper($mark) : $mark;
    }
}
