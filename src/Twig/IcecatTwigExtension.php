<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Twig;

use SpeedPuzzling\Web\Services\Icecat\IcecatLookup;
use Twig\Extension\AbstractExtension;
use Twig\TwigFunction;

/**
 * `icecat_lookup_enabled()` - whether a missed scan asks Open Icecat (ICECAT_USERNAME set,
 * docs/features/barcode-scanner/missed-scan-suggestions.md): switched off, the page never asks nor shows "Looking it up…".
 */
final class IcecatTwigExtension extends AbstractExtension
{
    public function __construct(
        readonly private IcecatLookup $icecatLookup,
    ) {
    }

    /**
     * @return array<TwigFunction>
     */
    public function getFunctions(): array
    {
        return [
            new TwigFunction('icecat_lookup_enabled', $this->icecatLookup->isEnabled(...)),
        ];
    }
}
