<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Component\Players;

use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Results\SpotlightPeople;
use SpeedPuzzling\Web\Results\SpotlightPerson;
use SpeedPuzzling\Web\Services\Community\CommunityPeopleLists;
use SpeedPuzzling\Web\Value\CommunityScope;
use Symfony\UX\TwigComponent\Attribute\AsTwigComponent;

/**
 * People on the Community page (docs/features/players-page/README.md, what was left of the spotlight): Most followed
 * and New faces, five rows each and "Show more" for the next five, then the links to the fastest and to everybody.
 * One statement: the read-time guard of the shared lists (CommunityPeopleLists), or the live lists for a viewer who
 * hides somebody.
 */
#[AsTwigComponent]
final class People
{
    // Rows shown before "Show more" reveals the rest of the list (GetSpotlightPeople::LIMIT)
    public const int VISIBLE_ROWS = 5;

    public CommunityScope $scope;

    /** "Browse all puzzlers" in the footer - off on the country page, where the directory follows right below */
    public bool $browseLink = true;

    private null|SpotlightPeople $people = null;

    public function __construct(
        readonly private CommunityPeopleLists $communityPeopleLists,
        readonly private ClockInterface $clock,
    ) {
        $this->scope = CommunityScope::world();
    }

    public function getVisibleRows(): int
    {
        return self::VISIBLE_ROWS;
    }

    public function getPeople(): SpotlightPeople
    {
        return $this->people ??= $this->communityPeopleLists->spotlight($this->scope);
    }

    public function daysSinceJoined(SpotlightPerson $person): int
    {
        return $person->registeredAt->diff($this->clock->now())->days;
    }
}
