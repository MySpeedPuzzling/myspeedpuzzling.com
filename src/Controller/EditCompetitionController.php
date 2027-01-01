<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller;

use SpeedPuzzling\Web\Exceptions\WholeTeamsRegistered;
use SpeedPuzzling\Web\Entity\CompetitionRound;
use SpeedPuzzling\Web\Exceptions\CompetitionSlugTaken;
use SpeedPuzzling\Web\Exceptions\OnlineTimingInUse;
use SpeedPuzzling\Web\Exceptions\OrganizationNotManaged;
use SpeedPuzzling\Web\FormData\CompetitionFormData;
use SpeedPuzzling\Web\FormType\CompetitionFormType;
use SpeedPuzzling\Web\Message\AssignEventToOrganization;
use SpeedPuzzling\Web\Message\EditCompetition;
use SpeedPuzzling\Web\Query\GetCompetitionEvents;
use SpeedPuzzling\Web\Repository\CompetitionRepository;
use SpeedPuzzling\Web\Repository\CompetitionRoundRepository;
use SpeedPuzzling\Web\Results\OrganizationRef;
use SpeedPuzzling\Web\Security\AdminAccessVoter;
use SpeedPuzzling\Web\Security\CompetitionEditVoter;
use SpeedPuzzling\Web\Security\OrganizationEditVoter;
use SpeedPuzzling\Web\Services\CompetitionToolkit\CompetitionDisplayLiveUpdates;
use SpeedPuzzling\Web\Services\CompetitionUrlField;
use SpeedPuzzling\Web\Services\EventDateShift;
use SpeedPuzzling\Web\Services\EventLogos\EventLogoInheritance;
use SpeedPuzzling\Web\Services\EventRoundsSpan;
use SpeedPuzzling\Web\Services\EventsPage\EventsPageDates;
use SpeedPuzzling\Web\Services\Organizations\OrganizationSelectChoices;
use SpeedPuzzling\Web\Services\PhotoStash\FormPhotoStash;
use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;
use SpeedPuzzling\Web\Services\SeriesEditions\DayInName;
use SpeedPuzzling\Web\Value\EventTypes;
use SpeedPuzzling\Web\Value\OrganizationItemKind;
use SpeedPuzzling\Web\Value\ReturnUrl;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\Form\FormError;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Edit an event or an edition. docs/features/organizations/README.md "Forms": a one-time event has the "Organization"
 * select (changing it moves the event - AssignEventToOrganization after the edit), an edition shows its series'
 * organization read-only (it has none of its own); both have "Who can enter".
 */
#[IsGranted('IS_AUTHENTICATED_REMEMBERED')]
final class EditCompetitionController extends AbstractController
{
    public function __construct(
        private readonly MessageBusInterface $messageBus,
        private readonly CompetitionRepository $competitionRepository,
        private readonly CompetitionRoundRepository $competitionRoundRepository,
        private readonly GetCompetitionEvents $getCompetitionEvents,
        private readonly TranslatorInterface $translator,
        private readonly CompetitionUrlField $urlField,
        private readonly FormPhotoStash $formPhotoStash,
        private readonly RetrieveLoggedUserProfile $retrieveLoggedUserProfile,
        private readonly OrganizationSelectChoices $organizationSelectChoices,
        private readonly EventDateShift $eventDateShift,
        private readonly CompetitionDisplayLiveUpdates $displayLiveUpdates,
        private readonly EventsPageDates $eventsPageDates,
        private readonly DayInName $dayInName,
        private readonly EventLogoInheritance $eventLogoInheritance,
        private readonly EventRoundsSpan $eventRoundsSpan,
    ) {
    }

    #[Route(
        path: [
            'cs' => '/upravit-udalost/{competitionId}',
            'en' => '/en/edit-event/{competitionId}',
            'es' => '/es/edit-event/{competitionId}',
            'ja' => '/ja/edit-event/{competitionId}',
            'fr' => '/fr/edit-event/{competitionId}',
            'de' => '/de/edit-event/{competitionId}',
        ],
        name: 'edit_competition',
    )]
    public function __invoke(Request $request, string $competitionId): Response
    {
        // Loaded before the access check: a missing event (a deleted draft) is 404, not 403
        $competition = $this->competitionRepository->get($competitionId);
        $this->denyAccessUnlessGranted(CompetitionEditVoter::COMPETITION_EDIT, $competitionId);

        $competitionEvent = $this->getCompetitionEvents->byId($competitionId);

        $seriesId = $competition->series?->id->toString();
        $seriesSlug = $competition->series?->slug;

        // An edition's organization is its series' - shown read-only (read before any message clears the entity manager)
        $seriesOrganization = $competition->series?->organization;
        $seriesOrganizationRef = $seriesOrganization !== null ? new OrganizationRef(
            id: $seriesOrganization->id->toString(),
            name: $seriesOrganization->name,
            shortName: $seriesOrganization->shortName,
            slug: $seriesOrganization->slug,
            isPublic: $seriesOrganization->isPubliclyVisible(),
        ) : null;

        $formData = CompetitionFormData::fromCompetition($competition, $this->eventRoundsSpan->daysOf($competition));
        $formData->slug = $competition->slug;
        $currentOrganizationId = $formData->organizationId;
        // Editors have a player profile
        $playerId = $this->retrieveLoggedUserProfile->getProfile()?->playerId;
        // An edition belongs to its series' organization - no select of its own
        $organizationChoices = $seriesId === null && $playerId !== null
            ? $this->organizationSelectChoices->forPlayer($playerId, $this->isGranted(AdminAccessVoter::ADMIN_ACCESS), $currentOrganizationId)
            : [];

        // "Move the rounds too" - offered while no round has begun, ticked by default (docs/features/competitions-management/
        // README.md "Moving an event's date"); read before any message clears the entity manager
        $moveRoundsOffered = $this->eventDateShift->roundsCanMove($competition);
        // … else why they stay - said once the start date changes
        $roundsStay = $moveRoundsOffered ? null : $this->eventDateShift->whyRoundsStay($competition);
        $formData->moveRoundsWithDate = $moveRoundsOffered;
        $originalDateFrom = $competition->dateFrom;
        // The end date follows a new start in the form while it is untouched (date_move_rounds_controller.js)
        $originalDateTo = $competition->dateTo;
        // "Change the day in its name too" - only a date of a series whose name ends with exactly the day we wrote there
        $originalName = $competition->name;
        $dayLocale = $seriesId !== null && $originalDateFrom !== null ? $this->dayInName->localeOf($originalName, $originalDateFrom) : null;
        $roundIds = array_map(
            static fn (CompetitionRound $round): string => $round->id->toString(),
            $moveRoundsOffered ? $this->competitionRoundRepository->ofCompetition($competition) : [],
        );

        // The logo it shows without its own - its series' or its organization's (EventLogo); with its own, "Use … instead"
        $inheritedLogo = $this->eventLogoInheritance->ofCompetition($competition);

        $form = $this->createForm(CompetitionFormType::class, $formData, [
            'remove_logo_field' => $competition->logo !== null && $inheritedLogo !== null,
            'move_rounds_field' => $moveRoundsOffered,
            'rename_with_date_field' => $dayLocale !== null,
            'url_field' => true,
            'organization_choices' => $organizationChoices !== [] ? $organizationChoices : null,
        ]);
        // A logo chosen for a refused submit (e.g. a taken URL) comes back (FormPhotoStash)
        $restoredPhotos = $playerId !== null ? $this->formPhotoStash->restore($request, $form, $playerId) : [];
        $form->handleRequest($request);
        $this->formPhotoStash->reportLost($form, $restoredPhotos);

        // Before isValid(): an address that cannot be used is said together with everything else that is wrong
        $slug = $form->isSubmitted() ? $this->urlField->competitionSlug($form->get('slug'), $competition->slug, $seriesId, $competitionId) : null;

        if ($form->isSubmitted() && $form->isValid()) {
            $data = $form->getData();

            // A name the organiser typed wins; the address stays as it is either way
            $renamed = $dayLocale !== null && $data->dateFrom !== null
                && $data->name === $originalName
                && $form->get('renameWithDate')->getData() === true
                && $data->dateFrom->format('Y-m-d') !== $originalDateFrom->format('Y-m-d')
                ? $this->dayInName->moved($originalName, $originalDateFrom, $data->dateFrom)
                : null;

            // Into an organization the player is no longer on the team of (left it since the form was opened): refused
            // before anything is saved
            if (
                $form->has('organizationId')
                && $data->organizationId !== null
                && $data->organizationId !== $currentOrganizationId
                && $this->isGranted(OrganizationEditVoter::ORGANIZATION_EDIT, $data->organizationId) === false
            ) {
                $form->get('organizationId')->addError(new FormError($this->translator->trans('organizer_tools.form.organization_not_managed')));
            }

            // The URL field holds an error when the typed URL cannot be used
            if ($form->get('slug')->getErrors()->count() === 0 && ($form->has('organizationId') === false || $form->get('organizationId')->getErrors()->count() === 0)) {
                try {
                    $this->messageBus->dispatch(new EditCompetition(
                        competitionId: $competitionId,
                        name: $renamed ?? $data->name ?? '',
                        shortcut: $data->shortcut,
                        description: $data->description,
                        link: $data->link,
                        registrationLink: $data->registrationLink,
                        resultsLink: $data->resultsLink,
                        location: $data->isOnline === true ? null : $data->location,
                        locationCountryCode: $data->locationCountryCode,
                        // An online event keeps its dates too - an edition of an online series always is one
                        dateFrom: $data->dateFrom,
                        dateTo: $data->dateTo,
                        isOnline: $data->isOnline === true,
                        logo: $data->logo,
                        maintainerIds: $data->maintainers,
                        eligibility: $data->eligibility,
                        eventTypes: EventTypes::of($data->eventTypes),
                        slug: $slug,
                        moveRoundsWithDate: $moveRoundsOffered && $data->moveRoundsWithDate,
                        removeLogo: $form->has('removeLogo') && $data->removeLogo,
                    ));

                    // The event's displays show the rounds' starts (competition toolkit D5) - told after the commit
                    $roundsMoved = $moveRoundsOffered && $data->moveRoundsWithDate && $data->dateFrom !== null && $originalDateFrom !== null
                        && $data->dateFrom->format('Y-m-d') !== $originalDateFrom->format('Y-m-d');

                    if ($moveRoundsOffered && $data->moveRoundsWithDate && $data->dateFrom?->format('Y-m-d') !== $originalDateFrom?->format('Y-m-d')) {
                        foreach ($roundIds as $roundId) {
                            $this->displayLiveUpdates->roundChanged($roundId);
                        }
                    }

                    if ($playerId !== null) {
                        $this->formPhotoStash->forget($restoredPhotos, $playerId);
                    }

                    // Into another organization or out of one - the select offers only the player's organizations
                    if ($form->has('organizationId') && $playerId !== null && $data->organizationId !== $currentOrganizationId) {
                        $this->messageBus->dispatch(new AssignEventToOrganization(
                            kind: OrganizationItemKind::Competition,
                            itemId: $competitionId,
                            organizationId: $data->organizationId,
                            actingPlayerId: $playerId,
                        ));
                    }

                    $this->addFlash('success', $this->translator->trans('competition.flash.updated') . ($roundsMoved ? ' ' . $this->translator->trans('event_manage.details.rounds_moved', [
                        '%count%' => count($roundIds),
                        '%date%' => $this->eventsPageDates->format($data->dateFrom, 'MMMMd'),
                    ]) : '') . ($renamed !== null ? ' ' . $this->translator->trans('event_manage.details.renamed', ['%name%' => $renamed]) : ''));

                    // A date of a series: back to where it was opened, else it stays on its form as any event
                    if ($seriesId !== null) {
                        // The page it was opened from may be the edition's own - gone with a changed address (null = unchanged)
                        $return = $slug === null ? ReturnUrl::tryFrom($request->query->getString('return')) : null;

                        if ($return !== null) {
                            return $this->redirect($return->path);
                        }
                    }

                    return $this->redirectToRoute('edit_competition', ['competitionId' => $competitionId]);
                } catch (CompetitionSlugTaken) {
                    // Taken by another save since the check above
                    $this->urlField->markTaken($form->get('slug'));
                } catch (OnlineTimingInUse | WholeTeamsRegistered $inUse) {
                    // A round uses online timing - the event stays online (docs/features/online-competitions/)
                    $field = $form->has('isOnline') ? $form->get('isOnline') : $form;
                    $field->addError(new FormError($this->translator->trans($inUse->translationKey(), $inUse->translationParameters())));
                } catch (OrganizationNotManaged) {
                    // Left the organization's team in the very moment of the save - the other changes are saved
                    $form->get('organizationId')->addError(new FormError($this->translator->trans('organizer_tools.form.organization_not_managed')));
                }
            }
        }

        if ($seriesId === null) {
            $slugPrefix = $this->urlField->prefix('event_detail', 'slug');
        } elseif ($seriesSlug !== null) {
            $slugPrefix = $this->urlField->prefix('edition_detail', 'editionSlug', ['seriesSlug' => $seriesSlug]);
        } else {
            $slugPrefix = null;
        }

        return $this->render('edit_competition.html.twig', [
            'form' => $form,
            'kept_photos' => $playerId !== null ? $this->formPhotoStash->keep($form, $restoredPhotos, $playerId) : [],
            'competition' => $competitionEvent,
            'slug_prefix' => $slugPrefix,
            'series_organization' => $seriesOrganizationRef,
            'inherited_logo' => $inheritedLogo,
            'original_date_from' => $originalDateFrom,
            'original_date_to' => $originalDateTo,
            'rounds_stay' => $roundsStay,
            'day_in_name' => $dayLocale !== null ? [
                'name' => $originalName,
                'base' => $this->dayInName->base($originalName, $originalDateFrom, $dayLocale),
                'locale' => str_replace('_', '-', EventsPageDates::dateLocale($dayLocale)),
            ] : null,
        ]);
    }
}
