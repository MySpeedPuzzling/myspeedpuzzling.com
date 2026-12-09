<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

/**
 * Rebuilds the shared Community person lists (CommunityPeopleLists) of the world and every country - dispatched by
 * myspeedpuzzling:recalculate-community-stats after RecalculateCommunityStats committed, so the lists of the new run
 * are in the cache before the first visitor asks.
 */
readonly final class RefreshCommunityPeopleLists
{
}
