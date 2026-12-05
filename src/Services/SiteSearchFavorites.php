<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services;

use SpeedPuzzling\Web\Query\GetFavoritePlayers;
use SpeedPuzzling\Web\Results\PlayerIdentification;

/**
 * The site search's empty state "Your favourite puzzlers" (docs/features/site-search.md): the signed-in player's
 * favourites through GetFavoritePlayers (blocked players hidden, private ones masked); nothing for a guest
 */
readonly final class SiteSearchFavorites
{
    public function __construct(
        private RetrieveLoggedUserProfile $retrieveLoggedUserProfile,
        private GetFavoritePlayers $getFavoritePlayers,
    ) {
    }

    /**
     * @return list<PlayerIdentification>
     */
    public function forViewer(): array
    {
        $profile = $this->retrieveLoggedUserProfile->getProfile();

        if ($profile === null || $profile->favoritePlayers === []) {
            return [];
        }

        return array_values($this->getFavoritePlayers->forPlayerId($profile->playerId));
    }
}
