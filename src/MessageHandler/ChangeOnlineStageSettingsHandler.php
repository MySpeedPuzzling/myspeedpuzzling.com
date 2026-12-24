<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use Psr\Clock\ClockInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\OnlineStageSettings;
use SpeedPuzzling\Web\Exceptions\CompetitionNotFound;
use SpeedPuzzling\Web\Message\ChangeOnlineStageSettings;
use SpeedPuzzling\Web\Message\SignalOnlineEventPeopleChanged;
use SpeedPuzzling\Web\Repository\CompetitionRepository;
use SpeedPuzzling\Web\Repository\OnlineStageRepository;
use SpeedPuzzling\Web\Repository\OnlineStageSettingsRepository;
use SpeedPuzzling\Web\Repository\PlayerRepository;
use SpeedPuzzling\Web\Value\StageKind;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\DispatchAfterCurrentBusStamp;

/**
 * The event's Stage and Broadcast switches (venue-parts.md §3 "As built: A0"), under the event's StageLock:
 * - the row is made on the first change (none = all off);
 * - Broadcast on records since when (`broadcastEnabledAt`, the Live wall's consent rule), off drops the program link;
 * - "Screen share on the stage" off takes a screen shared on a day's Stage off at once (a new number: the pages read again);
 * - Broadcast on or off is a new way into a line-up (the program's wall): SignalOnlineEventPeopleChanged after the commit.
 */
#[AsMessageHandler]
readonly final class ChangeOnlineStageSettingsHandler
{
    public function __construct(
        private CompetitionRepository $competitionRepository,
        private PlayerRepository $playerRepository,
        private OnlineStageSettingsRepository $settingsRepository,
        private OnlineStageRepository $onlineStageRepository,
        private MessageBusInterface $messageBus,
        private ClockInterface $clock,
    ) {
    }

    /**
     * @throws CompetitionNotFound
     */
    public function __invoke(ChangeOnlineStageSettings $message): void
    {
        $now = $this->clock->now();
        $settings = $this->settingsRepository->ofCompetition($message->competitionId);

        if ($settings === null) {
            $settings = new OnlineStageSettings(Uuid::uuid7(), $this->competitionRepository->get($message->competitionId), $now);
            $this->settingsRepository->save($settings);
        }

        $before = $settings->switches();
        $player = $this->playerRepository->get($message->playerId);
        $settings->change($message->switches, $player, $now);

        if ($message->switches->stageScreenShare === false) {
            foreach ($this->onlineStageRepository->ofCompetition($message->competitionId) as $stage) {
                if ($stage->kind === StageKind::Stage && $stage->screen() !== null) {
                    $stage->shareScreen(null);
                    $stage->changed($player, $now);
                }
            }
        }

        if ($before->broadcastEnabled !== $message->switches->broadcastEnabled) {
            $this->messageBus->dispatch(new SignalOnlineEventPeopleChanged($message->competitionId), [new DispatchAfterCurrentBusStamp()]);
        }
    }
}
