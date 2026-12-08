<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use Psr\Clock\ClockInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\YearRecapCommunity;
use SpeedPuzzling\Web\Message\ComputeYearRecapCommunity;
use SpeedPuzzling\Web\Query\GetYearRecapCommunityFacts;
use SpeedPuzzling\Web\Query\GetYearRecapState;
use SpeedPuzzling\Web\Repository\YearRecapCommunityRepository;
use SpeedPuzzling\Web\Services\Puzzled\RecapFacts;
use SpeedPuzzling\Web\Services\Puzzled\RecapFreshness;
use SpeedPuzzling\Web\Services\Puzzled\YearRecapLocks;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * The community snapshot takes ~1.5 s. While another request computes it, a reader does not wait when an older snapshot
 * exists - it is read as it is and the other request refreshes it; only the very first compute of a year is waited for.
 */
#[AsMessageHandler]
readonly final class ComputeYearRecapCommunityHandler
{
    public function __construct(
        private YearRecapLocks $locks,
        private GetYearRecapState $getYearRecapState,
        private RecapFreshness $freshness,
        private GetYearRecapCommunityFacts $getYearRecapCommunityFacts,
        private YearRecapCommunityRepository $communityRepository,
        private ClockInterface $clock,
    ) {
    }

    public function __invoke(ComputeYearRecapCommunity $message): void
    {
        if ($this->locks->tryLockCommunity($message->year) === false) {
            if ($this->getYearRecapState->ofCommunity($message->year) !== null) {
                return;
            }

            $this->locks->lockCommunity($message->year);
        }

        // Asked again after the lock: whoever held it may have computed it meanwhile
        if ($this->freshness->isCommunityStale($message->year) === false) {
            return;
        }

        $payload = $this->getYearRecapCommunityFacts->forYear($message->year);
        $now = $this->clock->now();
        $community = $this->communityRepository->findForYear($message->year);

        if ($community === null) {
            $this->communityRepository->save(new YearRecapCommunity(Uuid::uuid7(), $message->year, $payload, RecapFacts::VERSION, $now));

            return;
        }

        $community->recompute($payload, RecapFacts::VERSION, $now);
    }
}
