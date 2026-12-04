<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

use SpeedPuzzling\Web\Services\MessengerMiddleware\SerializedByLock;
use SpeedPuzzling\Web\Value\League\LeagueLock;

/**
 * "Publish" on the league wizard's review (creation-wizard.md "A league"): the league's draft home series
 * (PublishCompetitionSeries - its other drafts keep their own flags), each draft event holding the league's nights
 * (PublishCompetition - a pending one enters the approval queue as on the event wizard), then the league
 * (PublishLeague) - one transaction under the league's lock. Only the events of this league's nights are touched, never
 * another draft of the same series. An orchestration of existing messages.
 */
readonly final class PublishLeagueWizard implements SerializedByLock
{
    /**
     * @param list<PublishCompetition> $events
     */
    public function __construct(
        public PublishLeague $league,
        public array $events,
        public null|PublishCompetitionSeries $series = null,
    ) {
    }

    public function lockKey(): string
    {
        return LeagueLock::key($this->league->leagueId);
    }
}
