<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\LeagueWizard;

use DateTimeImmutable;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Exceptions\LeagueAccessDenied;
use SpeedPuzzling\Web\Exceptions\LeagueDivisionsInUse;
use SpeedPuzzling\Web\Exceptions\LeagueInputRefused;
use SpeedPuzzling\Web\Exceptions\LeagueRoundRefused;
use SpeedPuzzling\Web\Exceptions\OrganizationNotManaged;
use SpeedPuzzling\Web\FormData\LeagueWizardPlaceFormData;
use SpeedPuzzling\Web\FormData\LeagueWizardPlacesFormData;
use SpeedPuzzling\Web\FormType\LeagueWizardPlacesFormType;
use SpeedPuzzling\Web\Message\AddCompetition;
use SpeedPuzzling\Web\Message\AddCompetitionRound;
use SpeedPuzzling\Web\Message\AddEdition;
use SpeedPuzzling\Web\Message\SetUpLeagueWizardPlaces;
use SpeedPuzzling\Web\Results\LeagueManage\LeagueWizardState;
use SpeedPuzzling\Web\Security\AdminAccessVoter;
use SpeedPuzzling\Web\Services\EventWizard\EventWizardAccess;
use SpeedPuzzling\Web\Services\Leagues\LeagueLiveUpdates;
use SpeedPuzzling\Web\Services\Leagues\LeagueWizardPages;
use SpeedPuzzling\Web\Services\Leagues\LeagueWizardSeason;
use SpeedPuzzling\Web\Value\EventType;
use SpeedPuzzling\Web\Value\EventTypes;
use SpeedPuzzling\Web\Value\League\LeagueWizardStep;
use SpeedPuzzling\Web\Value\League\LeagueWizardWeekPlan;
use SpeedPuzzling\Web\Value\RoundTimezone;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\Form\FormError;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * The league wizard's "Where and when do you play?" (creation-wizard.md "A league", J5). One draft event per place
 * holding all its nights - an edition of a series home, a one-time event of an organization home - a night per week per
 * division ("Week 3 - Competitive"), weeks matched across places by date (LeagueWizardSeason), sides from the places
 * when they compete against each other (J16). Everything in one transaction (SetUpLeagueWizardPlaces). Once the league
 * has weeks the step only shows them: nights are changed on the league's weeks page, never re-created here.
 */
#[IsGranted('IS_AUTHENTICATED_REMEMBERED')]
final class LeagueWizardPlacesController extends AbstractController
{
    public function __construct(
        private readonly MessageBusInterface $messageBus,
        private readonly EventWizardAccess $access,
        private readonly LeagueWizardPages $pages,
        private readonly LeagueLiveUpdates $leagueLiveUpdates,
        private readonly TranslatorInterface $translator,
    ) {
    }

    #[Route(
        path: [
            'cs' => '/pruvodce-ligou/{leagueId}/mista',
            'en' => '/en/league-wizard/{leagueId}/places',
            'es' => '/es/league-wizard/{leagueId}/places',
            'ja' => '/ja/league-wizard/{leagueId}/places',
            'fr' => '/fr/league-wizard/{leagueId}/places',
            'de' => '/de/league-wizard/{leagueId}/places',
        ],
        name: 'league_wizard_places',
        requirements: ['leagueId' => '[0-9a-fA-F-]{36}'],
        methods: ['GET', 'POST'],
    )]
    public function __invoke(Request $request, string $leagueId): Response
    {
        $player = $this->access->player();
        $state = $this->pages->state($leagueId);

        if ($state->weeksCount > 0) {
            return LeagueWizardPages::private($this->render('league_wizard/places_done.html.twig', [
                'state' => $state,
                'step' => LeagueWizardStep::Places,
            ]));
        }

        $data = new LeagueWizardPlacesFormData();
        $data->country = $state->homeCountryCode ?? $player->countryCode?->name;
        $data->places = [new LeagueWizardPlaceFormData()];
        $data->hasDivisions = $state->divisions !== [];
        $data->divisions = $state->divisions !== [] ? array_map(static fn (array $division): string => $division['name'], $state->divisions) : ['', ''];

        $form = $this->createForm(LeagueWizardPlacesFormType::class, $data, [
            'action' => $this->generateUrl('league_wizard_places', ['leagueId' => $state->leagueId]),
        ]);
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            try {
                $this->messageBus->dispatch($this->message($state, $data, $player->playerId));
                $this->leagueLiveUpdates->changed($state->leagueId);

                return $this->redirectToRoute(LeagueWizardStep::Scoring->route(), ['leagueId' => $state->leagueId], Response::HTTP_SEE_OTHER);
            } catch (LeagueRoundRefused | LeagueInputRefused | LeagueAccessDenied | OrganizationNotManaged) {
                $form->addError(new FormError($this->translator->trans('league_wizard.places.refused')));
            } catch (LeagueDivisionsInUse) {
                $form->get('divisions')->addError(new FormError($this->translator->trans('league_wizard.places.divisions_in_use')));
            }
        }

        return $this->page($form, $state);
    }

    private function message(LeagueWizardState $state, LeagueWizardPlacesFormData $data, string $playerId): SetUpLeagueWizardPlaces
    {
        assert($data->firstNight !== null && $data->weeks !== null && $data->minutesLimit !== null && $data->country !== null);

        $places = $data->filledPlaces();
        $divisions = $data->divisionNames();
        $timezone = RoundTimezone::resolve(null, $data->country);
        $nights = LeagueWizardSeason::nights(
            $data->firstNight,
            $data->weeks,
            array_map(static fn (LeagueWizardPlaceFormData $place): array => ['weekday' => (int) $place->weekday, 'startTime' => trim((string) $place->startTime)], $places),
            $timezone,
        );

        $eventIds = [];
        $events = [];

        foreach ($places as $index => $place) {
            $eventIds[$index] = Uuid::uuid7();
            $first = LeagueWizardSeason::dayOf($data->firstNight, 1, (int) $place->weekday);
            $last = LeagueWizardSeason::dayOf($data->firstNight, $data->weeks + ($data->awardsNight ? 1 : 0), (int) $place->weekday);
            $name = count($places) > 1 ? sprintf('%s - %s', $state->name, trim((string) $place->name)) : $state->name;
            $events[] = $this->event($state, $eventIds[$index], $name, trim((string) $place->name), $data->country, $first, $last, $playerId);
        }

        $rounds = [];
        $weeks = [];

        foreach ($nights as $night) {
            $weekRounds = [];

            foreach ($divisions === [] ? [null] : $divisions as $division) {
                $roundId = Uuid::uuid7();
                $rounds[] = new AddCompetitionRound(
                    roundId: $roundId,
                    competitionId: $eventIds[$night->place]->toString(),
                    name: $division === null
                        ? $this->translator->trans('league_wizard.places.round_name', ['%week%' => $night->week])
                        : $this->translator->trans('league_wizard.places.round_name_division', ['%week%' => $night->week, '%division%' => $division]),
                    minutesLimit: $data->minutesLimit,
                    startsAt: $night->startsAt,
                    timezone: $timezone,
                    badgeBackgroundColor: null,
                    badgeTextColor: null,
                    category: $state->category,
                );
                $weekRounds[] = ['roundId' => $roundId->toString(), 'division' => $division];
            }

            $weeks[$night->week] = [...($weeks[$night->week] ?? []), ...$weekRounds];
        }

        $weekPlans = [];

        foreach ($weeks as $week => $weekRounds) {
            $weekPlans[] = new LeagueWizardWeekPlan(LeagueWizardSeason::weekStart($data->firstNight, $week), $weekRounds);
        }

        return new SetUpLeagueWizardPlaces(
            leagueId: $state->leagueId,
            actingPlayerId: $playerId,
            events: $events,
            rounds: $rounds,
            divisions: $divisions,
            sides: array_values(array_unique($data->sideOfPlaces())),
            weeks: $weekPlans,
        );
    }

    private function event(LeagueWizardState $state, \Ramsey\Uuid\UuidInterface $id, string $name, string $place, string $country, DateTimeImmutable $first, DateTimeImmutable $last, string $playerId): AddCompetition|AddEdition
    {
        if ($state->seriesId !== null) {
            return new AddEdition(
                competitionId: $id,
                seriesId: $state->seriesId,
                name: $name,
                dateFrom: $first,
                dateTo: $last,
                registrationLink: null,
                resultsLink: null,
                isDraft: true,
            );
        }

        return new AddCompetition(
            competitionId: $id,
            playerId: $playerId,
            name: $name,
            shortcut: null,
            description: null,
            link: null,
            registrationLink: null,
            resultsLink: null,
            location: $place,
            locationCountryCode: $country,
            dateFrom: $first,
            dateTo: $last,
            isOnline: false,
            logo: null,
            maintainerIds: [],
            notifyAdmin: $this->isGranted(AdminAccessVoter::ADMIN_ACCESS) === false,
            organizationId: $state->organizationId,
            eventTypes: EventTypes::of([EventType::Competition]),
            isDraft: true,
        );
    }

    /**
     * @param FormInterface<LeagueWizardPlacesFormData> $form
     */
    private function page(FormInterface $form, LeagueWizardState $state): Response
    {
        return LeagueWizardPages::private($this->render('league_wizard/places.html.twig', [
            'form' => $form,
            'state' => $state,
            'step' => LeagueWizardStep::Places,
        ]));
    }
}
