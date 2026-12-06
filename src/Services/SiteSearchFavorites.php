<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services;

use SpeedPuzzling\Web\Query\GetCoPuzzlers;
use SpeedPuzzling\Web\Results\PlayerIdentification;

/**
 * The site search's empty state "Your favourite puzzlers" (docs/features/site-search.md): the signed-in player's first
 * LIMIT favourites in the add form's order - the ones they puzzled with lately, then the most often, then the others by
 * their latest activity (GetCoPuzzlers::favoritesInPickerOrder(): blocked players hidden, private ones masked); "See all"
 * leads to the favourites page. Nothing for a guest.
 */
readonly final class SiteSearchFavorites
{
    /** One row on a phone, scrolled sideways - the rest are a tap away on the favourites page */
    public const int LIMIT = 10;

    public function __construct(
        private RetrieveLoggedUserProfile $retrieveLoggedUserProfile,
        private GetCoPuzzlers $getCoPuzzlers,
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

        return $this->getCoPuzzlers->favoritesInPickerOrder($profile->playerId, self::LIMIT);
    }
}
