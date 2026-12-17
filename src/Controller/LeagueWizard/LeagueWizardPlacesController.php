<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\LeagueWizard;

use SpeedPuzzling\Web\Exceptions\LeagueAccessDenied;
use SpeedPuzzling\Web\Exceptions\LeagueDivisionsInUse;
use SpeedPuzzling\Web\Exceptions\LeagueInputRefused;
use SpeedPuzzling\Web\Exceptions\LeagueRoundRefused;
use SpeedPuzzling\Web\Exceptions\LeagueWizardNightTimeRefused;
use SpeedPuzzling\Web\Exceptions\OrganizationNotManaged;
use SpeedPuzzling\Web\FormData\LeagueWizardPlacesFormData;
use SpeedPuzzling\Web\FormType\LeagueWizardPlacesFormType;
use SpeedPuzzling\Web\Results\LeagueManage\LeagueWizardState;
use SpeedPuzzling\Web\Security\AdminAccessVoter;
use SpeedPuzzling\Web\Services\EventWizard\EventWizardAccess;
use SpeedPuzzling\Web\Services\Leagues\LeagueLiveUpdates;
use SpeedPuzzling\Web\Services\Leagues\LeagueWizardPages;
use SpeedPuzzling\Web\Services\Leagues\LeagueWizardPlacesPlanner;
use SpeedPuzzling\Web\Services\Leagues\LeagueWizardTimezones;
use SpeedPuzzling\Web\Value\League\LeagueWizardPlacesPlan;
use SpeedPuzzling\Web\Value\League\LeagueWizardStep;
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
 * The league wizard's "Where and when do you play?" (creation-wizard.md "A league", J5/J16) in two moves, as the event
 * wizard's Structure step: the answers are a GET form ("Show the nights") answered with a preview of what will be
 * created - each event with its places' first and last nights in their local time - and "Create the nights" POSTs the
 * same answers (read again from the query string, checked again) to SetUpLeagueWizardPlaces, one transaction
 * (LeagueWizardPlacesPlanner). While the organiser answers, the week strip is read again for the answers so far (the
 * turbo frame `league-wizard-season`, league_places_controller.js) - the calendar is counted in one place only,
 * LeagueWizardSeason. Once the league has weeks the step only shows them (a POST goes on to the next step):
 * nights are changed on the league's weeks page, never re-created here.
 */
#[IsGranted('IS_AUTHENTICATED_REMEMBERED')]
final class LeagueWizardPlacesController extends AbstractController
{
    public const string FORM = 'places';
    public const string SEASON_FRAME = 'league-wizard-season';
    /** The button "Remove these groups" - the answers without the groups that are sides already */
    public const string REMOVE_GROUPS = 'removeGroups';

    public function __construct(
        private readonly MessageBusInterface $messageBus,
        private readonly EventWizardAccess $access,
        private readonly LeagueWizardPages $pages,
        private readonly LeagueWizardPlacesPlanner $planner,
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

        if ($state->weeks !== []) {
            // A stale tab or the back button: the nights exist - on to the next step, never a 200 to a POST (Turbo)
            if ($request->isMethod('POST')) {
                return $this->redirectToRoute(LeagueWizardStep::Scoring->route(), ['leagueId' => $state->leagueId], Response::HTTP_SEE_OTHER);
            }

            return LeagueWizardPages::private($this->render('league_wizard/places_done.html.twig', [
                'state' => $state,
                'step' => LeagueWizardStep::Places,
            ]));
        }

        $country = $state->homeCountryCode ?? $player->countryCode?->name;
        $data = new LeagueWizardPlacesFormData();
        $data->country = $country;
        // Its zone filled in from the country, as in the event wizard
        $data->places = [LeagueWizardPlacesFormType::emptyPlace($country)];
        $data->hasDivisions = $state->divisions !== [];
        $data->divisions = $state->divisions !== [] ? array_map(static fn (array $division): string => $division['name'], $state->divisions) : ['', ''];

        $answers = $request->query->all(self::FORM);

        if (isset($answers[self::REMOVE_GROUPS])) {
            unset($answers[self::REMOVE_GROUPS], $answers['divisions']);
            $answers['hasDivisions'] = '0';
        }

        $answers = self::withoutEmptyPlaces($answers);
        $zonesToCheck = [];

        // The answers name another country (read through the form - its values are not the codes): its zones are
        // offered first, and a zone of another country (filled in for the country before) is no answer - the place's
        // zone is asked again (or filled in, when the country has one)
        if ($answers !== []) {
            $probe = new LeagueWizardPlacesFormData();
            $this->placesForm($probe, $country, $state->leagueId)->submit($answers, true);
            $zones = LeagueWizardTimezones::ofCountry($probe->country);

            if ($probe->country !== $country && $zones !== []) {
                $country = $probe->country;
                [$answers, $zonesToCheck] = self::withoutZonesOutside($answers, $country, $zones);
            }
        }

        $form = $this->placesForm($data, $country, $state->leagueId);

        if ($request->isMethod('POST') && $this->isCsrfTokenValid('league-wizard-places-' . $state->leagueId, $request->request->getString('_token')) === false) {
            throw $this->createAccessDeniedException();
        }

        if ($request->isMethod('POST') || $answers !== []) {
            $form->submit($answers, true);
        }

        // The country changed on the page: its default zone is filled in, and shown before anything is made of it
        foreach ($zonesToCheck as $index) {
            $form->get('places')->get((string) $index)->get('timezone')->addError(new FormError($this->translator->trans('event_wizard.basics.timezone_check')));
        }

        // Read before anything is answered completely: whatever is still missing is no refusal here
        if ($request->isMethod('GET') && $request->headers->get('Turbo-Frame') === self::SEASON_FRAME) {
            return LeagueWizardPages::private($this->render('league_wizard/_season.html.twig', ['data' => $data]));
        }

        $plan = null;

        if ($form->isSubmitted() && $form->isValid()) {
            try {
                $plan = $this->planner->plan($state, $data, $player->playerId, $this->isGranted(AdminAccessVoter::ADMIN_ACCESS) === false);
            } catch (LeagueWizardNightTimeRefused $refused) {
                $form->get('places')->get((string) $this->formIndexOf($data, $refused->place))->get('startTime')->addError(new FormError($this->translator->trans('league_wizard.places.time_clock_change', [
                    '%date%' => $refused->day->format('Y-m-d'),
                ])));
            }
        }

        if ($plan !== null && $request->isMethod('POST')) {
            try {
                $this->messageBus->dispatch($plan->message);
                $this->leagueLiveUpdates->changed($state->leagueId);

                return $this->redirectToRoute(LeagueWizardStep::Scoring->route(), ['leagueId' => $state->leagueId], Response::HTTP_SEE_OTHER);
            } catch (LeagueRoundRefused | LeagueInputRefused | LeagueAccessDenied | OrganizationNotManaged) {
                $form->addError(new FormError($this->translator->trans('league_wizard.places.refused')));
            } catch (LeagueDivisionsInUse) {
                $form->get('divisions')->addError(new FormError($this->translator->trans('league_wizard.places.divisions_in_use')));
            }

            $plan = null;
        }

        return $this->page($form, $state, $plan, $country, $request);
    }

    /**
     * The form row of the n-th filled place (empty rows are skipped by the plan)
     */
    private function formIndexOf(LeagueWizardPlacesFormData $data, int $filledIndex): int
    {
        $filled = 0;

        foreach ($data->places as $index => $place) {
            if ($place->isFilled()) {
                if ($filled === $filledIndex) {
                    return $index;
                }

                $filled++;
            }
        }

        return 0;
    }

    /**
     * @param FormInterface<LeagueWizardPlacesFormData> $form
     */
    private function page(FormInterface $form, LeagueWizardState $state, null|LeagueWizardPlacesPlan $plan, null|string $country, Request $request): Response
    {
        $response = $this->render('league_wizard/places.html.twig', [
            'form' => $form,
            'state' => $state,
            'step' => LeagueWizardStep::Places,
            'plan' => $plan,
            'confirm_url' => $request->getRequestUri(),
            // What a place without a zone of its own is said to start in (the early-hours hint)
            'zone' => LeagueWizardTimezones::defaultOf($country) ?? RoundTimezone::resolve(null, null),
        ]);

        // A refused POST is a 422 also when the form itself was fine (the transaction refused) - Turbo shows it
        if ($request->isMethod('POST') && $response->getStatusCode() === Response::HTTP_OK) {
            $response->setStatusCode(Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        return LeagueWizardPages::private($response);
    }

    /**
     * @return FormInterface<LeagueWizardPlacesFormData>
     */
    private function placesForm(LeagueWizardPlacesFormData $data, null|string $country, string $leagueId): FormInterface
    {
        return $this->container->get('form.factory')->createNamed(self::FORM, LeagueWizardPlacesFormType::class, $data, [
            'method' => 'GET',
            'csrf_protection' => false,
            'country' => $country,
            'action' => $this->generateUrl('league_wizard_places', ['leagueId' => $leagueId]),
        ]);
    }

    /**
     * @param array<mixed> $answers
     * @param list<string> $zones the zones of the country
     *
     * @return array{array<mixed>, list<int|string>} the answers, and the places whose zone the organiser should look at
     */
    private static function withoutZonesOutside(array $answers, null|string $country, array $zones): array
    {
        $toCheck = [];

        if (!is_array($answers['places'] ?? null)) {
            return [$answers, $toCheck];
        }

        foreach ($answers['places'] as $index => $place) {
            if (is_array($place) && is_string($place['timezone'] ?? null) && $place['timezone'] !== '' && !in_array($place['timezone'], $zones, true)) {
                $place['timezone'] = LeagueWizardTimezones::defaultOf($country);
                $answers['places'][$index] = $place;

                if (LeagueWizardTimezones::hasSeveralClocks($country)) {
                    $toCheck[] = $index;
                }
            }
        }

        return [$answers, $toCheck];
    }

    /**
     * A row with nothing typed is no place (its zone was filled in by the page) - the first one stays when there is no
     * other, so that what is missing is said at its fields
     *
     * @param array<mixed> $answers
     *
     * @return array<mixed>
     */
    private static function withoutEmptyPlaces(array $answers): array
    {
        if (!is_array($answers['places'] ?? null) || $answers['places'] === []) {
            return $answers;
        }

        $typed = static fn (mixed $place, string $field): bool => is_array($place) && is_string($place[$field] ?? null) && trim($place[$field]) !== '';
        $started = array_filter($answers['places'], static fn (mixed $place): bool => $typed($place, 'name') || $typed($place, 'weekday') || $typed($place, 'startTime'));
        $answers['places'] = $started !== [] ? $started : array_slice($answers['places'], 0, 1, true);

        return $answers;
    }
}
