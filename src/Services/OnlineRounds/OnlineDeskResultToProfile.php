<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\OnlineRounds;

use SpeedPuzzling\Web\Entity\CompetitionParticipantRound;
use SpeedPuzzling\Web\Entity\CompetitionRound;
use SpeedPuzzling\Web\Entity\CompetitionTeam;
use SpeedPuzzling\Web\Message\AddOnlineResultToProfile;
use SpeedPuzzling\Web\Repository\OnlineProfileResultRepository;
use SpeedPuzzling\Web\Repository\OnlineRoundRepository;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\DispatchAfterCurrentBusStamp;

/**
 * A host changed or removed an official result of an online round at the results desk (RecordRoundResultsHandler): the
 * result that went to the profile follows it after the commit. Published results: every change. Before the publishing only
 * a removal ("did not start" too) of a result that is on the profile - a typed value waits for it
 * (QueueOnlineResultsToProfileWhenPublished). The rule itself is AddOnlineResultToProfileHandler's, whoever asks; here it
 * only saves messages that would do nothing.
 */
readonly final class OnlineDeskResultToProfile
{
    public function __construct(
        private OnlineRoundRepository $onlineRoundRepository,
        private OnlineProfileResultRepository $profileResultRepository,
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

        $published = $round->areResultsPublished();

        if ($published === false) {
            $entries = array_filter($entries, static fn (CompetitionParticipantRound|CompetitionTeam $entry): bool => $entry->officialResult()->isNone() || $entry->officialResult()->didNotStart);
        }

        if ($entries === [] || $this->onlineRoundRepository->ofRound($roundId) === null) {
            return;
        }

        if ($published === false) {
            $entries = array_intersect_key($entries, array_flip($this->profileResultRepository->entryRefsOnProfiles($roundId)));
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
