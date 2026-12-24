<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use Psr\Clock\ClockInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\OnlineStage;
use SpeedPuzzling\Web\Exceptions\OnlineStageRefused;
use SpeedPuzzling\Web\Message\ChangeBroadcastShow;
use SpeedPuzzling\Web\Repository\CompetitionRepository;
use SpeedPuzzling\Web\Repository\OnlineStageRepository;
use SpeedPuzzling\Web\Repository\OnlineStageSettingsRepository;
use SpeedPuzzling\Web\Repository\PlayerRepository;
use SpeedPuzzling\Web\Services\Stage\StageDays;
use SpeedPuzzling\Web\Value\BroadcastOverlays;
use SpeedPuzzling\Web\Value\StageKind;
use SpeedPuzzling\Web\Value\StageRefusal;
use SpeedPuzzling\Web\Value\StageSourceKind;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * An overlay or "Hide from the broadcast" (venue-parts.md §3 "As built: B"): the day's broadcast row is made on the first
 * change, like a click (SetOnlineStageHandler), and every change is a new number. Only hosts and guests (a participant)
 * can be hidden; an unknown overlay changes nothing.
 */
#[AsMessageHandler]
readonly final class ChangeBroadcastShowHandler
{
    public function __construct(
        private CompetitionRepository $competitionRepository,
        private PlayerRepository $playerRepository,
        private OnlineStageRepository $onlineStageRepository,
        private OnlineStageSettingsRepository $settingsRepository,
        private StageDays $stageDays,
        private ClockInterface $clock,
    ) {
    }

    /**
     * @throws OnlineStageRefused
     */
    public function __invoke(ChangeBroadcastShow $message): void
    {
        $day = $this->stageDays->ofScope($message->competitionId, $message->scope)
            ?? throw new OnlineStageRefused(StageRefusal::UnknownDay);

        if ($this->settingsRepository->switchesOf($message->competitionId)->broadcastEnabled === false) {
            throw new OnlineStageRefused(StageRefusal::BroadcastOff);
        }

        $source = $message->source;

        if ($source !== null && $source->kind !== StageSourceKind::Host && $source->kind !== StageSourceKind::Participant) {
            throw new OnlineStageRefused(StageRefusal::NotForThisStage);
        }

        $now = $this->clock->now();
        $date = StageDays::dateOf($day);
        $stage = $this->onlineStageRepository->ofDay($message->competitionId, $date, kind: StageKind::Broadcast);

        if ($stage === null) {
            $stage = new OnlineStage(Uuid::uuid7(), $this->competitionRepository->get($message->competitionId), $date, null, $now, StageKind::Broadcast);
            $this->onlineStageRepository->save($stage);
        }

        $show = BroadcastOverlays::fromStored($stage->overlays);

        if ($message->overlay !== null) {
            $show = $show->with($message->overlay, $message->on);
        }

        if ($source !== null) {
            $show = $show->hiding($source, !$message->on);
        }

        $stage->overlays = $show->toStored();
        $stage->changed($this->playerRepository->get($message->playerId), $now);
    }
}
