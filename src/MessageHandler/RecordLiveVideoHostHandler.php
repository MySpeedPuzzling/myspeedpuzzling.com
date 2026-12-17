<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use Psr\Clock\ClockInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\LiveVideoHost;
use SpeedPuzzling\Web\Message\RecordLiveVideoHost;
use SpeedPuzzling\Web\Repository\CompetitionRepository;
use SpeedPuzzling\Web\Repository\LiveVideoHostRepository;
use SpeedPuzzling\Web\Repository\PlayerRepository;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * @return string the host's public id - the stored one when theirs exists already
 */
#[AsMessageHandler]
readonly final class RecordLiveVideoHostHandler
{
    public function __construct(
        private LiveVideoHostRepository $liveVideoHostRepository,
        private CompetitionRepository $competitionRepository,
        private PlayerRepository $playerRepository,
        private ClockInterface $clock,
    ) {
    }

    public function __invoke(RecordLiveVideoHost $message): string
    {
        $existing = $this->liveVideoHostRepository->of($message->competitionId, $message->playerId);

        if ($existing !== null) {
            return $existing->publicId;
        }

        $this->liveVideoHostRepository->save(new LiveVideoHost(
            id: Uuid::fromString($message->hostId),
            competition: $this->competitionRepository->get($message->competitionId),
            player: $this->playerRepository->get($message->playerId),
            publicId: $message->publicId,
            createdAt: $this->clock->now(),
        ));

        return $message->publicId;
    }
}
