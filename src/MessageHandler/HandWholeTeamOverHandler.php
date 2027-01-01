<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use SpeedPuzzling\Web\Exceptions\WholeTeamRefused;
use SpeedPuzzling\Web\Message\HandWholeTeamOver;
use SpeedPuzzling\Web\Services\RoundRegistrations;
use SpeedPuzzling\Web\Services\WholeTeamNotifications;
use SpeedPuzzling\Web\Services\WholeTeams;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * Only to somebody who took their place with an account: nobody else could look after it.
 */
#[AsMessageHandler]
readonly final class HandWholeTeamOverHandler
{
    public function __construct(
        private WholeTeams $wholeTeams,
        private RoundRegistrations $roundRegistrations,
        private WholeTeamNotifications $changes,
    ) {
    }

    /**
     * @throws WholeTeamRefused
     */
    public function __invoke(HandWholeTeamOver $message): void
    {
        [$registration, $entry] = $this->wholeTeams->ledBy($message->actor);
        $this->wholeTeams->mustBeAhead($entry);
        $to = $this->wholeTeams->whoTookTheirPlace($registration, $message->participantId);

        $this->roundRegistrations->handTeamOver($registration, $to);
        $this->changes->handedOver($registration, $entry->participant, $to);
    }
}
