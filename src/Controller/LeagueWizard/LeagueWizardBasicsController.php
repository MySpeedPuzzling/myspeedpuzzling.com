<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\LeagueWizard;

use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Exceptions\LeagueAccessDenied;
use SpeedPuzzling\Web\Exceptions\LeagueCategoryLocked;
use SpeedPuzzling\Web\Exceptions\LeagueHomeInvalid;
use SpeedPuzzling\Web\Exceptions\LeagueInputRefused;
use SpeedPuzzling\Web\FormData\LeagueWizardBasicsFormData;
use SpeedPuzzling\Web\FormType\LeagueWizardBasicsFormType;
use SpeedPuzzling\Web\Message\AddCompetitionSeries;
use SpeedPuzzling\Web\Message\ChangeSeriesLogo;
use SpeedPuzzling\Web\Message\CreateLeague;
use SpeedPuzzling\Web\Message\EditLeague;
use SpeedPuzzling\Web\Message\StartLeagueWizard;
use SpeedPuzzling\Web\Query\GetLeagueHomeChoices;
use SpeedPuzzling\Web\Query\GetManagedSeries;
use SpeedPuzzling\Web\Repository\CompetitionSeriesRepository;
use SpeedPuzzling\Web\Repository\LeagueRepository;
use SpeedPuzzling\Web\Results\InheritedLogo;
use SpeedPuzzling\Web\Results\LeagueManage\LeagueHomeChoice;
use SpeedPuzzling\Web\Results\LeagueManage\LeagueWizardState;
use SpeedPuzzling\Web\Results\ManagedSeries;
use SpeedPuzzling\Web\Security\AdminAccessVoter;
use SpeedPuzzling\Web\Security\LeagueEditVoter;
use SpeedPuzzling\Web\Services\EventLogos\EventLogoInheritance;
use SpeedPuzzling\Web\Services\EventWizard\EventWizardAccess;
use SpeedPuzzling\Web\Services\EventWizard\ReviewReturn;
use SpeedPuzzling\Web\Services\Leagues\LeagueLiveUpdates;
use SpeedPuzzling\Web\Services\Leagues\LeagueWizardPages;
use SpeedPuzzling\Web\Services\PhotoStash\FormPhotoStash;
use SpeedPuzzling\Web\Value\EventType;
use SpeedPuzzling\Web\Value\EventTypes;
use SpeedPuzzling\Web\Value\League\LeagueWizardStep;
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
 * The league wizard's first step, "What's your league called, and who plays?" (creation-wizard.md "A league", J4) -
 * where the entry's "A league" card leads. New: name, solo / pairs / teams and where the league lives: an organization or
 * a series the player edits - organizations first, the only one preselected - or a new series named like the league (the
 * default otherwise). Whose team manages the league follows from it, so each choice says that. `?organization=`
 * preselects that one and puts a new series under it. The save creates the league (StartLeagueWizard) and goes on to the nights. With
 * `?league=` (going back): name and who plays only (EditLeague; who plays is fixed once the league has nights).
 */
#[IsGranted('IS_AUTHENTICATED_REMEMBERED')]
final class LeagueWizardBasicsController extends AbstractController
{
    private const int HOMES_AS_CARDS = 7;
    private const int FIRST_HOMES = 5;

    public function __construct(
        private readonly MessageBusInterface $messageBus,
        private readonly EventWizardAccess $access,
        private readonly GetLeagueHomeChoices $getLeagueHomeChoices,
        private readonly GetManagedSeries $getManagedSeries,
        private readonly LeagueRepository $leagueRepository,
        private readonly LeagueWizardPages $pages,
        private readonly LeagueLiveUpdates $leagueLiveUpdates,
        private readonly TranslatorInterface $translator,
        private readonly FormPhotoStash $formPhotoStash,
        private readonly CompetitionSeriesRepository $seriesRepository,
        private readonly EventLogoInheritance $eventLogoInheritance,
    ) {
    }

    #[Route(
        path: [
            'cs' => '/pruvodce-ligou',
            'en' => '/en/league-wizard',
            'es' => '/es/league-wizard',
            'ja' => '/ja/league-wizard',
            'fr' => '/fr/league-wizard',
            'de' => '/de/league-wizard',
        ],
        name: 'league_wizard_basics',
        methods: ['GET', 'POST'],
    )]
    public function __invoke(Request $request): Response
    {
        $player = $this->access->player();
        $existingId = $request->query->getString('league');

        if ($existingId !== '') {
            return $this->existing($request, $this->pages->state($existingId), $player->playerId);
        }

        // The player's organizations first: a page of its own would leave the league outside their team
        $homes = $this->getLeagueHomeChoices->forPlayer($player->playerId);
        $organizations = array_values(array_filter($homes, static fn (LeagueHomeChoice $home): bool => $home->kind === LeagueHomeChoice::ORGANIZATION));
        $homes = [...$organizations, ...array_values(array_filter($homes, static fn (LeagueHomeChoice $home): bool => $home->kind !== LeagueHomeChoice::ORGANIZATION))];
        $organizationId = self::organizationOf($organizations, $request->query->getString('organization'));
        $obvious = $organizationId ?? (count($organizations) === 1 ? $organizations[0]->id : null);

        $data = new LeagueWizardBasicsFormData();
        $data->country = $player->countryCode?->name;

        if ($obvious !== null) {
            $data->home = LeagueHomeChoice::ORGANIZATION . ':' . $obvious;
        }

        $form = $this->createForm(LeagueWizardBasicsFormType::class, $data, [
            'homes' => $homes,
            'action' => $request->getRequestUri(),
            'logo_field' => true,
        ]);

        if ($request->isMethod('GET')) {
            $form->get('leagueId')->setData(Uuid::uuid7()->toString());
            $form->get('seriesId')->setData(Uuid::uuid7()->toString());
        }

        // A logo chosen for a refused submit comes back (FormPhotoStash)
        $restoredPhotos = $this->formPhotoStash->restore($request, $form, $player->playerId);
        $form->handleRequest($request);
        $this->formPhotoStash->reportLost($form, $restoredPhotos);

        if ($form->isSubmitted() && $form->isValid()) {
            $leagueId = Uuid::isValid((string) $data->leagueId) ? strtolower((string) $data->leagueId) : Uuid::uuid7()->toString();

            // A second submit of the same page: the league is there already
            if ($this->leagueRepository->find($leagueId) !== null) {
                if ($this->isGranted(LeagueEditVoter::LEAGUE_EDIT, $leagueId)) {
                    return $this->redirectToRoute(LeagueWizardStep::Places->route(), ['leagueId' => $leagueId], Response::HTTP_SEE_OTHER);
                }

                $leagueId = Uuid::uuid7()->toString();
            }

            assert($data->category !== null);
            $home = LeagueHomeChoice::parse($data->home);
            $newSeries = null;

            if ($home === null) {
                $seriesId = Uuid::isValid((string) $data->seriesId) ? strtolower((string) $data->seriesId) : Uuid::uuid7()->toString();
                $newSeries = new AddCompetitionSeries(
                    seriesId: Uuid::fromString($seriesId),
                    playerId: $player->playerId,
                    name: trim((string) $data->name),
                    shortcut: null,
                    description: null,
                    link: null,
                    isOnline: false,
                    location: null,
                    locationCountryCode: $data->country,
                    // The league's logo lives on its series (docs/features/leagues/README.md "Logo")
                    logo: $data->logo,
                    maintainerIds: [],
                    organizationId: $organizationId,
                    eventTypes: EventTypes::of([EventType::Competition]),
                    isDraft: true,
                    notifyAdmin: $this->isGranted(AdminAccessVoter::ADMIN_ACCESS) === false,
                );
                $home = [LeagueHomeChoice::SERIES, $seriesId];
            }

            try {
                $this->messageBus->dispatch(new StartLeagueWizard(
                    league: new CreateLeague(
                        leagueId: Uuid::fromString($leagueId),
                        name: (string) $data->name,
                        category: $data->category,
                        seriesId: $home[0] === LeagueHomeChoice::SERIES ? $home[1] : null,
                        organizationId: $home[0] === LeagueHomeChoice::ORGANIZATION ? $home[1] : null,
                        actingPlayerId: $player->playerId,
                    ),
                    newSeries: $newSeries,
                ));

                // An existing series as its home: the logo becomes that series' (a new series got it above); an
                // organization as its home has no series - its organization's logo shows, the field is not offered
                if ($newSeries === null && $home[0] === LeagueHomeChoice::SERIES && $data->logo !== null) {
                    $this->messageBus->dispatch(new ChangeSeriesLogo(seriesId: $home[1], logo: $data->logo));
                }

                $this->formPhotoStash->forget($restoredPhotos, $player->playerId);
                $this->leagueLiveUpdates->changed($leagueId);

                return $this->redirectToRoute(LeagueWizardStep::Places->route(), ['leagueId' => $leagueId], Response::HTTP_SEE_OTHER);
            } catch (LeagueInputRefused $refused) {
                $field = $form->has($refused->field) ? $form->get($refused->field) : $form;
                $field->addError(new FormError($this->translator->trans('league_manage.errors.' . $refused->reason)));
            } catch (LeagueAccessDenied | LeagueHomeInvalid) {
                $form->get('home')->addError(new FormError($this->translator->trans('league_wizard.basics.home_not_managed')));
            }
        }

        return $this->page($form, null, $homes, $player->playerId, $organizationId, $this->formPhotoStash->keep($form, $restoredPhotos, $player->playerId));
    }

    private function existing(Request $request, LeagueWizardState $state, string $playerId): Response
    {
        $data = new LeagueWizardBasicsFormData();
        $data->name = $state->name;
        $data->category = $state->category;

        // The league's logo = its series' (a league in an organization has none - its organization's shows)
        $series = $state->seriesId !== null ? $this->seriesRepository->get($state->seriesId) : null;
        $currentLogo = $series?->logo;
        $inheritedLogo = $series !== null ? $this->eventLogoInheritance->ofSeries($series) : null;

        $form = $this->createForm(LeagueWizardBasicsFormType::class, $data, [
            'existing' => true,
            'category_locked' => $state->hasNights(),
            'action' => $request->getRequestUri(),
            'logo_field' => $series !== null,
            'remove_logo_field' => $currentLogo !== null && $inheritedLogo !== null,
        ]);
        $restoredPhotos = $this->formPhotoStash->restore($request, $form, $playerId);
        $form->handleRequest($request);
        $this->formPhotoStash->reportLost($form, $restoredPhotos);

        // Stored rules this deploy cannot read are never overwritten by the defaults shown instead - changed on the
        // league's settings page
        if ($form->isSubmitted() && $state->rulesReadable === false) {
            $form->addError(new FormError($this->translator->trans('league_wizard.basics.rules_unreadable')));
        }

        if ($form->isSubmitted() && $form->isValid()) {
            try {
                $this->messageBus->dispatch(new EditLeague(
                    leagueId: $state->leagueId,
                    name: (string) $data->name,
                    description: $state->description,
                    category: $state->hasNights() ? $state->category : ($data->category ?? $state->category),
                    rules: $state->rules,
                ));

                if ($state->seriesId !== null && ($data->logo !== null || ($form->has('removeLogo') && $data->removeLogo))) {
                    $this->messageBus->dispatch(new ChangeSeriesLogo(seriesId: $state->seriesId, logo: $data->logo, remove: $data->removeLogo));
                }

                $this->formPhotoStash->forget($restoredPhotos, $playerId);
                $this->leagueLiveUpdates->changed($state->leagueId);

                return $this->redirectToRoute((ReviewReturn::isAsked($request) ? LeagueWizardStep::Review : LeagueWizardStep::Places)->route(), ['leagueId' => $state->leagueId], Response::HTTP_SEE_OTHER);
            } catch (LeagueInputRefused $refused) {
                $field = $form->has($refused->field) ? $form->get($refused->field) : $form;
                $field->addError(new FormError($this->translator->trans('league_manage.errors.' . $refused->reason)));
            } catch (LeagueCategoryLocked) {
                $form->get('category')->addError(new FormError($this->translator->trans('league_wizard.basics.category_locked')));
            }
        }

        return $this->page($form, $state, keptPhotos: $this->formPhotoStash->keep($form, $restoredPhotos, $playerId), currentLogo: $currentLogo, inheritedLogo: $inheritedLogo);
    }

    /**
     * @param FormInterface<LeagueWizardBasicsFormData> $form
     * @param list<LeagueHomeChoice> $homes
     * @param array<string, mixed> $keptPhotos
     */
    private function page(FormInterface $form, null|LeagueWizardState $state, array $homes = [], string $playerId = '', null|string $organizationId = null, array $keptPhotos = [], null|string $currentLogo = null, null|InheritedLogo $inheritedLogo = null): Response
    {
        return LeagueWizardPages::private($this->render('league_wizard/basics.html.twig', [
            'form' => $form,
            'state' => $state,
            'step' => LeagueWizardStep::Basics,
            'homes' => $homes,
            'first_homes' => $homes === [] ? [] : $this->firstHomes($homes, $playerId, $organizationId),
            'kept_photos' => $keptPhotos,
            'current_logo' => $currentLogo,
            'inherited_logo' => $inheritedLogo,
            // A new page made here belongs to it (`?organization=`) - its team manages the league too
            'under' => array_find($homes, static fn (LeagueHomeChoice $home): bool => $home->kind === LeagueHomeChoice::ORGANIZATION && $home->id === $organizationId),
        ]));
    }

    /**
     * The pages shown as cards under "Where does it belong?": all of a few, else the one the player came from, the series
     * with the latest dates and an organization or two - the rest stands in a searchable list below them
     *
     * @param list<LeagueHomeChoice> $homes
     * @return list<string> LeagueHomeChoice::value() of each
     */
    private function firstHomes(array $homes, string $playerId, null|string $organizationId): array
    {
        $values = array_map(static fn (LeagueHomeChoice $home): string => $home->value(), $homes);

        if (count($homes) <= self::HOMES_AS_CARDS) {
            return $values;
        }

        $first = $organizationId !== null ? [LeagueHomeChoice::ORGANIZATION . ':' . $organizationId] : [];
        $series = array_map(
            static fn (ManagedSeries $managed): string => LeagueHomeChoice::SERIES . ':' . $managed->id,
            $this->getManagedSeries->forPlayer($playerId, $organizationId),
        );
        $organizations = array_filter($values, static fn (string $value): bool => str_starts_with($value, LeagueHomeChoice::ORGANIZATION . ':'));

        return array_values(array_intersect(
            $values,
            array_slice(array_unique([...$first, ...array_slice($series, 0, 3), ...$organizations]), 0, self::FIRST_HOMES),
        ));
    }

    /**
     * The organization of `?organization=` when the player may put a league there, else null
     *
     * @param list<LeagueHomeChoice> $homes
     */
    private static function organizationOf(array $homes, string $organizationId): null|string
    {
        foreach ($homes as $home) {
            if ($home->kind === LeagueHomeChoice::ORGANIZATION && $home->id === strtolower(trim($organizationId))) {
                return $home->id;
            }
        }

        return null;
    }
}
