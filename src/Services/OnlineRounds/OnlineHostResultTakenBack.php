<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\OnlineRounds;

use DateTimeImmutable;
use SpeedPuzzling\Web\Entity\CompetitionParticipantRound;
use SpeedPuzzling\Web\Entity\CompetitionRound;
use SpeedPuzzling\Web\Entity\CompetitionTeam;
use SpeedPuzzling\Web\Entity\OnlineEntry;
use SpeedPuzzling\Web\Entity\Player;
use SpeedPuzzling\Web\Message\AutoConfirmOnlineFinish;
use SpeedPuzzling\Web\Repository\OnlineEntryRepository;
use SpeedPuzzling\Web\Repository\OnlineRoundRepository;
use SpeedPuzzling\Web\Results\OnlineRemovedResult;
use SpeedPuzzling\Web\Value\OnlineAutoConfirmTiming;
use SpeedPuzzling\Web\Value\OnlineReviewAssessment;
use SpeedPuzzling\Web\Value\OnlineReviewStatus;
use SpeedPuzzling\Web\Value\RoundClock;
use SpeedPuzzling\Web\Value\RoundEntryResult;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\DelayStamp;
use Symfony\Component\Messenger\Stamp\DispatchAfterCurrentBusStamp;

/**
 * A host removed an official result of an online round (RecordRoundResultsHandler, in its transaction):
 *
 * - **a result a person had entered** over the player's own Done: the Done counts again, so in a round that confirms by
 *   itself its automatic confirmation is asked for once more. The one asked for by the tap may have come while the host's
 *   result stood and done nothing (OnlineAutoConfirmation: a person's result always wins) - without this the own time
 *   stayed "being verified" until the round ended. As after a Done: OnlineAutoConfirmTiming::DELAY_MS later, every rule
 *   read again then - the host has that time to type the right result, too. An own time recorded before the host's result
 *   is pending again;
 * - **the own time itself** - recorded automatically, or the same one a host typed over it: it was this time they did not
 *   want. Remembered on the online entry (OnlineEntry::automaticResultRemoved()), so it does not come back after anything
 *   they type and take back later. A Reset forgets it with the run.
 *
 * What a host confirmed in the review stays decided. Published results are final: nothing comes back to them by itself,
 * here and when they are published before the queued confirmation runs (OnlineAutoConfirmation).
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
     * @param list<OnlineRemovedResult> $removed in the order they were removed - an entry may hold a result again by now
     */
    public function removed(CompetitionRound $round, array $removed, Player $by, DateTimeImmutable $at): void
    {
        if ($removed === []) {
            return;
        }

        $onlineRound = $this->onlineRoundRepository->ofRound($round->id->toString());

        if ($onlineRound === null) {
            return;
        }

        $asksAgain = $onlineRound->confirmsAutomatically() && $round->areResultsPublished() === false;
        $asked = [];

        foreach ($removed as $removal) {
            $onlineEntry = $this->onlineEntryOf($removal->entry);

            if ($onlineEntry === null) {
                continue;
            }

            if ($onlineEntry->autoConfirmedAt !== null && ($removal->enteredByPerson === false || $removal->result->equals(self::recorded($onlineEntry, $round, $at)))) {
                $onlineEntry->automaticResultRemoved($by, $at);
            }

            if (
                $asksAgain === false
                || $onlineEntry->isAutomaticResultRemoved()
                || $removal->entry->officialResult()->isNone() === false
                || isset($asked[$onlineEntry->id->toString()])
            ) {
                continue;
            }

            if ($onlineEntry->autoConfirmedAt !== null) {
                $onlineEntry->withdrawAutomaticConfirmation();
            }

            // Confirmed in the review
            if ($onlineEntry->reviewStatus === OnlineReviewStatus::Confirmed) {
                continue;
            }

            $asked[$onlineEntry->id->toString()] = true;
            $this->messageBus->dispatch(
                new AutoConfirmOnlineFinish($round->competition->id->toString(), $round->id->toString(), $onlineEntry->entry->participant->id->toString()),
                [new DelayStamp(OnlineAutoConfirmTiming::DELAY_MS), new DispatchAfterCurrentBusStamp()],
            );
        }
    }

    private function onlineEntryOf(CompetitionParticipantRound|CompetitionTeam $entry): null|OnlineEntry
    {
        $row = $entry instanceof CompetitionTeam ? $entry->onlineEntryRow() : $entry;

        return $row === null ? null : $this->onlineEntryRepository->ofEntry($row->id->toString());
    }

    /**
     * What the automatic confirmation recorded: the Done's time, or the pieces reported at the time-up
     */
    private static function recorded(OnlineEntry $onlineEntry, CompetitionRound $round, DateTimeImmutable $at): RoundEntryResult
    {
        if ($onlineEntry->confirmedMomentMs === null) {
            $pieces = $onlineEntry->reportedPieces === null
                ? null
                : OnlineReviewAssessment::piecesPlaced($onlineEntry->reportedMeasure?->value, $onlineEntry->reportedPieces, $round->singlePuzzlePiecesCount());

            return $pieces === null ? RoundEntryResult::none() : RoundEntryResult::unfinished($pieces);
        }

        $startedAtMs = RoundClock::fromRound($round, $at)->startedAtMs;

        return $startedAtMs === null ? RoundEntryResult::none() : RoundEntryResult::finished(intdiv($onlineEntry->confirmedMomentMs - $startedAtMs, 1000));
    }
}
