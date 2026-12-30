<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Twig;

use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Exceptions\CompetitionNotFound;
use SpeedPuzzling\Web\Exceptions\CompetitionSeriesNotFound;
use SpeedPuzzling\Web\Exceptions\OrganizationNotFound;
use SpeedPuzzling\Web\Query\GetEventDeletionFacts;
use SpeedPuzzling\Web\Query\GetLeaguesOfEvent;
use SpeedPuzzling\Web\Query\GetManagedLeagues;
use SpeedPuzzling\Web\Query\GetOrganizedEvents;
use SpeedPuzzling\Web\Results\EventRound;
use SpeedPuzzling\Web\Results\LeagueManage\LeagueOfEvent;
use SpeedPuzzling\Web\Results\LeagueManage\ManagedLeague;
use SpeedPuzzling\Web\Results\OrganizedEvent;
use SpeedPuzzling\Web\Security\AdminAccessVoter;
use SpeedPuzzling\Web\Security\LeagueEditVoter;
use SpeedPuzzling\Web\Services\EventRounds;
use SpeedPuzzling\Web\Services\Leagues\EventLeaguePlacesNotes;
use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;
use SpeedPuzzling\Web\Value\OrganizerBadge;
use Symfony\Component\Form\FormView;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;
use Twig\Extension\AbstractExtension;
use Twig\TwigFunction;

/**
 * `event_head(competition_id)`: what the header every manage page of an event or an edition shares says
 * (templates/event_manage/_layout.html.twig) - its name, dates, place, series and organization (one
 * statement); `event_badge(event)`: its state now.
 * `event_rounds(competition_id)`: the event's rounds by their id, as the rounds list has them (_round_head.html.twig).
 * `event_deletion(competition_id)`: what goes when it is deleted (EventDeletionFacts, one statement).
 * `form_landing(form, cards)`: the id of the first card with a refused field in it ({card id: [field, …]}), null = none.
 * `event_leagues(competition_id)`: the leagues that hold a round of it, only those the viewer may open (LEAGUE_MANAGE, as the
 * league's own page asks). `series_leagues(series_id)`: the leagues at home in a series, as "Your leagues" lists them.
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
        private readonly GetLeaguesOfEvent $getLeaguesOfEvent,
        private readonly GetManagedLeagues $getManagedLeagues,
        private readonly RetrieveLoggedUserProfile $retrieveLoggedUserProfile,
        private readonly AuthorizationCheckerInterface $authorizationChecker,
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
            new TwigFunction('event_leagues', $this->leagues(...)),
            new TwigFunction('series_leagues', $this->leaguesOfSeries(...)),
            new TwigFunction('event_league_places', $this->eventLeaguePlacesNotes->of(...)),
        ];
    }

    private function head(string $competitionId): OrganizedEvent
    {
        return $this->getOrganizedEvents->byIds([$competitionId], [])[0] ?? throw new CompetitionNotFound();
    }

    /**
     * @return list<LeagueOfEvent>
     */
    private function leagues(string $competitionId): array
    {
        return array_values(array_filter(
            $this->getLeaguesOfEvent->of($competitionId),
            fn (LeagueOfEvent $league): bool => $this->authorizationChecker->isGranted(LeagueEditVoter::LEAGUE_MANAGE, $league->id),
        ));
    }

    /**
     * @return list<ManagedLeague>
     */
    private function leaguesOfSeries(string $seriesId): array
    {
        $profile = $this->retrieveLoggedUserProfile->getProfile();

        if ($profile === null) {
            return [];
        }

        return $this->getManagedLeagues->forPlayer($profile->playerId, $this->authorizationChecker->isGranted(AdminAccessVoter::ADMIN_ACCESS), $seriesId, withRankings: true, withManaged: true);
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
