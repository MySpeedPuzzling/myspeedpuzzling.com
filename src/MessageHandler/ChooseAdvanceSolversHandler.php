<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use Psr\Clock\ClockInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\OnlineAdvancePermission;
use SpeedPuzzling\Web\Exceptions\OnlineAdvanceRefused;
use SpeedPuzzling\Web\Exceptions\OnlineRoundNotFound;
use SpeedPuzzling\Web\Message\ChooseAdvanceSolvers;
use SpeedPuzzling\Web\Repository\CompetitionParticipantRoundRepository;
use SpeedPuzzling\Web\Repository\OnlineAdvancePermissionRepository;
use SpeedPuzzling\Web\Repository\OnlineRoundRepository;
use SpeedPuzzling\Web\Repository\PlayerRepository;
use SpeedPuzzling\Web\Services\OnlineAdvance\AdvanceSolving;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler]
readonly final class ChooseAdvanceSolversHandler
{
    public function __construct(
        private OnlineRoundRepository $onlineRoundRepository,
        private OnlineAdvancePermissionRepository $permissionRepository,
        private CompetitionParticipantRoundRepository $participantRoundRepository,
        private PlayerRepository $playerRepository,
        private AdvanceSolving $advanceSolving,
        private ClockInterface $clock,
    ) {
    }

    /**
     * @return int how many of the shown people may now
     *
     * @throws OnlineRoundNotFound
     * @throws OnlineAdvanceRefused
     */
    public function __invoke(ChooseAdvanceSolvers $message): int
    {
        $onlineRound = $this->onlineRoundRepository->ofRound($message->roundId);

        if ($onlineRound === null || $onlineRound->round->competition->id->toString() !== strtolower($message->competitionId)) {
            throw new OnlineRoundNotFound();
        }

        $host = $this->playerRepository->get($message->actingPlayerId);
        $roundId = $onlineRound->round->id->toString();
        $chosen = array_fill_keys(array_map(strtolower(...), $message->chosenParticipantIds), true);
        $given = [];

        foreach ($this->permissionRepository->ofRound($roundId) as $permission) {
            $given[$permission->participant->id->toString()] = $permission;
        }

        $count = 0;
        $shown = array_unique(array_map(strtolower(...), $message->shownParticipantIds));

        // Nobody new gets a permission for what no phone could record; taking one away always works. Before any write
        if (
            $this->advanceSolving->isRecordingPossible($onlineRound) === false
            && array_any($shown, static fn (string $id): bool => isset($chosen[$id]) && isset($given[$id]) === false)
        ) {
            throw new OnlineAdvanceRefused(OnlineAdvanceRefused::NO_RECORDING);
        }

        foreach ($shown as $participantId) {
            $permission = $given[$participantId] ?? null;

            if (isset($chosen[$participantId]) === false) {
                if ($permission !== null) {
                    $this->permissionRepository->delete($permission);
                }

                continue;
            }

            if ($permission === null) {
                $memberRound = $this->participantRoundRepository->findOfParticipantInRound($participantId, $roundId);

                // Left the round meanwhile
                if ($memberRound === null) {
                    continue;
                }

                $this->permissionRepository->save(new OnlineAdvancePermission(
                    Uuid::uuid7(),
                    $onlineRound->round,
                    $memberRound->participant,
                    $host,
                    $this->clock->now(),
                ));
            }

            $count++;
        }

        return $count;
    }
}
