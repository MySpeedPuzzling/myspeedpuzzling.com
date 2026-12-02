<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\StoreBilling;

use Doctrine\DBAL\Connection;
use Ramsey\Uuid\Uuid;

/**
 * The free-trial rule of the apps (H §8 option (c), §13.3; Jan 2026-12-02): the stores' 1-week intro offer, decided by our
 * server - never for a player who already had the web trial or any membership, i.e. the player has no `membership` row
 * (a row only ever comes from a subscription, a voucher, an admin grant, a web trial or a store purchase that had
 * access). No account-age condition (Jan dropped the 7 days; the web follows with FreeTrial::MINIMUM_ACCOUNT_AGE_DAYS).
 * Apple: signed into the purchase (AppleIntroOfferEligibilitySigner); Google: the page passes the trial offer's token
 * only when this says yes. Nobody is eligible while STORE_BILLING_OFFER_TRIAL is off (StoreBillingSettings).
 */
readonly class StoreTrialEligibility
{
    public function __construct(
        private Connection $database,
        private StoreBillingSettings $settings,
    ) {
    }

    public function isEligible(string $playerId): bool
    {
        if ($this->settings->offerTrial === false || Uuid::isValid($playerId) === false) {
            return false;
        }

        $eligible = $this->database->fetchOne(
            'SELECT 1 FROM player WHERE player.id = :playerId AND NOT EXISTS (SELECT 1 FROM membership WHERE membership.player_id = player.id)',
            ['playerId' => $playerId],
        );

        return $eligible !== false;
    }
}
