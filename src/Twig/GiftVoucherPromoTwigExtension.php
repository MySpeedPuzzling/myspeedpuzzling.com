<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Twig;

use SpeedPuzzling\Web\Services\GiftVoucher\GiftVoucherPromo;
use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;
use Twig\Extension\AbstractExtension;
use Twig\TwigFunction;

/**
 * `gift_promo_shown(placement)`: the lava-lamp gift promo card (GiftVoucherPromo) for the signed-in viewer on
 * `home`, `profile` or `membership`. Callers add `is_web()` - no purchase in the apps.
 */
final class GiftVoucherPromoTwigExtension extends AbstractExtension
{
    public function __construct(
        readonly private GiftVoucherPromo $giftVoucherPromo,
        readonly private RetrieveLoggedUserProfile $retrieveLoggedUserProfile,
    ) {
    }

    /**
     * @return array<TwigFunction>
     */
    public function getFunctions(): array
    {
        return [
            new TwigFunction('gift_promo_shown', $this->isShown(...)),
        ];
    }

    public function isShown(string $placement): bool
    {
        return $this->giftVoucherPromo->isShownTo($this->retrieveLoggedUserProfile->getProfile(), $placement);
    }
}
