<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Exceptions;

use Symfony\Component\HttpKernel\Exception\UnprocessableEntityHttpException;

/**
 * A participant that cannot be linked to a league team: its event holds no round of the league.
 */
final class LeagueLinkRefused extends UnprocessableEntityHttpException
{
    public const string NOT_IN_LEAGUE = 'not_in_league';

    public function __construct(
        readonly public string $reason,
    ) {
        parent::__construct(sprintf('The participant cannot be linked: %s.', $reason));
    }
}
