<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\EventWizard;

use DateTimeImmutable;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Controller\FirstTry\FirstTryConflictsController;
use SpeedPuzzling\Web\Entity\Competition;
use SpeedPuzzling\Web\Entity\CompetitionRound;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use SpeedPuzzling\Web\Exceptions\CompetitionNotFound;
use SpeedPuzzling\Web\Exceptions\InvalidLocalTime;
use SpeedPuzzling\Web\Exceptions\OnlineTimingInUse;
use SpeedPuzzling\Web\Exceptions\OrganizationNotManaged;
use SpeedPuzzling\Web\Exceptions\SecretPuzzlesWouldBeRevealed;
use SpeedPuzzling\Web\Exceptions\WholeTeamsRegistered;
use SpeedPuzzling\Web\FormData\CompetitionFormData;
use SpeedPuzzling\Web\FormType\EventWizardBasicsFormType;
use SpeedPuzzling\Web\Message\AddCompetition;
use SpeedPuzzling\Web\Message\AddCompetitionRound;
use SpeedPuzzling\Web\Message\AssignEventToOrganization;
use SpeedPuzzling\Web\Message\EditCompetition;
use SpeedPuzzling\Web\Message\EditCompetitionRound;
use SpeedPuzzling\Web\Message\SaveEventWizardBasics;
use SpeedPuzzling\Web\Message\StartEventWizardDraft;
use SpeedPuzzling\Web\Query\GetEventWizardState;
use SpeedPuzzling\Web\Query\GetManagedSeries;
use SpeedPuzzling\Web\Repository\CompetitionRepository;
use SpeedPuzzling\Web\Repository\CompetitionRoundRepository;
use SpeedPuzzling\Web\Repository\OrganizationRepository;
use SpeedPuzzling\Web\Results\EventWizardProgress;
use SpeedPuzzling\Web\Results\OrganizationChoice;
use SpeedPuzzling\Web\Security\AdminAccessVoter;
use SpeedPuzzling\Web\Security\OrganizationEditVoter;
use SpeedPuzzling\Web\Services\CompetitionDetailUrl;
use SpeedPuzzling\Web\Services\EventLogos\EventLogoInheritance;
use SpeedPuzzling\Web\Services\EventRoundsSpan;
use SpeedPuzzling\Web\Services\EventWizard\EventWizardAccess;
use SpeedPuzzling\Web\Services\EventWizard\EventWizardDefaults;
use SpeedPuzzling\Web\Services\EventWizard\EventWizardRefusal;
use SpeedPuzzling\Web\Services\EventWizard\EventWizardSteps;
use SpeedPuzzling\Web\Services\EventWizard\ReviewReturn;
use SpeedPuzzling\Web\Services\EventWizard\WizardAnswers;
use SpeedPuzzling\Web\Services\Leagues\LeagueWizardTimezones;
use SpeedPuzzling\Web\Services\Organizations\OrganizationSelectChoices;
use SpeedPuzzling\Web\Services\PhotoStash\FormPhotoStash;
use SpeedPuzzling\Web\Value\CountryCode;
use SpeedPuzzling\Web\Value\EventType;
use SpeedPuzzling\Web\Value\EventTypes;
use SpeedPuzzling\Web\Value\EventWizard\EventWizardPath;
use SpeedPuzzling\Web\Value\EventWizard\EventWizardStep;
use SpeedPuzzling\Web\Value\EventWizard\EventWizardStructureTemplate;
use SpeedPuzzling\Web\Value\GeneratedRoundName;
use SpeedPuzzling\Web\Value\OrganizationItemKind;
use SpeedPuzzling\Web\Value\RoundCategory;
use SpeedPuzzling\Web\Value\RoundPuzzleReveal;
use SpeedPuzzling\Web\Value\RoundTimezone;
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
 * The event creation wizard's "Basics" (W-creation-wizard-research.md §3.3): name, in person / online, place and
 * country, date, start time, "it lasts more days"; the rest under "More details".
 *
 * - New event (`event_wizard_basics`): the first save creates the draft and, on the one-round path, its single round
 *   (StartEventWizardDraft) - start = the date + start time in the zone of the event's country (RoundTimezone; a country
 *   with several clocks - US, Canada, Australia… - asks it, "Time zone", EventWizardBasicsFormType), name =
 *   its category, the default time limit, reveal delay and an automatic colour (EventWizardDefaults).
 * - A draft again (`event_wizard_basics_edit`): EditCompetition, and the single round's start follows the date and the
 *   time (SaveEventWizardBasics) - a draft without a round gets it now. Only for a draft on a path with wizard steps -
 *   a published event (or an edition, or several rounds until W3/W5) goes to its edit page.
 *
 * - Several rounds (W5, saveWithoutRound()): the draft only - no round and no start time (every round's start is typed
 *   on the Structure step).
 * - The calendar path ("Something else", saveWithoutRound()): the draft only, no start time; "What kind of event" asked
 *   up front and required (never "Competition"), an online one may stay undated - then Review.
 *
 * A full-page form: a saved step answers 303 (to the next step, or the draft's page for "Finish later"), a refused one
 * 422.
 */
#[IsGranted('IS_AUTHENTICATED_REMEMBERED')]
final class EventWizardBasicsController extends AbstractController
{
    // WizardAnswers: the series the draft becomes a date of, '' = an event on its own
    public const string PART_OF_SERIES = 'part_of_series';

    public function __construct(
        private readonly EventWizardAccess $access,
        private readonly EventWizardSteps $eventWizardSteps,
        private readonly MessageBusInterface $messageBus,
        private readonly TranslatorInterface $translator,
        private readonly FormPhotoStash $formPhotoStash,
        private readonly OrganizationSelectChoices $organizationSelectChoices,
        private readonly OrganizationRepository $organizationRepository,
        private readonly CompetitionRepository $competitionRepository,
        private readonly CompetitionRoundRepository $competitionRoundRepository,
        private readonly CompetitionDetailUrl $competitionDetailUrl,
        private readonly EventWizardDefaults $defaults,
        private readonly GetEventWizardState $getEventWizardState,
        private readonly GetManagedSeries $getManagedSeries,
        private readonly WizardAnswers $wizardAnswers,
        private readonly EventLogoInheritance $eventLogoInheritance,
        private readonly EventRoundsSpan $eventRoundsSpan,
    ) {
    }

    #[Route(
        path: '/{_locale}/new-event/basics',
        name: 'event_wizard_basics',
        requirements: ['_locale' => 'en|cs|es|ja|fr|de'],
        methods: ['GET', 'POST'],
    )]
    #[Route(
        path: '/{_locale}/new-event/{competitionId}/basics',
        name: 'event_wizard_basics_edit',
        requirements: ['_locale' => 'en|cs|es|ja|fr|de', 'competitionId' => FirstTryConflictsController::ID_REQUIREMENT],
        methods: ['GET', 'POST'],
    )]
    public function __invoke(Request $request, null|string $competitionId = null): Response
    {
        $player = $this->access->player();
        $action = $request->getRequestUri();
        $addressId = $competitionId === null ? EventWizardEntryController::draftIdOf($request) : null;

        // The way back to the page that started an event (the browser's Back, the arrow of the apps): what was saved, on
        // the draft's own address from here on - never an empty page that would start a second one
        if ($addressId !== null && $request->isMethod('GET') && $this->isAddedBy($addressId, $player->playerId)) {
            $competitionId = $addressId;
            $action = $this->generateUrl('event_wizard_basics_edit', array_filter([
                'competitionId' => $competitionId,
                'structure' => EventWizardStructureTemplate::tryFrom($request->query->getString('structure'))?->value,
            ]));
        }

        if ($competitionId !== null) {
            $progress = $this->access->draft($competitionId, EventWizardStep::Basics);

            if ($progress === null) {
                return $this->redirectToRoute('manage_competition', ['competitionId' => $competitionId]);
            }

            $competition = $this->competitionRepository->get($competitionId);
            $round = $progress->state?->singleRoundId !== null ? $this->competitionRoundRepository->get($progress->state->singleRoundId) : null;
            $formData = CompetitionFormData::fromCompetition($competition, $this->eventRoundsSpan->daysOf($competition));
            $organizationChoices = $this->organizationChoices($player->playerId, $formData->organizationId);
            $organizationName = null;
        } else {
            $path = EventWizardPath::tryFrom($request->query->getString('path')) ?? EventWizardPath::OneRound;
            $progress = $this->eventWizardSteps->forNewEvent($path);

            if ($progress->has(EventWizardStep::Basics) === false) {
                return $this->redirectToRoute('event_wizard');
            }

            $competition = null;
            $round = null;
            $organizationChoices = $this->organizationChoices($player->playerId);
            $formData = new CompetitionFormData();
            $formData->isOnline = false;
            $formData->organizationId = OrganizationSelectChoices::pick($organizationChoices, $request->query->getString('organization'));
            $organizationName = self::organizationName($organizationChoices, $formData->organizationId);
            // The organization's country, else the player's
            $organizationCountry = $formData->organizationId !== null ? $this->organizationRepository->get($formData->organizationId)->countryCode : null;
            $formData->locationCountryCode = CountryCode::fromCode($organizationCountry)->name ?? CountryCode::fromCode($player->country)?->name;

            // Named by the address (the organization's own "Add event"): said, not asked
            if ($organizationName !== null) {
                $organizationChoices = [];
            }

            // "A competition" was the answer already
            if ($progress->path !== EventWizardPath::Calendar) {
                $formData->eventTypes = [EventType::Competition];
            }
        }

        $currentOrganizationId = $formData->organizationId;

        // Several rounds (W5): no round is created here and no start time asked - the organiser types every round's start
        // on the Structure step; once the rounds exist a new date moves them along. The calendar path has no round at all
        $calendar = $progress->path === EventWizardPath::Calendar;
        $withoutRound = $progress->path === EventWizardPath::SeveralRounds || $calendar;

        $formOptions = [
            'action' => $action,
            'start_time' => $withoutRound === false,
            'calendar' => $calendar,
            'country' => $formData->locationCountryCode,
            'organization_choices' => $organizationChoices !== [] ? $organizationChoices : null,
            'series_choices' => $this->getManagedSeries->forPlayer($player->playerId, $currentOrganizationId),
        ];
        $form = $this->createForm(EventWizardBasicsFormType::class, $formData, $formOptions);

        // The time zone list is built for the country sent - it may have changed on the page (read through the form:
        // the field's values are not the codes)
        $sent = $request->isMethod('POST') ? $request->request->all()[$form->getName()] ?? null : null;
        $sentCountry = is_array($sent) && $form->has('timezone') ? EventWizardBasicsFormType::sentCountry($form->get('locationCountryCode'), $sent['locationCountryCode'] ?? null) : null;

        if ($sentCountry !== null && $sentCountry !== $formData->locationCountryCode) {
            $form = $this->createForm(EventWizardBasicsFormType::class, $formData, [...$formOptions, 'country' => $sentCountry]);
        }

        // A new event's id travels with the page (kept on a refused submit): a second submit of it creates nothing twice.
        // It is the address's own one (EventWizardEntryController), so the way back finds what was saved
        if ($competition === null) {
            $form->get('draftId')->setData($addressId ?? Uuid::uuid7()->toString());
        }

        if ($competition !== null && $form->has('partOfSeries')) {
            $form->get('partOfSeries')->setData($this->wizardAnswers->of($competition->id->toString(), self::PART_OF_SERIES));
        }

        // Only the day is known (CompetitionRound::$startTimeKnown): the time is asked, never noon offered as if it was typed
        if ($round !== null && $round->startTimeKnown) {
            $form->get('startTime')->setData(RoundTimezone::toLocal($round->startsAt, $round->displayTimezone())->format('H:i'));
        }

        // The zone: the round's, when it is one of the country's - else the country's default
        if ($form->has('timezone')) {
            $roundZone = $round?->displayTimezone();
            $form->get('timezone')->setData($roundZone !== null && in_array($roundZone, LeagueWizardTimezones::ofCountry($formData->locationCountryCode), true)
                ? $roundZone
                : LeagueWizardTimezones::defaultOf($formData->locationCountryCode));
        }
        $form->get('multiDay')->setData($formData->dateFrom !== null && $formData->dateTo !== null && $formData->dateFrom->format('Y-m-d') !== $formData->dateTo->format('Y-m-d'));

        // A logo chosen for a refused submit comes back (FormPhotoStash)
        $restoredPhotos = $this->formPhotoStash->restore($request, $form, $player->playerId);
        $form->handleRequest($request);
        $this->formPhotoStash->reportLost($form, $restoredPhotos);

        // Off the organization's team since the page was opened - its choices came with the team
        if (
            $form->isSubmitted() && $form->has('organizationId') && $competition !== null
            && $formData->organizationId !== null && $formData->organizationId !== $currentOrganizationId
            && $this->isGranted(OrganizationEditVoter::ORGANIZATION_EDIT, $formData->organizationId) === false
        ) {
            $form->get('organizationId')->addError(new FormError($this->translator->trans('organizer_tools.form.organization_not_managed')));
        }

        $newId = null;

        if ($form->isSubmitted() && $form->isValid() && $competition === null) {
            $draftId = $form->get('draftId')->getData();
            $newId = is_string($draftId) && Uuid::isValid($draftId) ? strtolower($draftId) : Uuid::uuid7()->toString();
            $existing = $this->existingDraft($newId, $player->playerId, $form->getData());

            // An id taken by anything but this very draft (never by chance - a uuid7): a fresh one
            if ($existing === false) {
                $newId = Uuid::uuid7()->toString();
            }

            // The page was sent before (a double click, a resend, an old copy the browser kept): no second draft, and what
            // is written on it now is saved into the first one, as on the draft's own address
            if ($existing === true) {
                $competition = $this->competitionRepository->get($newId);
                $roundId = $this->getEventWizardState->of($newId)->singleRoundId;
                $round = $roundId !== null ? $this->competitionRoundRepository->get($roundId) : null;
                $currentOrganizationId = $competition->organization?->id->toString();
            }
        }

        if ($form->isSubmitted() && $form->isValid() && $withoutRound) {
            return $this->saveWithoutRound($request, $form, $progress, $competition, $newId, $player->playerId, $restoredPhotos, $organizationName, $currentOrganizationId);
        }

        if ($form->isSubmitted() && $form->isValid()) {
            $data = $form->getData();
            $typedStartTime = $form->get('startTime')->getData();
            $startTime = is_string($typedStartTime) ? EventWizardBasicsFormType::startTime($typedStartTime) : null;
            assert($data->dateFrom !== null && $startTime !== null);
            $countryCode = $data->locationCountryCode;

            $timezone = self::startZone($form, $countryCode, $round, $competition);

            try {
                $startsAt = RoundTimezone::toInstant($data->dateFrom->format('Y-m-d') . ' ' . $startTime, $timezone);
            } catch (InvalidLocalTime) {
                // A time skipped or repeated by a daylight-saving change - say so instead of guessing
                $form->get('startTime')->addError(new FormError($this->translator->trans('competition.round.form.invalid_local_time')));

                return $this->page($form, $progress, $restoredPhotos, $player->playerId, $organizationName, $competition?->logo, $round, $competition);
            }

            try {
                if ($competition === null) {
                    assert($newId !== null);
                    $this->messageBus->dispatch(new StartEventWizardDraft(
                        competition: $this->addCompetition($newId, $player->playerId, $data),
                        round: $this->newRound($newId, $startsAt, $timezone),
                    ));

                    $competitionId = $newId;
                } else {
                    $competitionId = $competition->id->toString();
                    // The round moves only when its day, time or zone changed - a round moved on the rounds page stays
                    // where it is when the other fields are saved
                    $roundMoved = $round !== null && (
                        $competition->dateFrom?->format('Y-m-d') !== $data->dateFrom->format('Y-m-d')
                        || $round->startTimeKnown === false
                        || RoundTimezone::toLocal($round->startsAt, $round->displayTimezone())->format('H:i') !== $startTime
                        || $timezone !== $round->displayTimezone()
                    );

                    $this->messageBus->dispatch(new SaveEventWizardBasics(
                        competitionId: $competitionId,
                        competition: $this->editCompetition($competition, $data),
                        roundEdit: $roundMoved ? self::roundStart($round, $competitionId, $startsAt, $timezone) : null,
                        newRound: $round === null ? $this->newRound($competitionId, $startsAt, $timezone) : null,
                        organization: self::assignOrganization($competitionId, $data, $currentOrganizationId, $player->playerId),
                    ));
                }
            } catch (HandlerFailedException | SecretPuzzlesWouldBeRevealed | OnlineTimingInUse | OrganizationNotManaged | WholeTeamsRegistered $failure) {
                // Two submits of the same new page at once: the second one's insert met the first one's draft
                if ($competition === null && EventWizardRefusal::find($failure, UniqueConstraintViolationException::class) !== null) {
                    $draftId = $form->get('draftId')->getData();

                    if (is_string($draftId) && $this->existingDraft(strtolower($draftId), $player->playerId) === true) {
                        $next = $progress->next(EventWizardStep::Basics) ?? EventWizardStep::Review;

                        return $this->redirectToRoute($next->route(), ['competitionId' => strtolower($draftId)], Response::HTTP_SEE_OTHER);
                    }
                }

                if ($this->explain($failure, $form) === false) {
                    throw $failure;
                }

                return $this->page($form, $progress, $restoredPhotos, $player->playerId, $organizationName, $competition?->logo, $round, $competition);
            }

            $this->formPhotoStash->forget($restoredPhotos, $player->playerId);
            $this->rememberSeries($request, $form, $competitionId);

            if (self::clicked($form, 'later')) {
                $this->addFlash('success', $this->translator->trans('event_wizard.flash.saved_for_later'));

                return $this->redirect($this->competitionDetailUrl->of($competitionId), Response::HTTP_SEE_OTHER);
            }

            $next = ReviewReturn::isAsked($request) ? EventWizardStep::Review : $progress->next(EventWizardStep::Basics) ?? EventWizardStep::Review;

            return $this->redirectToRoute($next->route(), ['competitionId' => $competitionId], Response::HTTP_SEE_OTHER);
        }

        return $this->page($form, $progress, $restoredPhotos, $player->playerId, $organizationName, $competition?->logo, $round, $competition);
    }

    /**
     * Several rounds (W5) and the calendar path: the draft alone (AddCompetition) - several rounds' rounds and their
     * starts come from the Structure step. Saved again, the event's details change and, once it has rounds, a new first
     * day moves them along (EditCompetition `moveRoundsWithDate` - only while none has begun, EventDateShift).
     *
     * The next step is the saved draft's (nextAfterBasics()): event types without "Competition" on a several-rounds
     * draft that has no round yet put it on the calendar path.
     *
     * @param FormInterface<CompetitionFormData> $form
     * @param null|string $newId the id a new event gets, null for a draft on its own address
     * @param array<string, null|string> $restoredPhotos
     */
    private function saveWithoutRound(Request $request, FormInterface $form, EventWizardProgress $progress, null|Competition $competition, null|string $newId, string $playerId, array $restoredPhotos, null|string $organizationName, null|string $currentOrganizationId): Response
    {
        $data = $form->getData();
        $competitionId = $competition?->id->toString() ?? $newId ?? Uuid::uuid7()->toString();

        try {
            if ($competition === null) {
                $this->messageBus->dispatch($this->addCompetition($competitionId, $playerId, $data));
            } else {
                $this->messageBus->dispatch(new SaveEventWizardBasics(
                    competitionId: $competitionId,
                    competition: $this->editCompetition($competition, $data, moveRoundsWithDate: ($progress->state->roundsCount ?? 0) > 0),
                    organization: self::assignOrganization($competitionId, $data, $currentOrganizationId, $playerId),
                ));
            }
        } catch (HandlerFailedException | SecretPuzzlesWouldBeRevealed | OnlineTimingInUse | OrganizationNotManaged | WholeTeamsRegistered $failure) {
            // Two submits of the same new page at once: the second one's insert met the first one's draft
            if ($competition === null && EventWizardRefusal::find($failure, UniqueConstraintViolationException::class) !== null && $this->existingDraft($competitionId, $playerId) === true) {
                return $this->nextAfterBasics($request, $competitionId, $progress);
            }

            if ($this->explain($failure, $form) === false) {
                throw $failure;
            }

            return $this->page($form, $progress, $restoredPhotos, $playerId, $organizationName, $competition?->logo);
        }

        $this->formPhotoStash->forget($restoredPhotos, $playerId);
        $this->rememberSeries($request, $form, $competitionId);

        if (self::clicked($form, 'later')) {
            $this->addFlash('success', $this->translator->trans('event_wizard.flash.saved_for_later'));

            return $this->redirect($this->competitionDetailUrl->of($competitionId), Response::HTTP_SEE_OTHER);
        }

        return $this->nextAfterBasics($request, $competitionId, $progress);
    }

    /**
     * The step after Basics of a draft saved without a round, on the path its saved data gives it: Structure (with the
     * entry screen's template while it has no round) or the calendar path's Review.
     */
    private function nextAfterBasics(Request $request, string $competitionId, EventWizardProgress $previous): Response
    {
        $state = $this->getEventWizardState->of($competitionId);
        $next = ReviewReturn::isAsked($request) ? EventWizardStep::Review : $this->eventWizardSteps->of($state)->next(EventWizardStep::Basics) ?? EventWizardStep::Review;

        return $this->redirectToRoute($next->route(), array_filter([
            'competitionId' => $competitionId,
            'structure' => $next === EventWizardStep::Structure && $state->roundsCount === 0 && $previous->path === EventWizardPath::SeveralRounds
                ? EventWizardStructureTemplate::tryFrom($request->query->getString('structure'))?->value
                : null,
        ]), Response::HTTP_SEE_OTHER);
    }

    /**
     * @param FormInterface<CompetitionFormData> $form
     * @param array<string, null|string> $restoredPhotos
     */
    private function page(FormInterface $form, EventWizardProgress $progress, array $restoredPhotos, string $playerId, null|string $organizationName, null|string $currentLogo, null|CompetitionRound $round = null, null|Competition $competition = null): Response
    {
        $countryCode = $form->getData()->locationCountryCode;
        // The logo it shows without its own (EventLogo): the draft's series' or organization's, or - a new event under the
        // organization the address names - that organization's; a select that may still change says nothing
        $organizationId = $form->getData()->organizationId;
        $inheritedLogo = match (true) {
            $competition !== null => $this->eventLogoInheritance->ofCompetition($competition),
            $organizationName !== null && $organizationId !== null => $this->eventLogoInheritance->ofOrganization($this->organizationRepository->get($organizationId)),
            default => null,
        };

        return $this->render('event_wizard/basics.html.twig', [
            'form' => $form,
            'progress' => $progress,
            'step' => EventWizardStep::Basics,
            'organization_name' => $organizationName,
            'current_logo' => $currentLogo,
            'inherited_logo' => $inheritedLogo,
            'kept_photos' => $this->formPhotoStash->keep($form, $restoredPhotos, $playerId),
            // The zone the start time is saved in, named under it (templates/competition/_start_time_hint.html.twig)
            'start_zone' => $form->has('startTime') ? self::startZone($form, $countryCode, $round, $competition) : null,
            'start_zone_assumed' => RoundTimezone::isAssumed(null, $countryCode),
        ]);
    }

    /**
     * The zone the single round's start is typed in: in a country with several clocks the zone the organiser chose (one
     * of its own), else the country's - unless the organiser chose another on the round's own page and the country
     * stays the same; no country = RoundTimezone::FALLBACK
     *
     * @param FormInterface<CompetitionFormData> $form
     */
    private static function startZone(FormInterface $form, null|string $countryCode, null|CompetitionRound $round, null|Competition $competition): string
    {
        $chosenZone = $form->has('timezone') ? $form->get('timezone')->getData() : null;

        if (LeagueWizardTimezones::hasSeveralClocks($countryCode) && is_string($chosenZone) && in_array($chosenZone, LeagueWizardTimezones::ofCountry($countryCode), true)) {
            return $chosenZone;
        }

        // Kept only while the country stays: a zone chosen in the US does not start an event moved to Britain
        if ($round !== null && $round->timezone !== null && $countryCode === $competition?->locationCountryCode && $round->timezone !== RoundTimezone::resolve(null, $countryCode)) {
            return $round->timezone;
        }

        return RoundTimezone::resolve(null, $countryCode);
    }

    /**
     * @return list<OrganizationChoice>
     */
    private function organizationChoices(string $playerId, null|string $currentOrganizationId = null): array
    {
        return $this->organizationSelectChoices->forPlayer($playerId, $this->isGranted(AdminAccessVoter::ADMIN_ACCESS), $currentOrganizationId);
    }

    private static function assignOrganization(string $competitionId, CompetitionFormData $data, null|string $currentOrganizationId, string $playerId): null|AssignEventToOrganization
    {
        return $data->organizationId === $currentOrganizationId
            ? null
            : new AssignEventToOrganization(OrganizationItemKind::Competition, $competitionId, $data->organizationId, $playerId);
    }

    /**
     * "Part of one of your series?" - used by Review's two buttons. A page opened before it was asked here says nothing:
     * Review asks.
     *
     * @param FormInterface<CompetitionFormData> $form
     */
    private function rememberSeries(Request $request, FormInterface $form, string $competitionId): void
    {
        $sent = $request->request->all()[$form->getName()] ?? null;

        if ($form->has('partOfSeries') && is_array($sent) && array_key_exists('partOfSeries', $sent)) {
            $seriesId = $form->get('partOfSeries')->getData();
            $this->wizardAnswers->remember($competitionId, self::PART_OF_SERIES, is_string($seriesId) ? $seriesId : '');
        }
    }

    private function addCompetition(string $competitionId, string $playerId, CompetitionFormData $data): AddCompetition
    {
        return new AddCompetition(
            competitionId: Uuid::fromString($competitionId),
            playerId: $playerId,
            name: $data->name ?? '',
            shortcut: $data->shortcut,
            description: $data->description,
            link: $data->link,
            registrationLink: null,
            resultsLink: null,
            location: $data->isOnline === true ? null : $data->location,
            locationCountryCode: $data->locationCountryCode,
            dateFrom: $data->dateFrom,
            dateTo: $data->dateTo,
            isOnline: $data->isOnline === true,
            logo: $data->logo,
            maintainerIds: $data->maintainers,
            // A draft e-mails nobody - the admins hear of it when it is published (PublishCompetition)
            notifyAdmin: $this->isGranted(AdminAccessVoter::ADMIN_ACCESS) === false,
            organizationId: $data->organizationId,
            eligibility: $data->eligibility,
            eventTypes: EventTypes::of($data->eventTypes),
            isDraft: true,
        );
    }

    private function editCompetition(Competition $competition, CompetitionFormData $data, bool $moveRoundsWithDate = false): EditCompetition
    {
        return new EditCompetition(
            competitionId: $competition->id->toString(),
            name: $data->name ?? '',
            shortcut: $data->shortcut,
            description: $data->description,
            link: $data->link,
            // Not on this step (Extras, W6) - kept as they are
            registrationLink: $competition->registrationLink,
            resultsLink: $competition->resultsLink,
            location: $data->isOnline === true ? null : $data->location,
            locationCountryCode: $data->locationCountryCode,
            dateFrom: $data->dateFrom,
            dateTo: $data->dateTo,
            isOnline: $data->isOnline === true,
            logo: $data->logo,
            maintainerIds: $data->maintainers,
            eligibility: $data->eligibility,
            eventTypes: EventTypes::of($data->eventTypes),
            moveRoundsWithDate: $moveRoundsWithDate,
        );
    }

    private function newRound(string $competitionId, DateTimeImmutable $startsAt, string $timezone): AddCompetitionRound
    {
        return new AddCompetitionRound(
            roundId: Uuid::uuid7(),
            competitionId: $competitionId,
            name: $this->defaults->roundName(RoundCategory::Solo),
            minutesLimit: EventWizardDefaults::MINUTES_LIMIT,
            startsAt: $startsAt,
            timezone: $timezone,
            // Automatic colour, text picked for contrast (RoundBadgeColor)
            badgeBackgroundColor: null,
            badgeTextColor: null,
            category: RoundCategory::Solo,
            revealDelayMinutes: RoundPuzzleReveal::DEFAULT_DELAY_MINUTES,
            generatedName: GeneratedRoundName::category(RoundCategory::Solo),
        );
    }

    /**
     * The single round's start and zone - everything else kept as the round has it under the handler's lock. A start
     * moving earlier with a secret puzzle is refused (SecretPuzzlesWouldBeRevealed, never revealed without a yes).
     */
    private static function roundStart(CompetitionRound $round, string $competitionId, DateTimeImmutable $startsAt, string $timezone): EditCompetitionRound
    {
        return new EditCompetitionRound(
            roundId: $round->id->toString(),
            competitionId: $competitionId,
            name: $round->name,
            minutesLimit: $round->minutesLimit ?? EventWizardDefaults::MINUTES_LIMIT,
            startsAt: $startsAt,
            timezone: $timezone,
            badgeBackgroundColor: $round->badgeBackgroundColor,
            badgeTextColor: $round->badgeTextColor,
            category: $round->category,
            resultsLink: $round->resultsLink,
            keepFields: ['name', 'minutesLimit', 'badgeBackgroundColor', 'badgeTextColor', 'category', 'resultsLink'],
        );
    }

    /**
     * Whether a new event's id is taken: null = free, true = the player's own draft (a second submit of the same page),
     * false = anything else. Read through DBAL: after a failed insert of the same id (two submits at once) the entity
     * manager is closed.
     */
    private function existingDraft(string $competitionId, string $playerId, null|CompetitionFormData $typed = null): null|bool
    {
        try {
            $state = $this->getEventWizardState->of($competitionId);
        } catch (CompetitionNotFound) {
            return null;
        }

        if ($state->isDraft === false || $state->addedByPlayerId !== strtolower($playerId)) {
            return false;
        }

        if ($typed === null) {
            return true;
        }

        // Another name or day is not the same page sent twice but a second event, typed in a second tab of the same link:
        // it gets a draft of its own, nothing typed is dropped
        $saved = $this->competitionRepository->get($competitionId);

        return $saved->name === ($typed->name ?? '') && $saved->dateFrom?->format('Y-m-d') === $typed->dateFrom?->format('Y-m-d');
    }

    private function isAddedBy(string $competitionId, string $playerId): bool
    {
        try {
            return $this->getEventWizardState->of($competitionId)->addedByPlayerId === strtolower($playerId);
        } catch (CompetitionNotFound) {
            return false;
        }
    }

    /**
     * A refusal the form can explain - false for anything else (it is thrown on).
     *
     * @param FormInterface<CompetitionFormData> $form
     */
    private function explain(\Throwable $failure, FormInterface $form): bool
    {
        $secrets = EventWizardRefusal::find($failure, SecretPuzzlesWouldBeRevealed::class);
        if ($secrets !== null) {
            $form->get('startTime')->addError(new FormError($this->translator->trans('event_wizard.basics.secret_would_be_revealed')));

            return true;
        }

        $online = EventWizardRefusal::find($failure, OnlineTimingInUse::class) ?? EventWizardRefusal::find($failure, WholeTeamsRegistered::class);
        if ($online !== null) {
            $form->get('isOnline')->addError(new FormError($this->translator->trans($online->translationKey(), $online->translationParameters())));

            return true;
        }

        if (EventWizardRefusal::find($failure, OrganizationNotManaged::class) !== null) {
            // Left the organization's team since the entry screen
            $form->addError(new FormError($this->translator->trans('organizer_tools.form.organization_not_managed')));

            return true;
        }

        return false;
    }

    /**
     * @param list<OrganizationChoice> $choices
     */
    private static function organizationName(array $choices, null|string $organizationId): null|string
    {
        foreach ($choices as $choice) {
            if ($choice->id === $organizationId) {
                return $choice->name;
            }
        }

        return null;
    }

    /**
     * @param FormInterface<CompetitionFormData> $form
     */
    private static function clicked(FormInterface $form, string $button): bool
    {
        if ($form->has($button) === false) {
            return false;
        }

        $field = $form->get($button);

        return $field instanceof ClickableInterface && $field->isClicked();
    }
}
