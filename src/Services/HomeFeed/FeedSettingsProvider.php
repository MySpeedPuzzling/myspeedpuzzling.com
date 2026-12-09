<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\HomeFeed;

use SpeedPuzzling\Web\Query\GetFeedSettings;
use SpeedPuzzling\Web\Results\HomeFeed\FeedPreferences;
use SpeedPuzzling\Web\Results\PlayerProfile;
use Symfony\Contracts\Service\ResetInterface;

/**
 * The viewer's Customize feed, read once per request (FrankenPHP worker mode: forgotten between requests)
 */
final class FeedSettingsProvider implements ResetInterface
{
    /** @var array<string, FeedPreferences> */
    private array $cache = [];

    public function __construct(
        readonly private GetFeedSettings $getFeedSettings,
    ) {
    }

    public function forViewer(null|PlayerProfile $viewer): FeedPreferences
    {
        if ($viewer === null) {
            return new FeedPreferences();
        }

        return $this->cache[$viewer->playerId] ??= $this->getFeedSettings->forPlayer($viewer->playerId, $viewer->rankingOptedOut);
    }

    public function reset(): void
    {
        $this->cache = [];
    }
}
