<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

/**
 * Modals the site opens by itself, once per player ever (docs/features/announcement-modals.md).
 * A case owns a template that stays in the code for good - whether and when it shows is decided by
 * its AnnouncementModalRule, never by editing base.html.twig. Order of the cases = priority.
 */
enum AnnouncementModal: string
{
    // The XP / levels / achievements launch (docs/features/xp-levels/launch-2026-10.md): one-time, so it goes first
    case XpLaunchReveal = 'xp_launch_reveal';
    // Puzzled 2026, the year-in-review story (docs/features/feature_flags.md "PUZZLED_2026_ANNOUNCEMENT"): only in its
    // window of a few weeks, so before the free trial offer - the offer waits, it has no end date
    case Puzzled2026 = 'puzzled_2026';
    // "The perfect gift for a puzzler doesn't exist…" - gift vouchers before Christmas (docs/features/gift-vouchers.md
    // "Announcement modal", switch GIFT_VOUCHER_ANNOUNCEMENT): only until Christmas Eve, so before the free trial offer
    case GiftVoucher = 'gift_voucher';
    case FreeTrialOffer = 'free_trial_offer';

    /**
     * The launch modal is the first thing a player sees after the launch: the pause between two announcement modals
     * (ResolveAnnouncementModal::COOLDOWN_DAYS) does not hold it back - the next modal's pause counts from it.
     */
    public function ignoresCooldown(): bool
    {
        return $this === self::XpLaunchReveal;
    }

    public function template(): string
    {
        return 'modals/announcements/_' . $this->value . '.html.twig';
    }
}
