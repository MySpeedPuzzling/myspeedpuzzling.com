<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Exceptions;

use Symfony\Component\HttpKernel\Exception\UnprocessableEntityHttpException;

/**
 * A round the league does not take into a week (SetLeagueWeeks, AddRoundsToLeague) - `reason` is one of the constants.
 * A round of an event outside the league's home is not refused (J16): it needs the league's category and the acting
 * player's right to edit its event, and the organiser page labels it.
 */
final class LeagueRoundRefused extends UnprocessableEntityHttpException
{
    // No such round
    public const string UNKNOWN = 'unknown';
    // Not of the league's category
    public const string CATEGORY = 'category';
    // The same round for the same league division twice
    public const string DUPLICATE = 'duplicate';

    public function __construct(
        readonly public string $roundId,
        readonly public string $reason,
    ) {
        parent::__construct(sprintf('The round %s cannot be added to the league: %s.', $roundId, $reason));
    }
}
