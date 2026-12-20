<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use SpeedPuzzling\Web\Entity\CompetitionParticipantRound;
use SpeedPuzzling\Web\Events\OfficialRoundResultsPublished;
use SpeedPuzzling\Web\Exceptions\CompetitionRoundNotFound;
use SpeedPuzzling\Web\Message\AddOnlineResultToProfile;
use SpeedPuzzling\Web\Repository\CompetitionParticipantRoundRepository;
use SpeedPuzzling\Web\Repository\CompetitionRoundRepository;
use SpeedPuzzling\Web\Repository\OnlineRoundRepository;
use SpeedPuzzling\Web\Value\RoundCategory;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * An online round's results were published (or its event published / approved): every entry's result goes to the
 * profile now (docs/features/online-competitions/venue-parts.md §1 "The result goes to the profile") - also the
 * results entered at the desk or the sheet, and those confirmed while the event was a draft. One message per entry
 * (a pair/team once); each reads everything again and adds nothing twice.
 */
#[AsMessageHandler]
readonly final class QueueOnlineResultsToProfileWhenPublished
{
    public function __construct(
        private CompetitionRoundRepository $roundRepository,
        private OnlineRoundRepository $onlineRoundRepository,
        private CompetitionParticipantRoundRepository $participantRoundRepository,
        private MessageBusInterface $messageBus,
    ) {
    }

    public function __invoke(OfficialRoundResultsPublished $event): void
    {
        $roundId = $event->roundId->toString();

        if ($this->onlineRoundRepository->ofRound($roundId) === null) {
            return;
        }

        try {
            $round = $this->roundRepository->get($roundId);
        } catch (CompetitionRoundNotFound) {
            return;
        }

        $teams = [];

        foreach ($this->participantRoundRepository->findByRound($round) as $entry) {
            if (self::queued($entry, $teams)) {
                continue;
            }

            $this->messageBus->dispatch(new AddOnlineResultToProfile($roundId, $entry->participant->id->toString()));
        }
    }

    /**
     * @param array<string, true> $teams
     */
    private static function queued(CompetitionParticipantRound $entry, array &$teams): bool
    {
        if ($entry->participant->isGoing() === false) {
            return true;
        }

        if ($entry->round->category === RoundCategory::Solo) {
            return false;
        }

        $teamId = $entry->team?->id->toString();

        if ($teamId === null || isset($teams[$teamId])) {
            return true;
        }

        $teams[$teamId] = true;

        return false;
    }
}
