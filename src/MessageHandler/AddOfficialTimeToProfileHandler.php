<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use SpeedPuzzling\Web\Exceptions\OfficialTimeNotAdded;
use SpeedPuzzling\Web\Message\AddOfficialTimeToProfile;
use SpeedPuzzling\Web\Message\AddPuzzleSolvingTime;
use SpeedPuzzling\Web\Message\AddUnfinishedPuzzleSolvingTime;
use SpeedPuzzling\Web\Query\IsRoundPuzzleUnboxed;
use SpeedPuzzling\Web\Repository\PlayerRepository;
use SpeedPuzzling\Web\Results\OfficialEntryTime;
use SpeedPuzzling\Web\Results\OwnOfficialTime;
use SpeedPuzzling\Web\Services\RoundResults\OfficialEntryTimePrefill;
use SpeedPuzzling\Web\Services\RoundResults\OfficialTimesSavedTogether;
use SpeedPuzzling\Web\Services\RoundResults\OwnOfficialTimes;
use SpeedPuzzling\Web\Value\OfficialEntryProfileState;
use SpeedPuzzling\Web\Value\SolvingTime;
use SpeedPuzzling\Web\Value\SolvingTimeSource;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * Saves one ticked row of "Your official times" as "Add to my profile" and a tap on Save would
 * (docs/features/competitions-management/official-results.md "Several at once"). Under its lock everything is read again:
 * the row by the list's own rule, whether it still raises no question, and what is saved by the reader the add form is
 * filled in from (OfficialEntryTimePrefill). The write is the form's own message.
 */
#[AsMessageHandler]
readonly final class AddOfficialTimeToProfileHandler
{
    public function __construct(
        private PlayerRepository $playerRepository,
        private OwnOfficialTimes $ownOfficialTimes,
        private OfficialTimesSavedTogether $officialTimesSavedTogether,
        private OfficialEntryTimePrefill $officialEntryTimePrefill,
        private IsRoundPuzzleUnboxed $isRoundPuzzleUnboxed,
        private MessageBusInterface $commandBus,
    ) {
    }

    /**
     * @throws OfficialTimeNotAdded
     */
    public function __invoke(AddOfficialTimeToProfile $message): void
    {
        $player = $this->playerRepository->get($message->playerId);
        $time = array_find(
            $this->ownOfficialTimes->ofCompetition($message->competitionId, $message->playerId)->times ?? [],
            static fn (OwnOfficialTime $time): bool => $time->choice()->toString() === $message->choice->toString(),
        );

        if ($time === null || $player->userId === null) {
            throw new OfficialTimeNotAdded();
        }

        // The button tapped twice, or the same time added in another tab: what the player asked for is done
        if ($time->state === OfficialEntryProfileState::OnProfile && $this->officialTimesSavedTogether->isOnProfile($time, $message->competitionId, $message->playerId)) {
            return;
        }

        if ($this->officialTimesSavedTogether->mark([$time], $message->competitionId, $message->playerId, $player->code)[0]->canBeSavedTogether === false) {
            throw new OfficialTimeNotAdded();
        }

        $entry = $this->officialEntryTimePrefill->forViewer($message->competitionId, $time->entryRef, $message->playerId, $player->name, null, $time->roundPuzzleId);

        if ($entry === null || $entry->isGroup() || $entry->puzzleId !== $time->puzzleId || $entry->seconds !== $time->seconds || $entry->piecesPlaced !== $time->piecesPlaced) {
            throw new OfficialTimeNotAdded();
        }

        $this->commandBus->dispatch($this->save($message, $player->userId, $entry));
    }

    private function save(AddOfficialTimeToProfile $message, string $userId, OfficialEntryTime $entry): AddPuzzleSolvingTime|AddUnfinishedPuzzleSolvingTime
    {
        $unboxed = $entry->roundId !== null && $this->isRoundPuzzleUnboxed->of($entry->roundId, $entry->puzzleId);

        return $entry->seconds !== null
            ? new AddPuzzleSolvingTime(
                timeId: $message->timeId,
                userId: $userId,
                puzzleId: $entry->puzzleId,
                competitionId: $message->competitionId,
                time: (string) new SolvingTime($entry->seconds)->toTimeString(),
                comment: null,
                finishedPuzzlesPhoto: null,
                groupPlayers: [],
                finishedAt: $entry->finishedAt,
                firstAttempt: $message->firstAttempt,
                unboxed: $unboxed,
                roundId: $entry->roundId,
                createdVia: SolvingTimeSource::OfficialEntry,
            )
            : new AddUnfinishedPuzzleSolvingTime(
                timeId: $message->timeId,
                userId: $userId,
                puzzleId: $entry->puzzleId,
                competitionId: $message->competitionId,
                piecesPlaced: (int) $entry->piecesPlaced,
                totalTime: null,
                comment: null,
                finishedPuzzlesPhoto: null,
                groupPlayers: [],
                finishedAt: $entry->finishedAt,
                firstAttempt: $message->firstAttempt,
                unboxed: $unboxed,
                roundId: $entry->roundId,
                createdVia: SolvingTimeSource::OfficialEntry,
                keptGoingSeconds: $entry->keptGoingSeconds,
            );
    }
}
