<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Exceptions\OnlineStageRefused;
use SpeedPuzzling\Web\Message\RemoveBroadcastSeat;
use SpeedPuzzling\Web\Repository\OnlineBroadcastSeatRepository;
use SpeedPuzzling\Web\Repository\OnlineStageRepository;
use SpeedPuzzling\Web\Repository\PlayerRepository;
use SpeedPuzzling\Web\Value\StageKind;
use SpeedPuzzling\Web\Value\StageRefusal;
use SpeedPuzzling\Web\Value\StageSource;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * A commentator seat removed (RemoveBroadcastSeat): ended for good and out of its day's Broadcast `on_air` (the row's
 * number moves, so an open director page reads it again). Also while "Broadcast" is off - tidying up is always allowed.
 * A seat of another event or one removed already: NotForThisStage.
 */
#[AsMessageHandler]
readonly final class RemoveBroadcastSeatHandler
{
    public function __construct(
        private OnlineBroadcastSeatRepository $seatRepository,
        private OnlineStageRepository $onlineStageRepository,
        private PlayerRepository $playerRepository,
        private ClockInterface $clock,
    ) {
    }

    /**
     * @throws OnlineStageRefused
     */
    public function __invoke(RemoveBroadcastSeat $message): void
    {
        $seat = $this->seatRepository->activeOfCompetition($message->competitionId, $message->seatId)
            ?? throw new OnlineStageRefused(StageRefusal::NotForThisStage);
        $now = $this->clock->now();
        $seat->remove($now);

        $stage = $this->onlineStageRepository->ofDay($message->competitionId, $seat->day, kind: StageKind::Broadcast);
        $source = StageSource::seat($seat->id->toString());

        if ($stage !== null && array_any($stage->onAir(), static fn (StageSource $one): bool => $one->equals($source))) {
            $stage->putOnAir(array_values(array_filter($stage->onAir(), static fn (StageSource $one): bool => !$one->equals($source))));
            $stage->changed($this->playerRepository->get($message->playerId), $now);
        }
    }
}
