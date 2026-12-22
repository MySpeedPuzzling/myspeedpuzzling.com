<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Attribute;

use Attribute;

/**
 * A page or action that sells, unlocks or rewards membership (checkout, billing portal, plan switch, voucher,
 * free trial, referral program). The native apps never reach it: NativeAppPurchaseGuardSubscriber answers 404 to
 * their user agents (docs/features/mobile-apps/README.md D5 - App Store 3.1.1 / 3.1.3, Play payments policy).
 * Permanent, never a flag: switching purchase UI on after review is Apple's 2.5.19 bait-and-switch.
 *
 * NativeAppPurchaseCanaryTest fails when a controller using the purchase services or messages lacks it.
 */
#[Attribute(Attribute::TARGET_CLASS | Attribute::TARGET_METHOD)]
final readonly class NotInNativeApp
{
    public function __construct(
        /** The referral program: open in the app versions reviewed with it (PlatformDetector::showsReferralProgram()) */
        public bool $exceptReferralProgramApps = false,
    ) {
    }
}
