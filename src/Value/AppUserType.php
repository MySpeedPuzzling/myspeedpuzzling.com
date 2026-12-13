<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

use DateTimeImmutable;
use SpeedPuzzling\Web\Entity\Membership;
use SpeedPuzzling\Web\Entity\Player;

/**
 * Who a player was when they opened an app signed in for the first time (player_app.started_as,
 * docs/features/activity-analytics.md): the stores never say who installed the app, so this is "app users per type".
 * A new account wins over everything else - it is the app bringing somebody in, not moving somebody over.
 */
enum AppUserType: string
{
    case NewPlayer = 'new';
    case Free = 'free';
    case Trial = 'trial';
    case Paid = 'paid';
    // Membership without a subscription beyond the trial: a gift voucher, a referral reward, an admin grant
    case Granted = 'granted';

    private const int NEW_ACCOUNT_HOURS = 24;

    public static function of(Player $player, null|Membership $membership, DateTimeImmutable $now): self
    {
        if ($player->registeredAt > $now->modify(sprintf('-%d hours', self::NEW_ACCOUNT_HOURS))) {
            return self::NewPlayer;
        }

        if ($membership === null) {
            return self::Free;
        }

        // As the daily summary reads it: no end = the subscription runs
        $paid = $membership->endsAt === null ? $membership->billingPeriodEndsAt !== null : $membership->endsAt > $now;

        return match (true) {
            $paid => self::Paid,
            $membership->trialEndsAt !== null && $membership->trialEndsAt > $now => self::Trial,
            $membership->grantedUntil !== null && $membership->grantedUntil > $now => self::Granted,
            default => self::Free,
        };
    }
}
