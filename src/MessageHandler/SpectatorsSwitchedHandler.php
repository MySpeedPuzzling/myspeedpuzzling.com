<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use Psr\Log\LoggerInterface;
use SpeedPuzzling\Web\Message\RemoveFromLiveVideo;
use SpeedPuzzling\Web\Message\SpectatorsSwitched;
use SpeedPuzzling\Web\Repository\OnlineRoundRepository;
use SpeedPuzzling\Web\Services\OnlineRounds\OnlineRoundSettingsLiveUpdates;
use SpeedPuzzling\Web\Services\Stage\StageDays;
use SpeedPuzzling\Web\Services\Stage\StageSignal;
use SpeedPuzzling\Web\Value\LiveVideoScope;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * "Allow spectators" changed (venue-parts.md §3 "As built: S"), after the commit:
 * - every online round of the event: its phones fetch their state (`settings.studio` = the switch, the link to "Watch
 *   the stage"), OnlineRoundSettingsLiveUpdates;
 * - every day's Stage: `online.stage` (StageSignal), so an open "Watch the stage" reads again - and closes when off;
 * - off: everybody in the days' public stage meetings is taken out at RealtimeKit (RemoveFromLiveVideo, the whole
 *   meeting) - the hosts' and guests' pages publish there no more, so a spectator's key of before receives nothing.
 * Each part on its own: a failure is a warning, the next part goes on (the pages catch up by polling).
 */
#[AsMessageHandler]
readonly final class SpectatorsSwitchedHandler
{
    public function __construct(
        private OnlineRoundRepository $onlineRoundRepository,
        private OnlineRoundSettingsLiveUpdates $settingsLiveUpdates,
        private StageDays $stageDays,
        private StageSignal $stageSignal,
        private MessageBusInterface $messageBus,
        private LoggerInterface $logger,
    ) {
    }

    public function __invoke(SpectatorsSwitched $message): void
    {
        foreach ($this->onlineRoundRepository->ofCompetition($message->competitionId) as $onlineRound) {
            $this->settingsLiveUpdates->settingsChanged($onlineRound->round->id->toString());
        }

        foreach ($this->stageDays->allOf($message->competitionId) as $day) {
            $this->stageSignal->changed($day);

            if ($message->allowed) {
                continue;
            }

            try {
                $this->messageBus->dispatch(new RemoveFromLiveVideo(
                    competitionId: $message->competitionId,
                    participantIds: [],
                    scope: LiveVideoScope::stage($day->firstRound())->value,
                    everybody: true,
                ));
            } catch (\Throwable $e) {
                $this->logger->warning('The public stage meeting could not be emptied after spectators were turned off', [
                    'competition_id' => $message->competitionId,
                    'exception' => $e,
                ]);
            }
        }
    }
}
