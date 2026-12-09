<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use SpeedPuzzling\Web\Message\RefreshCommunityPeopleLists;
use SpeedPuzzling\Web\Services\Community\CommunityPeopleLists;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * Reads only: the committed community stats of the run, into the cache (docs/features/home-feed/phase-1-community.md
 * "Caching").
 */
#[AsMessageHandler]
readonly final class RefreshCommunityPeopleListsHandler
{
    public function __construct(
        private CommunityPeopleLists $communityPeopleLists,
    ) {
    }

    /**
     * @return int the scopes refreshed
     */
    public function __invoke(RefreshCommunityPeopleLists $message): int
    {
        return $this->communityPeopleLists->refresh();
    }
}
