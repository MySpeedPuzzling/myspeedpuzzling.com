<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

use SpeedPuzzling\Web\Services\MessengerMiddleware\SerializedByLock;
use SpeedPuzzling\Web\Value\League\LeagueLock;

/**
 * The league wizard's first save ("What's your league called, and who plays?" - creation-wizard.md "A league"): the
 * league's new home series when the organiser asked for one (AddCompetitionSeries, a draft) and the league itself
 * (CreateLeague) in one transaction under the league's lock. Sent twice (a double submit, the back button), the second
 * one finds the league and creates nothing. An orchestration of existing messages, no domain concept of its own.
 */
readonly final class StartLeagueWizard implements SerializedByLock
{
    public function __construct(
        public CreateLeague $league,
        public null|AddCompetitionSeries $newSeries = null,
    ) {
        if ($newSeries !== null && ($newSeries->isDraft === false || $league->seriesId !== $newSeries->seriesId->toString())) {
            throw new \InvalidArgumentException('A new home is a draft series, the home of the league created.');
        }
    }

    public function lockKey(): string
    {
        return LeagueLock::key($this->league->leagueId->toString());
    }
}
