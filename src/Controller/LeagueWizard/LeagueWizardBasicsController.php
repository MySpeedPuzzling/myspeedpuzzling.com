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
use SpeedPuzzling\Web\Message\CreateLeague;
use SpeedPuzzling\Web\Message\EditLeague;
use SpeedPuzzling\Web\Message\StartLeagueWizard;
use SpeedPuzzling\Web\Query\GetLeagueHomeChoices;
use SpeedPuzzling\Web\Repository\LeagueRepository;
use SpeedPuzzling\Web\Results\LeagueManage\LeagueHomeChoice;
use SpeedPuzzling\Web\Results\LeagueManage\LeagueWizardState;
use SpeedPuzzling\Web\Security\AdminAccessVoter;
use SpeedPuzzling\Web\Security\LeagueEditVoter;
use SpeedPuzzling\Web\Services\EventWizard\EventWizardAccess;
use SpeedPuzzling\Web\Services\Leagues\LeagueLiveUpdates;
use SpeedPuzzling\Web\Services\Leagues\LeagueWizardPages;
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
 * where the entry's "A league" card leads. New: name, solo / pairs / teams and where the league lives (a new series
 * named like it - the default - or a series / organization the player edits; `?organization=` preselects that one and
 * puts a new series under it); the save creates the league (StartLeagueWizard) and goes on to the nights. With
 * `?league=` (going back): name and who plays only (EditLeague; who plays is fixed once the league has nights).
 */
#[IsGranted('IS_AUTHENTICATED_REMEMBERED')]
final class LeagueWizardBasicsController extends AbstractController
{
    public function __construct(
        private readonly MessageBusInterface $messageBus,
        private readonly EventWizardAccess $access,
        private readonly GetLeagueHomeChoices $getLeagueHomeChoices,
        private readonly LeagueRepository $leagueRepository,
        private readonly LeagueWizardPages $pages,
        private readonly LeagueLiveUpdates $leagueLiveUpdates,
        private readonly TranslatorInterface $translator,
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
            return $this->existing($request, $this->pages->state($existingId));
        }

        $homes = $this->getLeagueHomeChoices->forPlayer($player->playerId);
        $organizationId = self::organizationOf($homes, $request->query->getString('organization'));

        $data = new LeagueWizardBasicsFormData();
        $data->country = $player->countryCode?->name;

        if ($organizationId !== null) {
            $data->home = LeagueHomeChoice::ORGANIZATION . ':' . $organizationId;
        }

        $form = $this->createForm(LeagueWizardBasicsFormType::class, $data, [
            'homes' => $homes,
            'action' => $request->getRequestUri(),
        ]);

        if ($request->isMethod('GET')) {
            $form->get('leagueId')->setData(Uuid::uuid7()->toString());
            $form->get('seriesId')->setData(Uuid::uuid7()->toString());
        }

        $form->handleRequest($request);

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
                    logo: null,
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

                $this->leagueLiveUpdates->changed($leagueId);

                return $this->redirectToRoute(LeagueWizardStep::Places->route(), ['leagueId' => $leagueId], Response::HTTP_SEE_OTHER);
            } catch (LeagueInputRefused $refused) {
                $field = $form->has($refused->field) ? $form->get($refused->field) : $form;
                $field->addError(new FormError($this->translator->trans('league_manage.errors.' . $refused->reason)));
            } catch (LeagueAccessDenied | LeagueHomeInvalid) {
                $form->get('home')->addError(new FormError($this->translator->trans('league_wizard.basics.home_not_managed')));
            }
        }

        return $this->page($form, null);
    }

    private function existing(Request $request, LeagueWizardState $state): Response
    {
        $data = new LeagueWizardBasicsFormData();
        $data->name = $state->name;
        $data->category = $state->category;

        $form = $this->createForm(LeagueWizardBasicsFormType::class, $data, [
            'existing' => true,
            'category_locked' => $state->hasNights(),
            'action' => $request->getRequestUri(),
        ]);
        $form->handleRequest($request);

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

                $this->leagueLiveUpdates->changed($state->leagueId);

                return $this->redirectToRoute(LeagueWizardStep::Places->route(), ['leagueId' => $state->leagueId], Response::HTTP_SEE_OTHER);
            } catch (LeagueInputRefused $refused) {
                $field = $form->has($refused->field) ? $form->get($refused->field) : $form;
                $field->addError(new FormError($this->translator->trans('league_manage.errors.' . $refused->reason)));
            } catch (LeagueCategoryLocked) {
                $form->get('category')->addError(new FormError($this->translator->trans('league_wizard.basics.category_locked')));
            }
        }

        return $this->page($form, $state);
    }

    /**
     * @param FormInterface<LeagueWizardBasicsFormData> $form
     */
    private function page(FormInterface $form, null|LeagueWizardState $state): Response
    {
        return LeagueWizardPages::private($this->render('league_wizard/basics.html.twig', [
            'form' => $form,
            'state' => $state,
            'step' => LeagueWizardStep::Basics,
        ]));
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
