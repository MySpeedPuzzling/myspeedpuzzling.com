<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Twig;

use SpeedPuzzling\Web\Query\GetBrandLogos;
use Twig\Extension\AbstractExtension;
use Twig\TwigFunction;

final class BrandLogosTwigExtension extends AbstractExtension
{
    public function __construct(
        private readonly GetBrandLogos $getBrandLogos,
    ) {
    }

    /**
     * @return array<TwigFunction>
     */
    public function getFunctions(): array
    {
        return [
            new TwigFunction('brand_logos', $this->getBrandLogos->byName(...)),
        ];
    }
}
