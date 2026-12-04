<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Exceptions;

use Symfony\Component\HttpKernel\Exception\UnprocessableEntityHttpException;

/**
 * No strategy of the rule family is registered under the key (a typo in an API body, or a strategy removed since a
 * league stored it). LeagueRulesValidator refuses it; LeagueRulesResolver reads the family default instead and the
 * organiser page warns.
 */
final class UnknownLeagueRule extends UnprocessableEntityHttpException
{
    public function __construct(
        readonly public string $family,
        readonly public string $key,
    ) {
        parent::__construct(sprintf('No %s rule "%s".', $family, $key));
    }
}
