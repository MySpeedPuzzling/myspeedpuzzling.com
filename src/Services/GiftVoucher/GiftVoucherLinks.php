<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\GiftVoucher;

use Symfony\Component\HttpFoundation\UriSigner;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

/**
 * Absolute links for the buyer of gift vouchers. The images carry the code (a bearer secret), so their URLs are signed:
 * no sign-in needed, nobody can walk voucher ids.
 */
readonly final class GiftVoucherLinks
{
    /** Background variants of GenerateVoucherImage, in the order the buyer sees them */
    public const array COLOURS = [1 => 'pink', 2 => 'purple', 3 => 'navy', 4 => 'teal'];

    public function __construct(
        private UrlGeneratorInterface $urlGenerator,
        private UriSigner $uriSigner,
    ) {
    }

    public function imageUrl(string $voucherId, int $variant): string
    {
        return $this->uriSigner->sign($this->urlGenerator->generate(
            'gift_voucher_image',
            ['voucherId' => $voucherId, 'variant' => $variant],
            UrlGeneratorInterface::ABSOLUTE_URL,
        ));
    }

    /**
     * @return array<string, string> colour => signed URL
     */
    public function imageUrls(string $voucherId): array
    {
        $urls = [];

        foreach (self::COLOURS as $variant => $colour) {
            $urls[$colour] = $this->imageUrl($voucherId, $variant);
        }

        return $urls;
    }

    public function claimUrl(string $locale, null|string $code = null): string
    {
        $parameters = ['_locale' => $locale];

        if ($code !== null) {
            // The claim page fills the code in (as from the QR code)
            $parameters['code'] = $code;
        }

        return $this->urlGenerator->generate('claim_voucher', $parameters, UrlGeneratorInterface::ABSOLUTE_URL);
    }

    public function membershipUrl(string $locale): string
    {
        return $this->urlGenerator->generate('membership', ['_locale' => $locale], UrlGeneratorInterface::ABSOLUTE_URL);
    }
}
