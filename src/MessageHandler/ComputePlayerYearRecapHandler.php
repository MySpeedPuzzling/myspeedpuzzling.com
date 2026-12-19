<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use Psr\Clock\ClockInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\PlayerYearRecap;
use SpeedPuzzling\Web\Exceptions\PlayerNotFound;
use SpeedPuzzling\Web\Message\ComputePlayerYearRecap;
use SpeedPuzzling\Web\Query\GetYearRecapFacts;
use SpeedPuzzling\Web\Repository\PlayerRepository;
use SpeedPuzzling\Web\Repository\PlayerYearRecapRepository;
use SpeedPuzzling\Web\Services\Puzzled\RecapFacts;
use SpeedPuzzling\Web\Services\Puzzled\RecapFreshness;
use SpeedPuzzling\Web\Services\Puzzled\YearRecapLocks;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * Two requests opening the same story at once: the second waits for the first one's lock (held until its commit),
 * then finds the recap fresh and does nothing - one compute, never a second row for the unique (player, year).
 */
#[AsMessageHandler]
readonly final class ComputePlayerYearRecapHandler
{
    public function __construct(
        private YearRecapLocks $locks,
        private RecapFreshness $freshness,
        private GetYearRecapFacts $getYearRecapFacts,
        private PlayerYearRecapRepository $recapRepository,
        private PlayerRepository $playerRepository,
        private ClockInterface $clock,
    ) {
    }

    /**
     * @throws PlayerNotFound
     */
    public function __invoke(ComputePlayerYearRecap $message): void
    {
        $player = $this->playerRepository->get($message->playerId);
        $playerId = $player->id->toString();

        $this->locks->lockPlayerRecap($playerId, $message->year);

        // Asked again after the lock: whoever held it may have computed it meanwhile
        if ($this->freshness->isPlayerRecapStale($playerId, $message->year) === false) {
            return;
        }

        // The time before the facts: a result tracked while they are read is newer than the recap, so it is read next time
        $now = $this->clock->now();
        $payload = $this->getYearRecapFacts->forPlayer($playerId, $message->year);
        $recap = $this->recapRepository->findFor($playerId, $message->year);

        if ($recap === null) {
            $this->recapRepository->save(new PlayerYearRecap(Uuid::uuid7(), $player, $message->year, $payload, RecapFacts::VERSION, $now));

            return;
        }

        $recap->recompute($payload, RecapFacts::VERSION, $now);
    }
}
