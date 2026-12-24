<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use Psr\Clock\ClockInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\OnlineStageSettings;
use SpeedPuzzling\Web\Exceptions\CompetitionNotFound;
use SpeedPuzzling\Web\Message\ChangeOnlineStageSettings;
use SpeedPuzzling\Web\Message\SignalOnlineEventPeopleChanged;
use SpeedPuzzling\Web\Message\SpectatorsSwitched;
use SpeedPuzzling\Web\Repository\CompetitionRepository;
use SpeedPuzzling\Web\Repository\OnlineBroadcastSeatRepository;
use SpeedPuzzling\Web\Repository\OnlineStageRepository;
use SpeedPuzzling\Web\Repository\OnlineStageSettingsRepository;
use SpeedPuzzling\Web\Repository\PlayerRepository;
use SpeedPuzzling\Web\Value\StageKind;
use SpeedPuzzling\Web\Value\StageSource;
use SpeedPuzzling\Web\Value\StageSourceKind;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\DispatchAfterCurrentBusStamp;

/**
 * One of the event's Stage and Broadcast switches (venue-parts.md §3 "As built: A0"), merged under the event's StageLock:
 * - the row is made on the first change (none = all off);
 * - Broadcast on records since when (`broadcastEnabledAt`, the Live wall's consent rule), off drops the program link,
 *   revokes every commentator link (a removed seat) and takes the hosts' seats off the air;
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
        private OnlineBroadcastSeatRepository $seatRepository,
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

        // Read here, under the lock: the other two switches are what is stored now, never what the host's page showed
        $before = $settings->switches();
        $after = $message->switch->appliedTo($before, $message->on);
        $player = $this->playerRepository->get($message->playerId);
        $settings->change($after, $player, $now);

        if ($after->stageScreenShare === false) {
            foreach ($this->onlineStageRepository->ofCompetition($message->competitionId) as $stage) {
                if ($stage->kind === StageKind::Stage && $stage->screen() !== null) {
                    $stage->shareScreen(null);
                    $stage->changed($player, $now);
                }
            }
        }

        // "Allow spectators" (PR S): the phones, the watch pages and - off - the public stage meetings hear of it after the commit
        if ($before->spectatorsAllowed !== $after->spectatorsAllowed) {
            $this->messageBus->dispatch(new SpectatorsSwitched($message->competitionId, $after->spectatorsAllowed), [new DispatchAfterCurrentBusStamp()]);
        }

        // "Broadcast" off revokes every commentator link (as the program link: a new one after it is on again) and takes
        // the hosts' seats off the air - turned on again, nobody is on air by an old choice
        if ($before->broadcastEnabled && $after->broadcastEnabled === false) {
            foreach ($this->seatRepository->activeOf($message->competitionId) as $seat) {
                if ($seat->host === null) {
                    $seat->remove($now);
                }
            }

            foreach ($this->onlineStageRepository->ofCompetition($message->competitionId) as $stage) {
                $staying = array_values(array_filter($stage->onAir(), static fn (StageSource $source): bool => $source->kind !== StageSourceKind::Seat));

                if ($stage->kind === StageKind::Broadcast && count($staying) !== count($stage->onAir())) {
                    $stage->putOnAir($staying);
                    $stage->changed($player, $now);
                }
            }
        }

        if ($before->broadcastEnabled !== $after->broadcastEnabled) {
            $this->messageBus->dispatch(new SignalOnlineEventPeopleChanged($message->competitionId), [new DispatchAfterCurrentBusStamp()]);
        }
    }
}
