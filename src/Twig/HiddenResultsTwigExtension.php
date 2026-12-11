<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Twig;

use SpeedPuzzling\Web\Services\HiddenResults\HiddenUntilLabel;
use Twig\Extension\AbstractExtension;
use Twig\TwigFunction;

/**
 * hidden_until_moment(moment, zone) - "Sat 14 Dec, 10:00" (docs/features/hidden-results.md).
 */
final class HiddenResultsTwigExtension extends AbstractExtension
{
    public function __construct(
        readonly private HiddenUntilLabel $hiddenUntilLabel,
    ) {
    }

    public function getFunctions(): array
    {
        return [
            new TwigFunction('hidden_until_moment', $this->hiddenUntilLabel->format(...)),
        ];
    }
}
