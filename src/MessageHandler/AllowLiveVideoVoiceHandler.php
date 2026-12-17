<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use Psr\Clock\ClockInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\LiveVideoVoice;
use SpeedPuzzling\Web\Message\AllowLiveVideoVoice;
use SpeedPuzzling\Web\Repository\CompetitionRepository;
use SpeedPuzzling\Web\Repository\LiveVideoVoiceRepository;
use SpeedPuzzling\Web\Repository\PlayerRepository;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler]
readonly final class AllowLiveVideoVoiceHandler
{
    public function __construct(
        private CompetitionRepository $competitionRepository,
        private PlayerRepository $playerRepository,
        private LiveVideoVoiceRepository $liveVideoVoiceRepository,
        private ClockInterface $clock,
    ) {
    }

    public function __invoke(AllowLiveVideoVoice $message): void
    {
        if ($this->liveVideoVoiceRepository->of($message->scope, $message->customParticipantId) !== null) {
            return;
        }

        $this->liveVideoVoiceRepository->save(new LiveVideoVoice(
            id: Uuid::uuid7(),
            competition: $this->competitionRepository->get($message->competitionId),
            scope: $message->scope,
            customParticipantId: $message->customParticipantId,
            allowedBy: $message->allowedByPlayerId === null ? null : $this->playerRepository->get($message->allowedByPlayerId),
            allowedAt: $this->clock->now(),
        ));
    }
}
