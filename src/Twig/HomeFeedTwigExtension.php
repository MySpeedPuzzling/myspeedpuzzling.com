<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Twig;

use SpeedPuzzling\Web\Services\HomeFeed\FeedTimeWords;
use SpeedPuzzling\Web\Services\HomeFeed\HomeFeedFeature;
use SpeedPuzzling\Web\Services\HomeFeed\HomeFeedRail;
use SpeedPuzzling\Web\Services\HomeFeed\HomeFeedTiers;
use SpeedPuzzling\Web\Services\HomeFeed\HomeFeedReader;
use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;
use Twig\Extension\AbstractExtension;
use Twig\TwigFunction;

/**
 * `home_feed_visible()` for the few template branches that link into Home's feed (docs/features/home-feed/phase-2-feed.md)
 */
final class HomeFeedTwigExtension extends AbstractExtension
{
    public function __construct(
        readonly private HomeFeedFeature $homeFeedFeature,
        readonly private HomeFeedRail $homeFeedRail,
        readonly private RetrieveLoggedUserProfile $retrieveLoggedUserProfile,
        readonly private FeedTimeWords $feedTimeWords,
        readonly private HomeFeedTiers $homeFeedTiers,
    ) {
    }

    /**
     * @return array<TwigFunction>
     */
    public function getFunctions(): array
    {
        return [
            new TwigFunction('home_feed_visible', $this->homeFeedFeature->isVisible(...)),
            // The desktop right rail's numbers (cached 5 min, the same for everybody)
            new TwigFunction('home_feed_rail_today', $this->homeFeedRail->today(...)),
            // The viewer's days and hours (D9): their time zone, else their country's, else UTC
            new TwigFunction('home_feed_zone', fn (): string => HomeFeedReader::zoneOf($this->retrieveLoggedUserProfile->getProfile())->getName()),
            // Compact times: a card's "12 min" and its words for the browser, an improvement's "15 s" / "1:28"
            new TwigFunction('home_feed_when', $this->feedTimeWords->when(...)),
            new TwigFunction('home_feed_when_messages', $this->feedTimeWords->browserMessages(...)),
            new TwigFunction('home_feed_delta', $this->feedTimeWords->delta(...)),
            // Members: a page's difficulty corners and skill tier icons - two statements a page (HomeFeedTiers)
            new TwigFunction('home_feed_tiers', $this->homeFeedTiers->forCards(...)),
        ];
    }
}
