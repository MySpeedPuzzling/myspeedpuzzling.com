<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\OnlineRounds;

use SpeedPuzzling\Web\Entity\CompetitionParticipantRound;
use SpeedPuzzling\Web\Entity\CompetitionRound;
use SpeedPuzzling\Web\Entity\CompetitionTeam;
use SpeedPuzzling\Web\Message\AutoConfirmOnlineFinish;
use SpeedPuzzling\Web\Repository\OnlineEntryRepository;
use SpeedPuzzling\Web\Repository\OnlineRoundRepository;
use SpeedPuzzling\Web\Value\OnlineAutoConfirmTiming;
use SpeedPuzzling\Web\Value\OnlineReviewStatus;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\DelayStamp;
use Symfony\Component\Messenger\Stamp\DispatchAfterCurrentBusStamp;

/**
 * A host took back a result a person had entered for somebody of a round that confirms by itself (RecordRoundResultsHandler):
 * their own Done counts again, so its automatic confirmation is asked for once more. The one asked for by the tap may have
 * come while the host's result stood and done nothing (OnlineAutoConfirmation: a person's result always wins) - without this
 * the own time stayed "being verified" until the round ended.
 *
 * As after a Done: OnlineAutoConfirmTiming::DELAY_MS later, every rule read again then - the host has that time to type the
 * right result, too. An own time recorded before the host's result is pending again. What a host confirmed in the review
 * stays decided, and so does an **automatic** result a host removed: it was the own time itself they did not want (the
 * caller never passes it here).
 */
readonly final class OnlineHostResultTakenBack
{
    public function __construct(
        private OnlineRoundRepository $onlineRoundRepository,
        private OnlineEntryRepository $onlineEntryRepository,
        private MessageBusInterface $messageBus,
    ) {
    }

    /**
     * @param list<CompetitionParticipantRound|CompetitionTeam> $entries whose result, entered by a person, is gone
     */
    public function confirmOwnFinishesAgain(CompetitionRound $round, array $entries): void
    {
        if ($entries === [] || $this->onlineRoundRepository->ofRound($round->id->toString())?->confirmsAutomatically() !== true) {
            return;
        }

        foreach ($entries as $entry) {
            $row = $entry instanceof CompetitionTeam ? $entry->onlineEntryRow() : $entry;
            $onlineEntry = $row === null ? null : $this->onlineEntryRepository->ofEntry($row->id->toString());

            if ($onlineEntry === null) {
                continue;
            }

            if ($onlineEntry->autoConfirmedAt !== null) {
                $onlineEntry->withdrawAutomaticConfirmation();
            }

            if ($onlineEntry->reviewStatus === OnlineReviewStatus::Confirmed) {
                continue;
            }

            $this->messageBus->dispatch(
                new AutoConfirmOnlineFinish($round->competition->id->toString(), $round->id->toString(), $onlineEntry->entry->participant->id->toString()),
                [new DelayStamp(OnlineAutoConfirmTiming::DELAY_MS), new DispatchAfterCurrentBusStamp()],
            );
        }
    }
}
