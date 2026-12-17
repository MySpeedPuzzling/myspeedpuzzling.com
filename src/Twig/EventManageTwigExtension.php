<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Twig;

use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Exceptions\CompetitionNotFound;
use SpeedPuzzling\Web\Query\GetOrganizedEvents;
use SpeedPuzzling\Web\Results\OrganizedEvent;
use SpeedPuzzling\Web\Value\OrganizerBadge;
use Twig\Extension\AbstractExtension;
use Twig\TwigFunction;

/**
 * `event_head(competition_id)`: what the header every manage page of an event or an edition shares says
 * (templates/event_manage/_layout.html.twig) - its name, dates, place, series and organization (one
 * statement); `event_badge(event)`: its state now.
 */
final class EventManageTwigExtension extends AbstractExtension
{
    public function __construct(
        private readonly GetOrganizedEvents $getOrganizedEvents,
        private readonly ClockInterface $clock,
    ) {
    }

    public function getFunctions(): array
    {
        return [
            new TwigFunction('event_head', $this->head(...)),
            new TwigFunction('event_badge', fn (OrganizedEvent $event): OrganizerBadge => $event->badge($this->clock->now())),
        ];
    }

    private function head(string $competitionId): OrganizedEvent
    {
        return $this->getOrganizedEvents->byIds([$competitionId], [])[0] ?? throw new CompetitionNotFound();
    }
}
