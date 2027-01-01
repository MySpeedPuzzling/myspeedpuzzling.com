<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\EventWizard;

use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Controller\FirstTry\FirstTryConflictsController;
use SpeedPuzzling\Web\Entity\CompetitionSeries;
use SpeedPuzzling\Web\Exceptions\CompetitionSeriesNotFound;
use SpeedPuzzling\Web\Exceptions\OrganizationNotManaged;
use SpeedPuzzling\Web\FormData\CompetitionFormData;
use SpeedPuzzling\Web\FormType\EventWizardSeriesBasicsFormType;
use SpeedPuzzling\Web\Message\AddCompetitionSeries;
use SpeedPuzzling\Web\Message\AssignEventToOrganization;
use SpeedPuzzling\Web\Message\EditCompetitionSeries;
use SpeedPuzzling\Web\Query\GetEventWizardSeries;
use SpeedPuzzling\Web\Query\GetSeriesEditionIds;
use SpeedPuzzling\Web\Repository\CompetitionSeriesRepository;
use SpeedPuzzling\Web\Repository\OrganizationRepository;
use SpeedPuzzling\Web\Results\EventWizardProgress;
use SpeedPuzzling\Web\Results\InheritedLogo;
use SpeedPuzzling\Web\Security\AdminAccessVoter;
use SpeedPuzzling\Web\Security\OrganizationEditVoter;
use SpeedPuzzling\Web\Services\EventLogos\EventLogoInheritance;
use SpeedPuzzling\Web\Services\EventWizard\EventWizardAccess;
use SpeedPuzzling\Web\Services\EventWizard\EventWizardRefusal;
use SpeedPuzzling\Web\Services\EventWizard\EventWizardSeriesAccess;
use SpeedPuzzling\Web\Services\EventWizard\EventWizardSteps;
use SpeedPuzzling\Web\Services\EventWizard\ReviewReturn;
use SpeedPuzzling\Web\Services\Organizations\OrganizationSelectChoices;
use SpeedPuzzling\Web\Services\PhotoStash\FormPhotoStash;
use SpeedPuzzling\Web\Value\CountryCode;
use SpeedPuzzling\Web\Value\EventTypes;
use SpeedPuzzling\Web\Value\EventWizard\EventWizardPath;
use SpeedPuzzling\Web\Value\EventWizard\EventWizardStep;
use SpeedPuzzling\Web\Value\OrganizationItemKind;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\Form\ClickableInterface;
use Symfony\Component\Form\FormError;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Messenger\Exception\HandlerFailedException;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * The event creation wizard's "Basics" of a regular series (W-creation-wizard-research.md §3.3, W3): W1's Basics
 * without the date and time - "When" is the next step's rule. The country is kept for an online series too: it sets
 * the zone of every date's round.
 *
 * - New series (`event_wizard_series_basics`): the first save creates it as a draft (AddCompetitionSeries, isDraft) -
 *   the admins hear of it when it is published.
 * - A draft series again (`event_wizard_series_basics_edit`): EditCompetitionSeries, everything not asked here kept.
 *   A published series goes to its management page.
 *
 * A full-page form: saved → 303 (Dates, or the series' page for "Finish later"), refused → 422.
 */
#[IsGranted('IS_AUTHENTICATED_REMEMBERED')]
final class EventWizardSeriesBasicsController extends AbstractController
{
    public function __construct(
        private readonly EventWizardAccess $access,
        private readonly EventWizardSeriesAccess $seriesAccess,
        private readonly EventWizardSteps $eventWizardSteps,
        private readonly MessageBusInterface $messageBus,
        private readonly TranslatorInterface $translator,
        private readonly FormPhotoStash $formPhotoStash,
        private readonly OrganizationSelectChoices $organizationSelectChoices,
        private readonly OrganizationRepository $organizationRepository,
        private readonly CompetitionSeriesRepository $seriesRepository,
        private readonly EventLogoInheritance $eventLogoInheritance,
        private readonly GetEventWizardSeries $getEventWizardSeries,
        private readonly GetSeriesEditionIds $getSeriesEditionIds,
    ) {
    }

    #[Route(
        path: '/{_locale}/new-event/series/basics',
        name: 'event_wizard_series_basics',
        requirements: ['_locale' => 'en|cs|es|ja|fr|de'],
        methods: ['GET', 'POST'],
    )]
    #[Route(
        path: '/{_locale}/new-event/series/{seriesId}/basics',
        name: 'event_wizard_series_basics_edit',
        requirements: ['_locale' => 'en|cs|es|ja|fr|de', 'seriesId' => FirstTryConflictsController::ID_REQUIREMENT],
        methods: ['GET', 'POST'],
    )]
    public function __invoke(Request $request, null|string $seriesId = null): Response
    {
        $player = $this->access->player();
        $action = $request->getRequestUri();
        $addressId = $seriesId === null ? EventWizardEntryController::draftIdOf($request) : null;

        // The way back to the page that started a series: what was saved (as EventWizardBasicsController)
        if ($addressId !== null && $request->isMethod('GET') && $this->isAddedBy($addressId, $player->playerId)) {
            $seriesId = $addressId;
            $action = $this->generateUrl('event_wizard_series_basics_edit', ['seriesId' => $seriesId]);
        }

        if ($seriesId !== null) {
            $progress = $this->seriesAccess->draft($seriesId, EventWizardStep::SeriesBasics);

            if ($progress === null) {
                return $this->redirectToRoute('manage_competition_series', ['seriesId' => $seriesId]);
            }

            $series = $this->seriesRepository->get($seriesId);
            $formData = self::formData($series);
            $organizationName = null;
            $organizationChoices = $this->organizationSelectChoices->forPlayer($player->playerId, $this->isGranted(AdminAccessVoter::ADMIN_ACCESS), $formData->organizationId);
        } else {
            $progress = $this->eventWizardSteps->forNewEvent(EventWizardPath::Series);
            $series = null;
            $organizationChoices = $this->organizationSelectChoices->forPlayer($player->playerId, $this->isGranted(AdminAccessVoter::ADMIN_ACCESS));
            $formData = new CompetitionFormData();
            $formData->isOnline = false;
            $formData->isRecurring = true;
            $formData->organizationId = OrganizationSelectChoices::pick($organizationChoices, $request->query->getString('organization'));
            $organizationName = null;
            foreach ($organizationChoices as $choice) {
                if ($choice->id === $formData->organizationId) {
                    $organizationName = $choice->name;
                }
            }
            // The organization's country, else the player's
            $organizationCountry = $formData->organizationId !== null ? $this->organizationRepository->get($formData->organizationId)->countryCode : null;
            $formData->locationCountryCode = CountryCode::fromCode($organizationCountry)->name ?? CountryCode::fromCode($player->country)?->name;

            // Named by the address (the organization's own "Add event"): said, not asked
            if ($organizationName !== null) {
                $organizationChoices = [];
            }
        }

        $currentOrganizationId = $formData->organizationId;

        $currentLogo = $series?->logo;
        // The logo it shows without its own (EventLogo): its organization's - a new series only under the organization the
        // address names (a select that may still change says nothing)
        $inheritedLogo = match (true) {
            $series !== null => $this->eventLogoInheritance->ofSeries($series),
            $organizationName !== null => $this->eventLogoInheritance->ofOrganization($this->organizationRepository->get($formData->organizationId)),
            default => null,
        };
        $form = $this->createForm(EventWizardSeriesBasicsFormType::class, $formData, [
            'action' => $action,
            'organization_choices' => $organizationChoices !== [] ? $organizationChoices : null,
        ]);

        // A new series' id travels with the page (kept on a refused submit): a second submit creates nothing twice.
        // It is the address's own one (EventWizardEntryController), so the way back finds what was saved
        if ($series === null) {
            $form->get('draftId')->setData($addressId ?? Uuid::uuid7()->toString());
        }

        // A logo chosen for a refused submit comes back (FormPhotoStash)
        $restoredPhotos = $this->formPhotoStash->restore($request, $form, $player->playerId);
        $form->handleRequest($request);
        $this->formPhotoStash->reportLost($form, $restoredPhotos);

        // Off the organization's team since the page was opened - its choices came with the team
        if (
            $form->isSubmitted() && $form->has('organizationId') && $series !== null
            && $formData->organizationId !== null && $formData->organizationId !== $currentOrganizationId
            && $this->isGranted(OrganizationEditVoter::ORGANIZATION_EDIT, $formData->organizationId) === false
        ) {
            $form->get('organizationId')->addError(new FormError($this->translator->trans('organizer_tools.form.organization_not_managed')));
        }

        if ($form->isSubmitted() && $form->isValid()) {
            $data = $form->getData();
            $isOnline = $data->isOnline === true;

            if ($series === null) {
                $draftId = $form->get('draftId')->getData();
                $seriesId = is_string($draftId) && Uuid::isValid($draftId) ? strtolower($draftId) : Uuid::uuid7()->toString();
                $existing = $this->existingDraft($seriesId, $player->playerId, $data);

                // An id taken by anything but this very draft series: a fresh one
                if ($existing === false) {
                    $seriesId = Uuid::uuid7()->toString();
                }

                // The page was sent before: what is written on it now is saved into that series (EventWizardBasicsController)
                if ($existing === true) {
                    $series = $this->seriesRepository->get($seriesId);
                    $currentOrganizationId = $series->organization?->id->toString();
                }
            }

            try {
                if ($series === null) {
                    $this->addSeries($seriesId, $player->playerId, $data);
                } else {
                    $this->messageBus->dispatch(new EditCompetitionSeries(
                        seriesId: $series->id->toString(),
                        name: $data->name ?? '',
                        shortcut: $data->shortcut,
                        description: $data->description,
                        link: $data->link,
                        isOnline: $isOnline,
                        location: $isOnline ? null : $data->location,
                        locationCountryCode: $data->locationCountryCode,
                        logo: $data->logo,
                        maintainerIds: $data->maintainers,
                        eligibility: $data->eligibility,
                        // Not asked here - kept
                        schedule: $series->schedule,
                        eventTypes: EventTypes::of($data->eventTypes),
                        editionsGoingOnline: $isOnline ? $this->getSeriesEditionIds->ofInPerson($series->id->toString()) : [],
                    ));
                    $seriesId = $series->id->toString();

                    if ($data->organizationId !== $currentOrganizationId) {
                        $this->messageBus->dispatch(new AssignEventToOrganization(OrganizationItemKind::Series, $seriesId, $data->organizationId, $player->playerId));
                    }
                }
            } catch (HandlerFailedException | OrganizationNotManaged $failure) {
                if (EventWizardRefusal::find($failure, OrganizationNotManaged::class) === null) {
                    throw $failure;
                }

                // Left the organization's team since the entry screen
                $form->addError(new FormError($this->translator->trans('organizer_tools.form.organization_not_managed')));

                return $this->page($form, $progress, $restoredPhotos, $player->playerId, $organizationName, $currentLogo, $inheritedLogo);
            }

            $this->formPhotoStash->forget($restoredPhotos, $player->playerId);

            $later = $form->get('later');
            if ($later instanceof ClickableInterface && $later->isClicked()) {
                $this->addFlash('success', $this->translator->trans('event_wizard.flash.saved_for_later'));

                $slug = $this->seriesRepository->get($seriesId)->slug;

                return $slug !== null
                    ? $this->redirectToRoute('competition_series_detail', ['slug' => $slug], Response::HTTP_SEE_OTHER)
                    : $this->redirectToRoute('manage_competition_series', ['seriesId' => $seriesId], Response::HTTP_SEE_OTHER);
            }

            return $this->redirectToRoute((ReviewReturn::isAsked($request) ? EventWizardStep::SeriesReview : EventWizardStep::Dates)->route(), ['seriesId' => $seriesId], Response::HTTP_SEE_OTHER);
        }

        return $this->page($form, $progress, $restoredPhotos, $player->playerId, $organizationName, $currentLogo, $inheritedLogo);
    }

    private function addSeries(string $seriesId, string $playerId, CompetitionFormData $data): void
    {
        $isOnline = $data->isOnline === true;

        $this->messageBus->dispatch(new AddCompetitionSeries(
            seriesId: Uuid::fromString($seriesId),
            playerId: $playerId,
            name: $data->name ?? '',
            shortcut: $data->shortcut,
            description: $data->description,
            link: $data->link,
            isOnline: $isOnline,
            location: $isOnline ? null : $data->location,
            // Kept for an online series too - it sets the zone of the dates' rounds
            locationCountryCode: $data->locationCountryCode,
            logo: $data->logo,
            maintainerIds: $data->maintainers,
            organizationId: $data->organizationId,
            eligibility: $data->eligibility,
            eventTypes: EventTypes::of($data->eventTypes),
            isDraft: true,
            notifyAdmin: $this->isGranted(AdminAccessVoter::ADMIN_ACCESS) === false,
        ));
    }

    /**
     * Whether a new series' id is taken: null = free, true = the player's own draft (a second submit of the same page),
     * false = anything else
     */
    private function existingDraft(string $seriesId, string $playerId, CompetitionFormData $typed): null|bool
    {
        try {
            $state = $this->getEventWizardSeries->state($seriesId);
        } catch (CompetitionSeriesNotFound) {
            return null;
        }

        // Another name: a second series, typed in a second tab of the same link - it gets a draft of its own
        return $state->isDraft && $state->addedByPlayerId === strtolower($playerId)
            && $this->seriesRepository->get($seriesId)->name === ($typed->name ?? '');
    }

    private function isAddedBy(string $seriesId, string $playerId): bool
    {
        try {
            return $this->getEventWizardSeries->state($seriesId)->addedByPlayerId === strtolower($playerId);
        } catch (CompetitionSeriesNotFound) {
            return false;
        }
    }

    private static function formData(CompetitionSeries $series): CompetitionFormData
    {
        $formData = new CompetitionFormData();
        $formData->name = $series->name;
        $formData->shortcut = $series->shortcut;
        $formData->description = $series->description;
        $formData->link = $series->link;
        $formData->isOnline = $series->isOnline;
        $formData->location = $series->location;
        $formData->locationCountryCode = $series->locationCountryCode;
        $formData->maintainers = array_values(array_map(static fn ($maintainer): string => $maintainer->id->toString(), $series->maintainers->toArray()));
        $formData->eligibility = $series->eligibility;
        $formData->eventTypes = $series->eventTypes()->types ?? [];
        $formData->organizationId = $series->organization?->id->toString();
        // A series: no dates asked, the place optional
        $formData->isRecurring = true;

        return $formData;
    }

    /**
     * @param FormInterface<CompetitionFormData> $form
     * @param array<string, null|string> $restoredPhotos
     */
    private function page(FormInterface $form, EventWizardProgress $progress, array $restoredPhotos, string $playerId, null|string $organizationName, null|string $currentLogo, null|InheritedLogo $inheritedLogo = null): Response
    {
        return $this->render('event_wizard/series_basics.html.twig', [
            'form' => $form,
            'progress' => $progress,
            'step' => EventWizardStep::SeriesBasics,
            'organization_name' => $organizationName,
            'current_logo' => $currentLogo,
            'inherited_logo' => $inheritedLogo,
            'kept_photos' => $this->formPhotoStash->keep($form, $restoredPhotos, $playerId),
        ]);
    }
}
