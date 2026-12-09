<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Twig;

use SpeedPuzzling\Web\Services\HomeFeed\HomeFeedFeature;
use Twig\Extension\AbstractExtension;
use Twig\TwigFunction;

/**
 * `home_feed_visible()` for the few template branches that link into Home's feed (docs/features/home-feed/phase-2-feed.md)
 */
final class HomeFeedTwigExtension extends AbstractExtension
{
    public function __construct(
        readonly private HomeFeedFeature $homeFeedFeature,
    ) {
    }

    /**
     * @return array<TwigFunction>
     */
    public function getFunctions(): array
    {
        return [
            new TwigFunction('home_feed_visible', $this->homeFeedFeature->isVisible(...)),
        ];
    }
}
