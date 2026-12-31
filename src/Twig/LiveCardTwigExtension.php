<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Twig;

use SpeedPuzzling\Web\Services\LiveCard\EndedLiveCards;
use SpeedPuzzling\Web\Services\LiveCard\StopwatchCards;
use Twig\Extension\AbstractExtension;
use Twig\TwigFunction;

/**
 * For the bridge element `live-card` (native/_live_card.html.twig, docs/features/mobile-apps/lock-screen.md)
 */
final class LiveCardTwigExtension extends AbstractExtension
{
    public function __construct(
        readonly private EndedLiveCards $endedLiveCards,
        readonly private StopwatchCards $stopwatchCards,
    ) {
    }

    /**
     * @return array<TwigFunction>
     */
    public function getFunctions(): array
    {
        return [
            new TwigFunction('live_cards_ended', $this->endedLiveCards->take(...)),
            new TwigFunction('stopwatch_card_words', $this->stopwatchCards->words(...)),
        ];
    }
}
