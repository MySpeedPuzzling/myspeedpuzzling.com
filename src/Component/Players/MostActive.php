<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Component\Players;

use SpeedPuzzling\Web\Results\MostActivePeople;
use SpeedPuzzling\Web\Services\Community\CommunityPeopleLists;
use SpeedPuzzling\Web\Value\CommunityPeriod;
use SpeedPuzzling\Web\Value\CommunityScope;
use Symfony\UX\TwigComponent\Attribute\AsTwigComponent;

/**
 * Most active on the Community page (docs/features/home-feed/phase-1-community.md): Home's Most active solo players and
 * the Players page's This week in one list - every result counts - a panel per period, five people each, then "See
 * all" (the directory, sorted by that period). One statement: the read-time guard of the shared lists
 * (CommunityPeopleLists), or the live list for a viewer who hides somebody.
 */
#[AsTwigComponent]
final class MostActive
{
    public CommunityScope $scope;

    public CommunityPeriod $period = CommunityPeriod::Month;

    // On a country page "Show all" stays on that page (its directory is right below)
    public bool $scopeFixed = false;

    public function __construct(
        readonly private CommunityPeopleLists $communityPeopleLists,
    ) {
        $this->scope = CommunityScope::world();
    }

    public function getPeople(): MostActivePeople
    {
        return $this->communityPeopleLists->mostActive($this->scope);
    }

    /**
     * @return list<CommunityPeriod>
     */
    public function getPeriods(): array
    {
        return CommunityPeriod::cases();
    }
}
