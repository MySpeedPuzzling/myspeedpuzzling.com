<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Twig;

use SpeedPuzzling\Web\Value\EventLogo;
use Twig\Extension\AbstractExtension;
use Twig\TwigFunction;

/**
 * `event_logo(own, series_logo, organization_logo)` - the logo an event shows and where it comes from (EventLogo: its
 * own, else its series', else its organization's), null for none. The page passes the organization's logo only when
 * the viewer may see the organization (the crumbs' rule). A series: `event_logo(null, series.logo, organization_logo)`.
 */
final class EventLogoTwigExtension extends AbstractExtension
{
    /**
     * @return array<TwigFunction>
     */
    public function getFunctions(): array
    {
        return [
            new TwigFunction('event_logo', EventLogo::of(...)),
        ];
    }
}
