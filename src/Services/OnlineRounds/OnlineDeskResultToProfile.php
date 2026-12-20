<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\OnlineRounds;

use SpeedPuzzling\Web\Entity\CompetitionParticipantRound;
use SpeedPuzzling\Web\Entity\CompetitionRound;
use SpeedPuzzling\Web\Entity\CompetitionTeam;
use SpeedPuzzling\Web\Message\AddOnlineResultToProfile;
use SpeedPuzzling\Web\Repository\OnlineRoundRepository;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\DispatchAfterCurrentBusStamp;

/**
 * A host changed or removed an official result of an online round at the results desk (RecordRoundResultsHandler): the
 * result that went to the profile follows it after the commit - a removed one (also "did not start") is taken off, also
 * when the results are published already. A first result typed at the desk waits for the publishing, as ever
 * (QueueOnlineResultsToProfileWhenPublished). AddOnlineResultToProfile reads everything again and never touches a result
 * the player changed.
 */
readonly final class OnlineDeskResultToProfile
{
    public function __construct(
        private OnlineRoundRepository $onlineRoundRepository,
        private MessageBusInterface $messageBus,
    ) {
    }

    /**
     * @param array<string, CompetitionParticipantRound|CompetitionTeam> $entries ref => an entry that had a result before
     * @param list<CompetitionParticipantRound> $rows every person of the round
     */
    public function changed(CompetitionRound $round, array $entries, array $rows): void
    {
        $roundId = $round->id->toString();

        if ($entries === [] || $this->onlineRoundRepository->ofRound($roundId) === null) {
            return;
        }

        foreach ($entries as $entry) {
            foreach ($rows as $row) {
                if (($row === $entry || $row->team === $entry) && $row->participant->isGoing()) {
                    $this->messageBus->dispatch(
                        new AddOnlineResultToProfile($roundId, $row->participant->id->toString()),
                        [new DispatchAfterCurrentBusStamp()],
                    );

                    // One member stands for the whole pair or team
                    break;
                }
            }
        }
    }
}
