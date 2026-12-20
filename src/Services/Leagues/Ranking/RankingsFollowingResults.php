<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\Leagues\Ranking;

use Psr\Log\LoggerInterface;
use SpeedPuzzling\Web\Message\RecalculateRankingRound;
use SpeedPuzzling\Web\Query\GetRankingRounds;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Contracts\Cache\CacheInterface;
use Symfony\Contracts\Cache\ItemInterface;

/**
 * Official results changed after they were published - corrected, taken back, a round deleted or moved: the rankings over
 * time they make points in count those rounds again, in the background (docs/features/leagues/ranking.md "Lines by
 * themselves"). Called by CompetitionDisplayLiveUpdates, which hears of every such write; a publish comes as
 * OfficialRoundResultsPublished. While no ranking exists nothing is asked but the cache.
 *
 * A failure never fails the write: logged, and the nightly myspeedpuzzling:recalculate-rankings puts it right.
 */
readonly final class RankingsFollowingResults
{
    private const string CACHE_KEY = 'rankings_exist';
    private const int CACHE_LIFETIME = 300;

    public function __construct(
        private GetRankingRounds $getRankingRounds,
        private CacheInterface $competitionStandingsCache,
        private MessageBusInterface $messageBus,
        private LoggerInterface $logger,
    ) {
    }

    public function roundChanged(string $roundId): void
    {
        $this->follow(fn (): array => [$roundId]);
    }

    public function competitionChanged(string $competitionId): void
    {
        $this->follow(fn (): array => $this->getRankingRounds->soloRoundsOf($competitionId));
    }

    /**
     * A ranking was created just now.
     */
    public function rankingsExist(): void
    {
        try {
            $this->competitionStandingsCache->delete(self::CACHE_KEY);
        } catch (\Throwable $exception) {
            $this->logger->warning('Could not forget whether there are rankings over time', ['exception' => $exception]);
        }
    }

    /**
     * @param \Closure(): list<string> $roundIds
     */
    private function follow(\Closure $roundIds): void
    {
        try {
            $any = $this->competitionStandingsCache->get(self::CACHE_KEY, function (ItemInterface $item): bool {
                $item->expiresAfter(self::CACHE_LIFETIME);

                return $this->getRankingRounds->allRankings() !== [];
            });

            if ($any !== true) {
                return;
            }

            foreach ($this->getRankingRounds->rankingsOfRounds($roundIds()) as $ranking) {
                $this->messageBus->dispatch(new RecalculateRankingRound($ranking['leagueId'], $ranking['roundId']));
            }
        } catch (\Throwable $exception) {
            $this->logger->warning('Could not tell the rankings over time that results changed', ['exception' => $exception]);
        }
    }
}
