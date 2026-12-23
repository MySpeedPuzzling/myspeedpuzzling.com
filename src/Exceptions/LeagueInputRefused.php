<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Exceptions;

use Symfony\Component\HttpKernel\Exception\UnprocessableEntityHttpException;

/**
 * A league write with an input the league cannot take - `field` names it, `reason` is one of the constants (the forms
 * and the API translate it).
 */
final class LeagueInputRefused extends UnprocessableEntityHttpException
{
    // A name empty after trimming
    public const string EMPTY = 'empty';
    // Longer than the column
    public const string TOO_LONG = 'too_long';
    // Two divisions, sides or teams… with the same name (case ignored)
    public const string DUPLICATE = 'duplicate';
    // More than the league can hold (League::MAX_*)
    public const string TOO_MANY = 'too_many';
    // An id that is not one of the league's (division, side, week)
    public const string UNKNOWN = 'unknown';
    // The league has divisions and the team / week round names none
    public const string DIVISION_REQUIRED = 'division_required';
    // The league has no divisions and a division was named
    public const string DIVISION_NOT_ALLOWED = 'division_not_allowed';
    // An address that is not lower case words joined by hyphens
    public const string INVALID_SLUG = 'invalid_slug';
    // A place holding `|` or a control character (LeaguePlaceName::isAllowed())
    public const string INVALID_CHARACTERS = 'invalid_characters';
    // A number of copies outside 1..LeaguePuzzleSetItem::MAX_COPIES
    public const string OUT_OF_RANGE = 'out_of_range';
    // A place of the puzzle plan that holds a result
    public const string ALREADY_PLAYED = 'already_played';
    // Nights that would leave the league, by somebody who could not put them back (a league's manager)
    public const string NIGHTS_NOT_YOURS = 'nights_not_yours';

    public function __construct(
        readonly public string $field,
        readonly public string $reason,
        string $message = '',
    ) {
        parent::__construct($message !== '' ? $message : sprintf('%s: %s', $field, $reason));
    }
}
