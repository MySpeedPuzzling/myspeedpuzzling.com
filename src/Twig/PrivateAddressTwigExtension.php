<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Twig;

use SpeedPuzzling\Web\Services\PrivateAddress;
use Twig\Extension\AbstractExtension;
use Twig\TwigFunction;

/**
 * For base.html.twig: `address_is_private()` - the page's address carries a token; `address_needs_own_document()` - no
 * Turbo visit to or from it (.claude/rules/frontend.md "Private addresses")
 */
final class PrivateAddressTwigExtension extends AbstractExtension
{
    public function __construct(
        readonly private PrivateAddress $privateAddress,
    ) {
    }

    /**
     * @return array<TwigFunction>
     */
    public function getFunctions(): array
    {
        return [
            new TwigFunction('address_is_private', $this->privateAddress->isPrivate(...)),
            new TwigFunction('address_needs_own_document', $this->privateAddress->needsOwnDocument(...)),
        ];
    }
}
