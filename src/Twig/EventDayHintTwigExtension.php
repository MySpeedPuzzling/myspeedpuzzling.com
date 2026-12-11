<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Twig;

use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Twig\Extension\AbstractExtension;
use Twig\TwigFunction;

/**
 * `event_day_hint_enabled()` - whether the add/edit form wires its "When was it?" line at all (the kill switch
 * EVENT_DAY_HINT, docs/features/event-day-hint.md): off, the form carries no endpoint URL, so the controller stays idle
 * and asks nothing
 */
final class EventDayHintTwigExtension extends AbstractExtension
{
    public function __construct(
        #[Autowire(param: 'eventDayHint')]
        readonly private bool $enabled,
    ) {
    }

    /**
     * @return array<TwigFunction>
     */
    public function getFunctions(): array
    {
        return [
            new TwigFunction('event_day_hint_enabled', fn (): bool => $this->enabled),
        ];
    }
}
