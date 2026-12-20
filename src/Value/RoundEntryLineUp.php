<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

/**
 * Who played a pair's/team's result (official-results.md "Who played"): null = everyone of the pair/team played (the
 * default, never stored as a value), `one_missing` = somebody of it was missing and the others played alone,
 * `substitute` = somebody played in a missing person's place. A fact of the result on the event side - only a
 * pair/team entry with a result (finished or not) has one; a league reads it (README "Who played").
 *
 * The result does not say which person was missing or who stood in, so nobody of the entry is offered the result as
 * their own (GetPublishedRoundResults) while it carries a value.
 */
enum RoundEntryLineUp: string
{
    case OneMissing = 'one_missing';
    case Substitute = 'substitute';

    // How the internal API says "everyone played" (null in the official results wire format)
    public const string EVERYONE = 'everyone';

    /**
     * The wire value of the `line_up` field (null, "one_missing", "substitute")
     *
     * @throws \InvalidArgumentException
     */
    public static function fromWire(mixed $value): null|self
    {
        if ($value === null) {
            return null;
        }

        return is_string($value) ? self::tryFrom($value) ?? throw new \InvalidArgumentException('Unknown line-up.') : throw new \InvalidArgumentException('A line-up is a string or null.');
    }
}
