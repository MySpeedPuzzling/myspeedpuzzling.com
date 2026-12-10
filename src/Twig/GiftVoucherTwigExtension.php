<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Twig;

use SpeedPuzzling\Web\Services\GiftVoucher\GiftVoucherLinks;
use Twig\Extension\AbstractExtension;
use Twig\TwigFunction;

final class GiftVoucherTwigExtension extends AbstractExtension
{
    public function __construct(
        readonly private GiftVoucherLinks $giftVoucherLinks,
    ) {
    }

    /**
     * @return array<TwigFunction>
     */
    public function getFunctions(): array
    {
        return [
            // colour => signed image URL (docs/features/gift-vouchers.md "Voucher image")
            new TwigFunction('gift_voucher_images', $this->giftVoucherLinks->imageUrls(...)),
        ];
    }
}
