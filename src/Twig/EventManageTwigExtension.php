<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Twig;

use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Exceptions\CompetitionNotFound;
use SpeedPuzzling\Web\Exceptions\CompetitionSeriesNotFound;
use SpeedPuzzling\Web\Exceptions\OrganizationNotFound;
use SpeedPuzzling\Web\Query\GetEventDeletionFacts;
use SpeedPuzzling\Web\Query\GetOrganizedEvents;
use SpeedPuzzling\Web\Results\EventRound;
use SpeedPuzzling\Web\Results\OrganizedEvent;
use SpeedPuzzling\Web\Services\EventRounds;
use SpeedPuzzling\Web\Services\Leagues\EventLeaguePlacesNotes;
use SpeedPuzzling\Web\Value\OrganizerBadge;
use Symfony\Component\Form\FormView;
use Twig\Extension\AbstractExtension;
use Twig\TwigFunction;

/**
 * `event_head(competition_id)`: what the header every manage page of an event or an edition shares says
 * (templates/event_manage/_layout.html.twig) - its name, dates, place, series and organization (one
 * statement); `event_badge(event)`: its state now.
 * `event_rounds(competition_id)`: the event's rounds by their id, as the rounds list has them (_round_head.html.twig).
 * `event_deletion(competition_id)`: what goes when it is deleted (EventDeletionFacts, one statement).
 * `form_landing(form, cards)`: the id of the first card with a refused field in it ({card id: [field, …]}), null = none.
 * `event_league_places(competition_id)`: the leagues whose other places are events of their own (EventLeaguePlacesNotes).
 */
final class EventManageTwigExtension extends AbstractExtension
{
    public function __construct(
        private readonly GetOrganizedEvents $getOrganizedEvents,
        private readonly EventRounds $eventRounds,
        private readonly GetEventDeletionFacts $getEventDeletionFacts,
        private readonly ClockInterface $clock,
        private readonly EventLeaguePlacesNotes $eventLeaguePlacesNotes,
    ) {
    }

    public function getFunctions(): array
    {
        return [
            new TwigFunction('event_head', $this->head(...)),
            new TwigFunction('series_head', fn (string $seriesId): OrganizedEvent => $this->getOrganizedEvents->byIds([], [$seriesId])[0] ?? throw new CompetitionSeriesNotFound()),
            new TwigFunction('organization_head', fn (string $organizationId): OrganizedEvent => $this->getOrganizedEvents->byIds([], [], [$organizationId])[0] ?? throw new OrganizationNotFound()),
            new TwigFunction('event_badge', fn (OrganizedEvent $event): OrganizerBadge => $event->badge($this->clock->now())),
            new TwigFunction('event_rounds', fn (string $competitionId): array => array_column(array_map(static fn (EventRound $round): array => [$round->round->id, $round], $this->eventRounds->of($competitionId)), 1, 0)),
            new TwigFunction('event_deletion', $this->getEventDeletionFacts->of(...)),
            new TwigFunction('form_landing', $this->formLanding(...)),
            new TwigFunction('event_league_places', $this->eventLeaguePlacesNotes->of(...)),
        ];
    }

    private function head(string $competitionId): OrganizedEvent
    {
        return $this->getOrganizedEvents->byIds([$competitionId], [])[0] ?? throw new CompetitionNotFound();
    }

    /**
     * @param array<string, list<string>> $cards
     */
    private function formLanding(FormView $form, array $cards): null|string
    {
        foreach ($cards as $id => $fields) {
            foreach ($fields as $field) {
                if (isset($form[$field]) && $form[$field]->vars['valid'] === false) {
                    return $id;
                }
            }
        }

        return null;
    }
}
