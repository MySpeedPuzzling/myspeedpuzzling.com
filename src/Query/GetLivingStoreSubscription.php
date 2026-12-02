<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Query;

use SpeedPuzzling\Web\Exceptions\MembershipNotFound;
use SpeedPuzzling\Web\Value\StoreKind;

/**
 * The in-app store that bills the player's membership while it is paid, retried or pending - the account deletion
 * pages warn about it (H §17): Apple keeps billing until the player cancels, Google is cancelled by the deletion.
 */
readonly final class GetLivingStoreSubscription
{
    public function __construct(
        private GetPlayerMembership $getPlayerMembership,
    ) {
    }

    public function storeOfPlayer(string $playerId): null|StoreKind
    {
        try {
            $membership = $this->getPlayerMembership->byId($playerId);
        } catch (MembershipNotFound) {
            return null;
        }

        return $membership->hasLivingStoreSubscription() ? $membership->billingStore() : null;
    }
}
