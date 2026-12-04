<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Exceptions;

use Symfony\Component\HttpKernel\Exception\UnprocessableEntityHttpException;

/**
 * A league rule out of its range or of a wrong type (LeagueRules) - `field` names the rule.
 */
final class InvalidLeagueRules extends UnprocessableEntityHttpException
{
    public function __construct(
        readonly public string $field,
        string $message,
    ) {
        parent::__construct($message);
    }
}
