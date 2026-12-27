<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Component;

use SpeedPuzzling\Web\Query\GetPlayerBestSoloTimes;
use SpeedPuzzling\Web\Query\GetRecentActivity;
use SpeedPuzzling\Web\Results\RecentActivityItem;
use SpeedPuzzling\Web\Results\ResultFact;
use SpeedPuzzling\Web\Services\ResolveDifficultyTiers;
use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;
use SpeedPuzzling\Web\Value\DifficultyTier;
use SpeedPuzzling\Web\Value\PuzzleCardLines;
use SpeedPuzzling\Web\Value\Puzzler;
use Symfony\UX\LiveComponent\Attribute\AsLiveComponent;
use Symfony\UX\LiveComponent\Attribute\LiveProp;
use Symfony\UX\LiveComponent\DefaultActionTrait;

#[AsLiveComponent]
final class RecentActivity
{
    use DefaultActionTrait;

    /** How many latest results stand on a profile; all of them are on the player's results */
    public const int ON_PROFILE = 5;

    #[LiveProp]
    public int $limit = 20;

    #[LiveProp]
    public null|string $playerId = null;

    #[LiveProp]
    public int $showLimit = 0;

    #[LiveProp]
    public bool $isOnProfile = false;

    /**
     * Refreshes itself every minute while somebody looks, with the "Auto-update in …" status line
     * (controllers/live_refresh_controller.js) - the global Recent activity page only.
     */
    #[LiveProp]
    public bool $autoRefresh = false;

    /** By the day solved and with that day, as somebody else's profile has it; the owner's list goes by the day of saving */
    #[LiveProp]
    public bool $byDaySolved = false;

    /** One line under the first row, the own profile's: with the page only, a re-render has none */
    public null|ResultFact $fact = null;

    /** @var null|array<RecentActivityItem> */
    private null|array $cachedItems = null;

    /** @var null|array<string, int> */
    private null|array $cachedMyBestTimes = null;

    /** @var null|array<string, DifficultyTier> */
    private null|array $cachedDifficultyTiers = null;

    private bool $difficultyTiersResolved = false;

    public function __construct(
        readonly private GetRecentActivity $getRecentActivity,
        readonly private RetrieveLoggedUserProfile $retrieveLoggedUserProfile,
        readonly private GetPlayerBestSoloTimes $getPlayerBestSoloTimes,
        readonly private ResolveDifficultyTiers $resolveDifficultyTiers,
    ) {
    }

    /**
     * @param null|array<RecentActivityItem> $items what the page has read already; a re-render reads them itself
     */
    public function mount(null|array $items = null): void
    {
        $this->cachedItems = $items;
    }

    /**
     * @return array<RecentActivityItem>
     */
    public function getItems(): array
    {
        // The template reads the items more than once
        return $this->cachedItems ??= $this->fetchItems();
    }

    /**
     * The signed-in player's best solo time on the listed puzzles, for the "My time" line.
     *
     * @return array<string, int> seconds keyed by puzzle id
     */
    public function getMyBestTimes(): array
    {
        if ($this->cachedMyBestTimes !== null) {
            return $this->cachedMyBestTimes;
        }

        $profile = $this->retrieveLoggedUserProfile->getProfile();

        if ($profile === null) {
            return $this->cachedMyBestTimes = [];
        }

        $puzzleIds = array_values(array_unique(array_map(
            static fn (RecentActivityItem $item): string => $item->puzzleId,
            $this->getItems(),
        )));

        return $this->cachedMyBestTimes = $this->getPlayerBestSoloTimes->forPuzzles($profile->playerId, $puzzleIds);
    }

    /**
     * How high the viewer's box on a puzzle's card is (docs/features/puzzle-card.md "What a list says"), from what the list has
     * anyway: the viewer's own results in it and their best solo times, which only somebody else's results need
     *
     * @return array<string, PuzzleCardLines> by puzzle id
     */
    public function getCardLines(): array
    {
        $viewerId = $this->retrieveLoggedUserProfile->getProfile()?->playerId;

        if ($viewerId === null) {
            return [];
        }

        $own = array_filter(
            $this->getItems(),
            static fn (RecentActivityItem $item): bool => $item->players === null ? $item->playerId === $viewerId : Puzzler::listContainsPlayer($item->players, $viewerId),
        );
        $lines = PuzzleCardLines::byPuzzle($own);

        // One's own profile: every row is one's own
        if (count($own) === count($this->getItems())) {
            return $lines;
        }

        return [...$lines, ...array_map(static fn (int $seconds): PuzzleCardLines => PuzzleCardLines::TwoWithPredictions, $this->getMyBestTimes())];
    }

    /**
     * Difficulty tier of the listed puzzles for the thumbnails' corner - members only, null for everyone else.
     *
     * @return null|array<string, DifficultyTier>
     */
    public function getDifficultyTiers(): null|array
    {
        if ($this->difficultyTiersResolved === false) {
            $this->cachedDifficultyTiers = $this->resolveDifficultyTiers->forViewer(
                $this->retrieveLoggedUserProfile->getProfile(),
                array_map(static fn (RecentActivityItem $item): string => $item->puzzleId, $this->getItems()),
            );
            $this->difficultyTiersResolved = true;
        }

        return $this->cachedDifficultyTiers;
    }

    /**
     * @return array<RecentActivityItem>
     */
    private function fetchItems(): array
    {
        if ($this->playerId !== null) {
            return $this->getRecentActivity->forPlayer($this->playerId, $this->limit, $this->byDaySolved);
        }

        return $this->getRecentActivity->latest($this->limit);
    }
}
