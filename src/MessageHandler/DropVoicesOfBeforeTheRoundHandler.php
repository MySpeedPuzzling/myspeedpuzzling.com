<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use SpeedPuzzling\Web\Message\DropVoicesOfBeforeTheRound;
use SpeedPuzzling\Web\Repository\LiveVideoVoiceRepository;
use SpeedPuzzling\Web\Services\Lounge\LoungeAccess;
use SpeedPuzzling\Web\Services\Lounge\LoungeDays;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler]
readonly final class DropVoicesOfBeforeTheRoundHandler
{
    public function __construct(
        private LoungeDays $loungeDays,
        private LoungeAccess $loungeAccess,
        private LiveVideoVoiceRepository $liveVideoVoiceRepository,
    ) {
    }

    public function __invoke(DropVoicesOfBeforeTheRound $message): void
    {
        foreach ($this->loungeDays->allOf($message->competitionId) as $day) {
            foreach ($this->loungeAccess->openedBeforeTheirRound($day, $this->liveVideoVoiceRepository->allOf($day->scope)) as $voice) {
                $this->liveVideoVoiceRepository->delete($voice);
            }
        }
    }
}
