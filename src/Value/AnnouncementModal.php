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
    // "Merry Christmas, puzzlers!" - 24-26 December 2026 only, and about the new design arriving piece by piece
    case Christmas2026 = 'christmas_2026';
    // "The perfect gift for a puzzler doesn't exist…" - gift vouchers before Christmas (docs/features/gift-vouchers.md
    // "Announcement modal"): only until 20 December, so before the free trial offer
    case GiftVoucher = 'gift_voucher';
    case FreeTrialOffer = 'free_trial_offer';

    /**
     * The launch modal is the first thing a player sees after the launch: the pause between two announcement modals
     * (ResolveAnnouncementModal::COOLDOWN_DAYS) does not hold it back - the next modal's pause counts from it. Nor the
     * Christmas greeting: it lives for three days, and most active players saw the gift voucher modal just before it.
     */
    public function ignoresCooldown(): bool
    {
        return $this === self::XpLaunchReveal || $this === self::Christmas2026;
    }

    /**
     * Also in the iOS and Android apps? Never one that offers a membership (docs/features/mobile-apps/README.md D5) - the
     * greeting offers nothing (Jan 2026-12-24: app players should see it too).
     */
    public function showsInApps(): bool
    {
        return $this === self::Christmas2026;
    }

    public function template(): string
    {
        return 'modals/announcements/_' . $this->value . '.html.twig';
    }
}
