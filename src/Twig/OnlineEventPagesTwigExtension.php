<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Twig;

use SpeedPuzzling\Web\Services\OnlineEventPages;
use Twig\Extension\AbstractExtension;
use Twig\TwigFunction;

/**
 * For base.html.twig: `online_event_page(route)` - one of the pages that stay as they are until March 2027, and
 * `online_event_page_or_desk(route)` - one of those, the Results desk or the participants sheet
 */
final class OnlineEventPagesTwigExtension extends AbstractExtension
{
    public function __construct(
        readonly private OnlineEventPages $onlineEventPages,
    ) {
    }

    /**
     * @return array<TwigFunction>
     */
    public function getFunctions(): array
    {
        return [
            new TwigFunction('online_event_page', $this->onlineEventPages->includes(...)),
            new TwigFunction('online_event_page_or_desk', $this->onlineEventPages->staysLight(...)),
        ];
    }
}
