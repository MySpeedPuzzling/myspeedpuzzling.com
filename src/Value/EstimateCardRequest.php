<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

use DateTimeImmutable;

/**
 * What a link or form asks the estimate card for (docs/features/pair-team-predictions/README.md): the people of a
 * "Choose people…" line-up travel as their codes - "#ANNA,#TOM" or "ANNA,TOM" - never as player ids.
 */
final readonly class EstimateCardRequest
{
    /**
     * A tab was chosen on the card after the link was made: the address stays the page's own, and a reload or the apps'
     * pull to refresh loads it again - it must not undo the choice. `estimates_at` = the viewer's last choice when the link
     * was made (seconds, 0 = none; EstimateCardTwigExtension::estimatesAt()). A link without it never ends.
     */
    public static function isOver(mixed $knownChoice, null|DateTimeImmutable $chosenAt): bool
    {
        return is_string($knownChoice) && ctype_digit($knownChoice) && $chosenAt !== null && $chosenAt->getTimestamp() > (int) $knownChoice;
    }

    /**
     * @param string|list<string> $value
     *
     * @return list<string> "#CODE", at most 10
     */
    public static function codes(string|array $value): array
    {
        $parts = is_array($value) ? $value : explode(',', $value);
        $codes = [];

        foreach ($parts as $part) {
            $code = strtoupper(ltrim(trim((string) $part), '#'));

            if ($code !== '' && preg_match('/^[A-Z0-9]{1,32}$/', $code) === 1) {
                $codes['#' . $code] = true;
            }
        }

        return array_slice(array_keys($codes), 0, 10);
    }

    /**
     * The codes of a query value - a comma list or a checkbox list (`with[]`)
     *
     * @return list<string>
     */
    public static function fromQuery(mixed $value): array
    {
        if (is_string($value)) {
            return self::codes($value);
        }

        if (is_array($value)) {
            return self::codes(array_values(array_filter($value, is_string(...))));
        }

        return [];
    }

    /**
     * @param list<string> $codes
     */
    public static function join(array $codes): string
    {
        return implode(',', array_map(static fn (string $code): string => ltrim($code, '#'), $codes));
    }
}
