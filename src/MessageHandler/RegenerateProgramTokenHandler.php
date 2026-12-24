<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Exceptions\OnlineStageRefused;
use SpeedPuzzling\Web\Message\RegenerateProgramToken;
use SpeedPuzzling\Web\Repository\OnlineStageSettingsRepository;
use SpeedPuzzling\Web\Repository\PlayerRepository;
use SpeedPuzzling\Web\Value\StageRefusal;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * The program page's link for OBS made anew (venue-parts.md §3 "As built: A0"): only the new hash is kept, so the old
 * link is dead at once. Refused while the Broadcast is off. (Deleting the old link's RealtimeKit participants comes with
 * the program page, PR B2: no key is ever given for it before.)
 */
#[AsMessageHandler]
readonly final class RegenerateProgramTokenHandler
{
    public function __construct(
        private OnlineStageSettingsRepository $settingsRepository,
        private PlayerRepository $playerRepository,
        private ClockInterface $clock,
    ) {
    }

    /**
     * @throws OnlineStageRefused
     */
    public function __invoke(RegenerateProgramToken $message): void
    {
        $settings = $this->settingsRepository->ofCompetition($message->competitionId);

        if ($settings === null || $settings->broadcastEnabled === false) {
            throw new OnlineStageRefused(StageRefusal::BroadcastOff);
        }

        $settings->newProgramToken($message->tokenHash, $this->playerRepository->get($message->playerId), $this->clock->now());
    }
}
