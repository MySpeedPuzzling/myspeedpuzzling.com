<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Component;

use SpeedPuzzling\Web\Query\GetFeatureRequests;
use SpeedPuzzling\Web\Query\GetPlayerVoteCountThisMonth;
use SpeedPuzzling\Web\Results\FeatureRequestOverview;
use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;
use SpeedPuzzling\Web\Value\FeatureRequestStatus;
use SpeedPuzzling\Web\Value\FilterPill;
use Symfony\UX\LiveComponent\Attribute\AsLiveComponent;
use Symfony\UX\LiveComponent\Attribute\LiveAction;
use Symfony\UX\LiveComponent\Attribute\LiveArg;
use Symfony\UX\LiveComponent\Attribute\LiveProp;
use Symfony\UX\LiveComponent\DefaultActionTrait;

#[AsLiveComponent]
final class FeatureRequestList
{
    use DefaultActionTrait;

    private const string FILTER_MY = 'my';

    /** @var list<string> the first one is the order of a list nobody sorted */
    private const array SORTS = ['most_votes', 'least_votes', 'newest', 'oldest', 'recently_completed'];

    #[LiveProp(writable: true, url: true)]
    public string $status = '';

    #[LiveProp(writable: true, url: true)]
    public string $sort = 'most_votes';

    #[LiveProp(writable: true, url: true)]
    public bool $my = false;

    /**
     * What the page has counted already, for the first drawing only: no LiveProp, so after a vote given in place the next filter or
     * sort counts anew
     */
    public null|int $votesUsed = null;

    /** @var null|array<FeatureRequestOverview> */
    private null|array $cachedItems = null;

    public function __construct(
        readonly private GetFeatureRequests $getFeatureRequests,
        readonly private RetrieveLoggedUserProfile $retrieveLoggedUserProfile,
        readonly private GetPlayerVoteCountThisMonth $getPlayerVoteCountThisMonth,
    ) {
    }

    /** Only a member has votes to use */
    public function getVotesUsedThisMonth(): int
    {
        $player = $this->retrieveLoggedUserProfile->getProfile();

        return $this->votesUsed ??= $player?->activeMembership === true ? ($this->getPlayerVoteCountThisMonth)($player->playerId) : 0;
    }

    /**
     * @return array<FeatureRequestOverview>
     */
    public function getItems(): array
    {
        if ($this->cachedItems !== null) {
            return $this->cachedItems;
        }

        $statusEnum = FeatureRequestStatus::tryFrom($this->status);

        $authorId = null;
        if ($this->my) {
            $loggedPlayer = $this->retrieveLoggedUserProfile->getProfile();
            if ($loggedPlayer !== null) {
                $authorId = $loggedPlayer->playerId;
            }
        }

        $this->cachedItems = $this->getFeatureRequests->findAll($statusEnum, $authorId, $this->getChosenSort());

        return $this->cachedItems;
    }

    /**
     * What narrows the list; the order is no filter. "My requests" does nothing for a guest.
     */
    public function getActiveFiltersCount(): int
    {
        return (FeatureRequestStatus::tryFrom($this->status) !== null ? 1 : 0)
            + ($this->my && $this->retrieveLoggedUserProfile->getProfile() !== null ? 1 : 0);
    }

    /**
     * "My requests" for the members, who alone can have some
     *
     * @return list<FilterPill>
     */
    public function getFilterPills(): array
    {
        return $this->retrieveLoggedUserProfile->getProfile()?->activeMembership === true
            ? [new FilterPill(self::FILTER_MY, 'one', 'feature_requests.filter.my_requests', $this->my)]
            : [];
    }

    /**
     * @return list<string>
     */
    public function getSorts(): array
    {
        return self::SORTS;
    }

    /** The address can hold any word */
    public function getChosenSort(): string
    {
        return in_array($this->sort, self::SORTS, true) ? $this->sort : self::SORTS[0];
    }

    #[LiveAction]
    public function toggleFilter(#[LiveArg] string $filter): void
    {
        if ($filter === self::FILTER_MY) {
            $this->my = !$this->my;
        }
    }

    #[LiveAction]
    public function sortBy(#[LiveArg] string $sort): void
    {
        if (in_array($sort, self::SORTS, true)) {
            $this->sort = $sort;
        }
    }

    #[LiveAction]
    public function clearFilters(): void
    {
        $this->status = '';
        $this->my = false;
    }
}
