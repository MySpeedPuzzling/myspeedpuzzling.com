<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Twig;

use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Results\LiveEventShortcut;
use SpeedPuzzling\Web\Services\LiveEventShortcuts;
use SpeedPuzzling\Web\Value\LiveEventWhen;
use Twig\Extension\AbstractExtension;
use Twig\TwigFunction;

/**
 * `live_event_shortcuts(playerId, route, routeParameters)` - the signed-in player's events of today for the "Your event is
 * live" pill (LiveEventShortcuts, docs/features/live-event-shortcut.md), without the event whose page this is.
 * base.html.twig is its only caller, and only for a signed-in player.
 *
 * `live_event_many_when(shortcuts)` - what the pill of several events says about time (LiveEventWhen::ofMany()).
 */
final class LiveEventShortcutTwigExtension extends AbstractExtension
{
    public function __construct(
        readonly private LiveEventShortcuts $liveEventShortcuts,
        readonly private ClockInterface $clock,
    ) {
    }

    /**
     * @return array<TwigFunction>
     */
    public function getFunctions(): array
    {
        return [
            new TwigFunction('live_event_shortcuts', $this->liveEventShortcuts->forPlayer(...)),
            new TwigFunction('live_event_many_when', $this->manyWhen(...)),
        ];
    }

    /**
     * @param list<LiveEventShortcut> $shortcuts
     */
    public function manyWhen(array $shortcuts): LiveEventWhen
    {
        return LiveEventWhen::ofMany(
            array_map(static fn (LiveEventShortcut $shortcut): LiveEventWhen => $shortcut->when, $shortcuts),
            $this->clock->now()->getTimestamp(),
        );
    }
}
