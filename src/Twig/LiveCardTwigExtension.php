<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Twig;

use SpeedPuzzling\Web\Services\LiveCard\EndedLiveCards;
use SpeedPuzzling\Web\Services\LiveCard\RoundCards;
use SpeedPuzzling\Web\Services\LiveCard\StopwatchCards;
use SpeedPuzzling\Web\Services\LiveEventShortcuts;
use SpeedPuzzling\Web\Services\OnlineEventPages;
use SpeedPuzzling\Web\Value\LiveCard;
use Symfony\Component\HttpFoundation\RequestStack;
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
        readonly private RoundCards $roundCards,
        readonly private LiveEventShortcuts $liveEventShortcuts,
        readonly private OnlineEventPages $onlineEventPages,
        readonly private RequestStack $requestStack,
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
            new TwigFunction('round_card', $this->roundCard(...)),
        ];
    }

    /**
     * The card of the player's round of today (docs/features/mobile-apps/lock-screen.md "A round"). Asked on every page in an app that
     * has the cards: only whoever has an event today, by the cached answer of "Your event is live", costs a statement
     */
    public function roundCard(string $playerId): null|LiveCard
    {
        $attributes = $this->requestStack->getMainRequest()?->attributes;
        $route = $attributes?->get('_canonical_route') ?? $attributes?->get('_route');

        // The pages of online events stay as they are
        if (is_string($route) && $this->onlineEventPages->includes($route)) {
            return null;
        }

        return $this->liveEventShortcuts->forPlayer($playerId) !== [] ? $this->roundCards->ofPlayer($playerId) : null;
    }
}
