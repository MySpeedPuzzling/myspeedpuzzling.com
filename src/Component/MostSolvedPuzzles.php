<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Component;

use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Query\GetMostSolvedPuzzles as GetMostSolvedPuzzlesQuery;
use SpeedPuzzling\Web\Query\GetPlayerBestSoloTimes;
use SpeedPuzzling\Web\Results\MostSolvedPuzzle;
use SpeedPuzzling\Web\Services\ResolveDifficultyTiers;
use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;
use SpeedPuzzling\Web\Value\DifficultyTier;
use Symfony\UX\LiveComponent\Attribute\AsLiveComponent;
use Symfony\UX\LiveComponent\Attribute\LiveAction;
use Symfony\UX\LiveComponent\Attribute\LiveArg;
use Symfony\UX\LiveComponent\Attribute\LiveProp;
use Symfony\UX\LiveComponent\DefaultActionTrait;

#[AsLiveComponent]
final class MostSolvedPuzzles
{
    use DefaultActionTrait;

    #[LiveProp(writable: true)]
    public string $timespan = 'this_month';

    #[LiveProp]
    public int $limit = 20;

    #[LiveProp]
    public int $showLimit = 4;

    /** @var null|array<MostSolvedPuzzle> */
    private null|array $puzzles = null;

    /** @var null|array<string, DifficultyTier> */
    private null|array $difficultyTiers = null;

    private bool $difficultyTiersResolved = false;

    /** @var null|array<string, int> */
    private null|array $myBestTimes = null;

    public function __construct(
        readonly private GetMostSolvedPuzzlesQuery $getMostSolvedPuzzles,
        readonly private GetPlayerBestSoloTimes $getPlayerBestSoloTimes,
        readonly private RetrieveLoggedUserProfile $retrieveLoggedUserProfile,
        readonly private ResolveDifficultyTiers $resolveDifficultyTiers,
        readonly private ClockInterface $clock,
    ) {
    }

    /**
     * @return array<MostSolvedPuzzle>
     */
    public function getPuzzles(): array
    {
        // The template reads the list more than once
        return $this->puzzles ??= $this->fetchPuzzles();
    }

    /**
     * Difficulty tier of the listed puzzles for the thumbnails' corner - members only, null for everyone else.
     *
     * @return null|array<string, DifficultyTier>
     */
    public function getDifficultyTiers(): null|array
    {
        if ($this->difficultyTiersResolved === false) {
            $this->difficultyTiers = $this->resolveDifficultyTiers->forViewer(
                $this->retrieveLoggedUserProfile->getProfile(),
                array_map(static fn (MostSolvedPuzzle $puzzle): string => $puzzle->puzzleId, $this->getPuzzles()),
            );
            $this->difficultyTiersResolved = true;
        }

        return $this->difficultyTiers;
    }

    /**
     * @return array<MostSolvedPuzzle>
     */
    private function fetchPuzzles(): array
    {
        return match ($this->timespan) {
            'this_month' => $this->getMostSolvedPuzzles->topInMonth(
                $this->limit,
                $this->getCurrentMonth(),
                $this->getCurrentYear(),
            ),
            'last_month' => $this->getMostSolvedPuzzles->topInMonth(
                $this->limit,
                $this->getLastMonth(),
                $this->getLastYear(),
            ),
            'all_time' => $this->getMostSolvedPuzzles->top($this->limit),
            default => [],
        };
    }

    /**
     * The signed-in player's best solo time on the listed puzzles, for the "My time" line - the same value
     * GetRanking::allForPlayer() gave as `time`, without ranking the player on every puzzle they ever solved
     * (84 ms on production for a player with ~1,800 puzzles, on every render of this block)
     *
     * @return array<string, int> seconds keyed by puzzle id
     */
    public function getMyBestTimes(): array
    {
        if ($this->myBestTimes !== null) {
            return $this->myBestTimes;
        }

        $profile = $this->retrieveLoggedUserProfile->getProfile();

        if ($profile === null) {
            return $this->myBestTimes = [];
        }

        return $this->myBestTimes = $this->getPlayerBestSoloTimes->forPuzzles(
            $profile->playerId,
            array_values(array_unique(array_map(static fn (MostSolvedPuzzle $puzzle): string => $puzzle->puzzleId, $this->getPuzzles()))),
        );
    }

    #[LiveAction]
    public function changeTimespan(#[LiveArg] string $timespan): void
    {
        if (in_array($timespan, ['this_month', 'last_month', 'all_time'], true)) {
            $this->timespan = $timespan;
        }
    }

    private function getCurrentMonth(): int
    {
        return (int) $this->clock->now()->format('m');
    }

    private function getCurrentYear(): int
    {
        return (int) $this->clock->now()->format('Y');
    }

    private function getLastMonth(): int
    {
        $currentMonth = $this->getCurrentMonth();

        if ($currentMonth === 1) {
            return 12;
        }

        return $currentMonth - 1;
    }

    private function getLastYear(): int
    {
        $currentMonth = $this->getCurrentMonth();

        if ($currentMonth === 1) {
            return $this->getCurrentYear() - 1;
        }

        return $this->getCurrentYear();
    }
}
