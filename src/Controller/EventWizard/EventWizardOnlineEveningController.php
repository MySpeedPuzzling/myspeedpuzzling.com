<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\EventWizard;

use DateTimeImmutable;
use Psr\Clock\ClockInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Exceptions\AutomaticRevealChangedMeanwhile;
use SpeedPuzzling\Web\Exceptions\EventWizardExtraRefused;
use SpeedPuzzling\Web\Exceptions\InvalidLocalTime;
use SpeedPuzzling\Web\Exceptions\OrganizationNotManaged;
use SpeedPuzzling\Web\Exceptions\PuzzleAlreadyInCompetitionRound;
use SpeedPuzzling\Web\Exceptions\PuzzleHiddenByHand;
use SpeedPuzzling\Web\Exceptions\PuzzleNameAlreadyPublic;
use SpeedPuzzling\Web\Exceptions\PuzzleNotFound;
use SpeedPuzzling\Web\FormData\OnlineEveningFormData;
use SpeedPuzzling\Web\FormData\OnlineEveningRoundFormData;
use SpeedPuzzling\Web\FormData\OnlineRoundSettingsFormData;
use SpeedPuzzling\Web\FormType\EventWizardBasicsFormType;
use SpeedPuzzling\Web\FormType\OnlineEveningFormType;
use SpeedPuzzling\Web\FormType\RoundPuzzleFormType;
use SpeedPuzzling\Web\Message\AddCompetition;
use SpeedPuzzling\Web\Message\AddCompetitionRound;
use SpeedPuzzling\Web\Message\AddPuzzleToCompetitionRound;
use SpeedPuzzling\Web\Message\ChangeRoundPuzzleReveal;
use SpeedPuzzling\Web\Message\EnableOnlineJoin;
use SpeedPuzzling\Web\Message\EnableOnlineRound;
use SpeedPuzzling\Web\Message\MoveEventToSeries;
use SpeedPuzzling\Web\Message\PublishCompetition;
use SpeedPuzzling\Web\Message\PublishEventIntoSeries;
use SpeedPuzzling\Web\Message\SaveEventWizardExtras;
use SpeedPuzzling\Web\Message\SetUpOnlineEvening;
use SpeedPuzzling\Web\Query\GetManagedSeries;
use SpeedPuzzling\Web\Query\GetOnlineEvenings;
use SpeedPuzzling\Web\Repository\CompetitionRepository;
use SpeedPuzzling\Web\Results\ManagedSeries;
use SpeedPuzzling\Web\Results\OnlineEveningOrganization;
use SpeedPuzzling\Web\Results\OnlineEveningPrefill;
use SpeedPuzzling\Web\Results\OnlineEveningSettings;
use SpeedPuzzling\Web\Security\AdminAccessVoter;
use SpeedPuzzling\Web\Security\CompetitionEditVoter;
use SpeedPuzzling\Web\Services\EventWizard\EventWizardAccess;
use SpeedPuzzling\Web\Services\EventWizard\EventWizardDefaults;
use SpeedPuzzling\Web\Services\EventWizard\EventWizardRefusal;
use SpeedPuzzling\Web\Services\EventWizard\GetReady\EventGetReadyChecklist;
use SpeedPuzzling\Web\Services\Leagues\LeagueWizardTimezones;
use SpeedPuzzling\Web\Services\LiveVideo\LiveVideoSettings;
use SpeedPuzzling\Web\Services\OnlineVenue\VenueDoor;
use SpeedPuzzling\Web\Services\Restructuring\MoveRefusalText;
use SpeedPuzzling\Web\Services\SecretPuzzleAccess;
use SpeedPuzzling\Web\Value\BrandCodeList;
use SpeedPuzzling\Web\Value\CountryCode;
use SpeedPuzzling\Web\Value\EanList;
use SpeedPuzzling\Web\Value\EventType;
use SpeedPuzzling\Web\Value\EventTypes;
use SpeedPuzzling\Web\Value\GeneratedRoundName;
use SpeedPuzzling\Web\Value\OnlineCameraMode;
use SpeedPuzzling\Web\Value\OnlineConfirmation;
use SpeedPuzzling\Web\Value\PuzzleHideMode;
use SpeedPuzzling\Web\Value\RoundCategory;
use SpeedPuzzling\Web\Value\RoundPuzzleReveal;
use SpeedPuzzling\Web\Value\RoundTimezone;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\Form\FormError;
use Symfony\Component\Form\FormFactoryInterface;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Symfony\Component\Messenger\Exception\HandlerFailedException;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Core\User\UserInterface;
use Symfony\Component\Security\Http\Attribute\CurrentUser;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * "An online evening" (creation-wizard.md "An online evening"): the whole online event of an organisation with an online
 * venue on one page - the name, the day, the rounds (who competes, start, limit, one puzzle each) and how people take
 * part. Everything else is set without asking, the way the venue's events are run: under the organisation, online, every
 * round with online timing and the venue's proposals (OnlineRoundSettingsFormData::proposed()), automatic results, each
 * puzzle secret until its round's stopwatch starts, no referees, the join link on (the venue's door decides who joins by
 * it), every round on its own (no standings, no qualification). From the second evening on the online settings are the
 * last online event's (GetOnlineEvenings::settingsOf(), OnlineSettingsLikeEvent) and the page says so.
 *
 * The rounds start as the organisation's latest online event's (GetOnlineEvenings::prefillOf()) - a club's evenings are
 * alike. Times are typed in the organisation's zone, asked only where its country keeps several clocks (or it has
 * none). One submit = one transaction (SetUpOnlineEvening); it ends where the wizard ends, on "All set". Publish (also
 * Enter) or Keep as draft, as Review: the draft is the wizard's state, and "Continue setting up" opens its Review.
 */
#[IsGranted('IS_AUTHENTICATED_REMEMBERED')]
final class EventWizardOnlineEveningController extends AbstractController
{
    public const string FORM = 'online_evening';

    public function __construct(
        private readonly EventWizardAccess $access,
        private readonly GetOnlineEvenings $getOnlineEvenings,
        private readonly GetManagedSeries $getManagedSeries,
        private readonly CompetitionRepository $competitionRepository,
        private readonly SecretPuzzleAccess $secretPuzzleAccess,
        private readonly MessageBusInterface $messageBus,
        private readonly TranslatorInterface $translator,
        private readonly EventWizardDefaults $defaults,
        private readonly LiveVideoSettings $liveVideoSettings,
        private readonly MoveRefusalText $moveRefusalText,
        private readonly RoundPuzzleFormType $roundPuzzleFormType,
        private readonly ClockInterface $clock,
        private readonly FormFactoryInterface $formFactory,
        private readonly VenueDoor $venueDoor,
    ) {
    }

    #[Route(
        path: '/{_locale}/new-event/online-evening',
        name: 'event_wizard_online_evening',
        requirements: ['_locale' => 'en|cs|es|ja|fr|de'],
        methods: ['GET', 'POST'],
    )]
    public function __invoke(Request $request, #[CurrentUser] UserInterface $user): Response
    {
        $player = $this->access->player();
        $organizations = $this->getOnlineEvenings->organizationsOf($player->playerId);
        $asked = $request->query->getString('organization');
        $organization = array_find($organizations, static fn (OnlineEveningOrganization $choice): bool => $choice->id === strtolower($asked))
            ?? (count($organizations) === 1 && $asked === '' ? $organizations[0] : null);

        // Not on the team of an organisation with a venue (any more): the wizard's other ways
        if ($organization === null) {
            return $this->redirectToRoute('event_wizard', array_filter(['organization' => Uuid::isValid($asked) ? $asked : null]));
        }

        $country = CountryCode::fromCode($organization->countryCode)?->name;
        $askZone = $country === null || LeagueWizardTimezones::hasSeveralClocks($country);
        $prefill = $this->getOnlineEvenings->prefillOf($organization->id);
        $like = $this->getOnlineEvenings->settingsOf($organization->id);
        $seriesChoices = array_values(array_filter(
            $this->getManagedSeries->forPlayer($player->playerId, $organization->id),
            static fn (ManagedSeries $series): bool => $series->organizationId === $organization->id && $series->isOnline,
        ));

        // The new event's id travels with the page: a second submit of it creates nothing twice. An id of an event that
        // exists is taken only as the player's own resend (they may edit it) - anybody else's event id is never the page's
        $sent = $request->request->all()[self::FORM] ?? null;
        $sentId = is_array($sent) && is_string($sent['draftId'] ?? null) && Uuid::isValid($sent['draftId']) ? strtolower($sent['draftId']) : null;

        if ($sentId !== null && $this->competitionRepository->has(Uuid::fromString($sentId))) {
            // The same page sent again (a double tap, a resend) after its first submit made the event: "All set", whatever
            // the page says now (its day may have passed meanwhile)
            if ($this->isGranted(CompetitionEditVoter::COMPETITION_EDIT, $sentId)) {
                return $this->redirectToRoute('event_wizard_done', ['competitionId' => $sentId], Response::HTTP_SEE_OTHER);
            }

            $sentId = null;
        }

        $competitionId = $sentId ?? Uuid::uuid7()->toString();

        // A page that sent no usable id (or somebody else's) goes on with the fresh one, also in its hidden field
        if (is_array($sent) && $sentId === null) {
            $sent['draftId'] = $competitionId;
            $request->request->set(self::FORM, $sent);
        }

        $form = $this->formFactory->createNamed(self::FORM, OnlineEveningFormType::class, self::startingData($competitionId, $prefill, $like, $country, $askZone), [
            'action' => $this->generateUrl('event_wizard_online_evening', ['organization' => $organization->id]),
            'competition_id' => $competitionId,
            'ask_timezone' => $askZone,
            'country' => $country,
            'series_choices' => $seriesChoices,
        ]);
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            $data = $form->getData();
            $zone = $askZone && is_string($data->timezone) && LeagueWizardTimezones::isZone($data->timezone)
                ? $data->timezone
                : RoundTimezone::resolve(null, $country);
            $starts = $this->starts($form, $data, $zone);

            if ($starts !== null && $form->getErrors(true)->count() === 0) {
                // Publish is the bar's first button (also Enter); Keep as draft keeps a wizard draft (its Review)
                $draft = $request->request->getString('action') === 'draft';

                // The same page sent again (a double tap, a resend) after its first submit made the event
                if ($this->competitionRepository->has(Uuid::fromString($competitionId))) {
                    return $this->isGranted(CompetitionEditVoter::COMPETITION_EDIT, $competitionId)
                        ? $this->redirectToRoute('event_wizard_done', ['competitionId' => $competitionId], Response::HTTP_SEE_OTHER)
                        : $this->redirectToRoute('event_wizard_online_evening', ['organization' => $organization->id], Response::HTTP_SEE_OTHER);
                }

                $series = $data->series !== null ? array_find($seriesChoices, static fn (ManagedSeries $choice): bool => $choice->id === $data->series) : null;

                try {
                    $this->messageBus->dispatch($this->message($competitionId, $organization, $country, $data, $starts, $zone, $series, $draft, $player->playerId, $user->getUserIdentifier(), $like?->competitionId));
                } catch (HandlerFailedException | HttpExceptionInterface $failure) {
                    if ($this->explain($failure, $form) === false) {
                        throw $failure;
                    }

                    return $this->page($form, $organization, $prefill, $like, $zone);
                }

                if ($draft === false) {
                    // The edit page opens its "Get ready" checklist with "Published - here's what's left" (as Review)
                    $this->addFlash(EventGetReadyChecklist::PUBLISHED_FLASH, '1');
                }

                return $this->redirectToRoute('event_wizard_done', ['competitionId' => $competitionId], Response::HTTP_SEE_OTHER);
            }
        }

        $zone = $askZone ? (is_string($form->getData()->timezone) && LeagueWizardTimezones::isZone($form->getData()->timezone) ? $form->getData()->timezone : RoundTimezone::FALLBACK) : RoundTimezone::resolve(null, $country);

        return $this->page($form, $organization, $prefill, $like, $zone);
    }

    /**
     * What the page opens with: the rounds of the organisation's latest online evening (else one solo round), its zone
     * when it is one of the country's, the camera as at its last event with online timing (else as the venue proposes)
     */
    private static function startingData(string $competitionId, null|OnlineEveningPrefill $prefill, null|OnlineEveningSettings $like, null|string $country, bool $askZone): OnlineEveningFormData
    {
        $data = new OnlineEveningFormData();
        $data->draftId = $competitionId;
        $data->cameraMode = $like->cameraMode ?? OnlineRoundSettingsFormData::proposed(true)->cameraMode ?? OnlineCameraMode::Required;

        if ($askZone) {
            $zones = LeagueWizardTimezones::ofCountry($country);
            $data->timezone = $prefill !== null && ($zones === [] || in_array($prefill->timezone, $zones, true))
                ? $prefill->timezone
                : LeagueWizardTimezones::defaultOf($country) ?? RoundTimezone::FALLBACK;
        }

        // The last evening's starts said in the zone this one uses: by the rows' order, the rounds after midnight come back
        // as the next day's (laterDays())
        $zone = $askZone ? (string) $data->timezone : RoundTimezone::resolve(null, $country);

        foreach (array_slice($prefill->rounds ?? [], 0, OnlineEveningFormData::MAX_ROUNDS) as $round) {
            $row = new OnlineEveningRoundFormData();
            $row->category = $round->category;
            $row->startTime = $round->startTimeIn($zone);
            $row->minutesLimit = $round->minutesLimit ?? EventWizardDefaults::MINUTES_LIMIT;
            $row->teamSize = $round->teamSize ?? EventWizardDefaults::TEAM_SIZE;
            $data->rounds[] = $row;
        }

        // No evening before: one solo round ("+ Add a round" adds more from the form's prototype)
        if ($data->rounds === []) {
            $data->rounds[] = new OnlineEveningRoundFormData();
        }

        return $data;
    }

    /**
     * Each round's start - the day + its time in the evening's zone; a time that is no time, that the clocks skip that
     * day or that has passed is the row's error; a day that has passed is the day's. Null when anything is wrong.
     *
     * @param FormInterface<OnlineEveningFormData> $form
     * @return null|array<int, DateTimeImmutable> per round row
     */
    private function starts(FormInterface $form, OnlineEveningFormData $data, string $zone): null|array
    {
        assert($data->day !== null);
        $day = $data->day->format('Y-m-d');
        $starts = [];

        if ($day < RoundTimezone::toLocal($this->clock->now(), $zone)->format('Y-m-d')) {
            $form->get('day')->addError(new FormError($this->translator->trans('event_wizard_evening.day_past')));
        }

        $laterDays = self::laterDays($data);

        foreach ($data->rounds as $index => $round) {
            $row = $form->get('rounds')->get((string) $index);

            // Another organiser's secret puzzle is not theirs to use (the picker never offers it) - said as any missing
            // puzzle, so the page tells nothing about it
            $puzzleId = $round->puzzle->catalogueId();
            if ($puzzleId !== null) {
                try {
                    $this->secretPuzzleAccess->assertVisible($puzzleId, alsoWhileImageHidden: true);
                } catch (PuzzleNotFound) {
                    $row->get('puzzle')->get('puzzle')->addError(new FormError($this->translator->trans('organizer_form.puzzle_required', [], 'validators')));
                }
            }

            $startTime = EventWizardBasicsFormType::startTime((string) $round->startTime);
            $field = $row->get('startTime');

            if ($startTime === null) {
                $field->addError(new FormError($this->translator->trans('organizer_form.start_time_invalid', [], 'validators')));

                continue;
            }

            try {
                // A round after midnight is the next day's (laterDays())
                $startsAt = RoundTimezone::toInstant($data->day->modify('+' . ($laterDays[$index] ?? 0) . ' days')->format('Y-m-d') . ' ' . $startTime, $zone);
            } catch (InvalidLocalTime) {
                $field->addError(new FormError($this->translator->trans('competition.round.form.invalid_local_time')));

                continue;
            }

            // An evening is set up ahead: a start already gone would reveal nothing on time and start no stopwatch
            if ($startsAt <= $this->clock->now()) {
                $field->addError(new FormError($this->translator->trans('event_wizard_evening.start_past')));

                continue;
            }

            $starts[$index] = $startsAt;
        }

        return $form->getErrors(true)->count() === 0 ? $starts : null;
    }

    /**
     * How many days after the evening's day each row starts, in the rows' order: a start earlier than the row before it
     * is the next day (19:00, 20:30, 00:30 = the last one after midnight). A row without a readable time changes nothing.
     * The page shows it beside the time (online_evening_controller.js decides the same while typing).
     *
     * @return array<int, int> per round row
     */
    private static function laterDays(OnlineEveningFormData $data): array
    {
        $laterDays = [];
        $later = 0;
        $previous = null;

        foreach ($data->rounds as $index => $round) {
            $startTime = EventWizardBasicsFormType::startTime((string) $round->startTime);

            if ($startTime !== null) {
                if ($previous !== null && $startTime < $previous) {
                    $later++;
                }

                $previous = $startTime;
            }

            $laterDays[$index] = $later;
        }

        return $laterDays;
    }

    /**
     * @param array<int, DateTimeImmutable> $starts
     */
    private function message(
        string $competitionId,
        OnlineEveningOrganization $organization,
        null|string $country,
        OnlineEveningFormData $data,
        array $starts,
        string $zone,
        null|ManagedSeries $series,
        bool $draft,
        string $playerId,
        string $userId,
        null|string $likeCompetitionId,
    ): SetUpOnlineEvening {
        $admin = $this->isGranted(AdminAccessVoter::ADMIN_ACCESS);
        // A valid page has a start for every row, and at least one row
        assert($starts !== [] && $data->day !== null);
        $day = $data->day;

        // Created in the order they start; two rounds of one kind are told apart by a number ("Solo 1", "Solo 2")
        asort($starts);
        $perCategory = array_count_values(array_map(static fn (OnlineEveningRoundFormData $round): string => ($round->category ?? RoundCategory::Solo)->value, $data->rounds));
        $numbers = [];
        $rounds = [];
        $puzzles = [];
        $reveals = [];

        foreach ($starts as $index => $startsAt) {
            $row = $data->rounds[$index];
            $category = $row->category ?? RoundCategory::Solo;
            $name = $this->defaults->roundName($category);

            if ($perCategory[$category->value] > 1) {
                $numbers[$category->value] = ($numbers[$category->value] ?? 0) + 1;
                $name .= ' ' . $numbers[$category->value];
            }

            $roundId = Uuid::uuid7();
            $rounds[] = new AddCompetitionRound(
                roundId: $roundId,
                competitionId: $competitionId,
                name: $name,
                minutesLimit: $row->minutesLimit ?? EventWizardDefaults::MINUTES_LIMIT,
                startsAt: $startsAt,
                timezone: $zone,
                // Automatic colour, text picked for contrast (RoundBadgeColor)
                badgeBackgroundColor: null,
                badgeTextColor: null,
                category: $category,
                revealDelayMinutes: RoundPuzzleReveal::DEFAULT_DELAY_MINUTES,
                teamSize: $row->teamSizeOfRound(),
                stopwatchRevealDelayMinutes: 0,
                generatedName: GeneratedRoundName::category($category, $numbers[$category->value] ?? null),
            );

            // Secret until its stopwatch starts: added with the automatic reveal of the round just made (the contract of
            // AddPuzzleToCompetitionRound - the round is created in the same transaction, so it cannot move meanwhile),
            // then switched to the stopwatch start in the same transaction
            $shownAutomaticRevealAt = RoundPuzzleReveal::automaticRevealAt($startsAt, RoundPuzzleReveal::DEFAULT_DELAY_MINUTES);
            $roundPuzzleId = Uuid::uuid7();
            $puzzles[] = new AddPuzzleToCompetitionRound(
                roundPuzzleId: $roundPuzzleId,
                roundId: $roundId->toString(),
                userId: $userId,
                brand: trim((string) $row->puzzle->brand),
                puzzle: trim((string) $row->puzzle->puzzle),
                piecesCount: $row->puzzle->piecesCount,
                puzzlePhoto: null,
                eans: EanList::fromInputs([]),
                brandCodes: BrandCodeList::fromInputs([]),
                hideUntilRoundStarts: true,
                hideMode: PuzzleHideMode::Entirely,
                shownAutomaticRevealAt: $shownAutomaticRevealAt,
            );
            $reveals[] = new ChangeRoundPuzzleReveal(
                roundPuzzleId: $roundPuzzleId->toString(),
                hideMode: PuzzleHideMode::Entirely,
                revealMode: RoundPuzzleReveal::Stopwatch,
                shownAutomaticRevealAt: $shownAutomaticRevealAt,
            );
        }

        // The venue's proposals (the same object "Online timing for all dates" and the Extras step read), never asked here -
        // the settings of the organisation's last event go over them ($likeCompetitionId):
        // results recorded automatically, live video with the camera while the server has it
        $camera = $data->cameraMode === OnlineCameraMode::Required;
        $proposed = OnlineRoundSettingsFormData::proposed(true);
        $video = $camera && $this->liveVideoSettings->isAvailable();
        $onlineTiming = new SaveEventWizardExtras(
            competitionId: $competitionId,
            enableOnlineRounds: array_map(static fn (AddCompetitionRound $round): EnableOnlineRound => new EnableOnlineRound($competitionId, $round->roundId->toString(), $playerId), $rounds),
            onlineCameraMode: $camera ? OnlineCameraMode::Required : null,
            enableOnlineJoin: new EnableOnlineJoin($competitionId),
            onlineConfirmation: $proposed->confirmation ?? OnlineConfirmation::Automatic,
            onlineVideo: $video && $proposed->videoEnabled,
            onlineSeeEachOther: $video && $proposed->participantsSeeEachOther,
        );

        return new SetUpOnlineEvening(
            competitionId: $competitionId,
            competition: new AddCompetition(
                competitionId: Uuid::fromString($competitionId),
                playerId: $playerId,
                name: trim((string) $data->name),
                shortcut: null,
                description: $data->description !== null && trim($data->description) !== '' ? trim($data->description) : null,
                link: null,
                registrationLink: null,
                resultsLink: null,
                location: null,
                locationCountryCode: $country,
                // The local days of its first and last start: an evening running past midnight ends the next day, so the
                // add-result picker still offers it as live at 00:30 (GetSelectableCompetitions reads date_to)
                // (the stored day as the form's day, its date set: never a zone's midnight in UTC)
                dateFrom: $day->modify(RoundTimezone::toLocal(min($starts), $zone)->format('Y-m-d')),
                dateTo: $day->modify(RoundTimezone::toLocal(max($starts), $zone)->format('Y-m-d')),
                isOnline: true,
                logo: null,
                maintainerIds: [],
                // A draft e-mails nobody - the admins hear of it when it is published (PublishCompetition)
                notifyAdmin: $admin === false,
                organizationId: $organization->id,
                eventTypes: EventTypes::of([EventType::Competition]),
                isDraft: true,
            ),
            rounds: $rounds,
            puzzles: $puzzles,
            reveals: $reveals,
            onlineTiming: $onlineTiming,
            publish: $draft === false && $series === null ? new PublishCompetition($competitionId, notifyAdmin: $admin === false) : null,
            publishIntoSeries: $draft === false && $series !== null ? new PublishEventIntoSeries($competitionId, $series->id, $playerId) : null,
            moveToSeries: $draft && $series !== null ? new MoveEventToSeries($competitionId, $series->id, $playerId, numberTakenSlug: true) : null,
            likeCompetitionId: $likeCompetitionId,
        );
    }

    /**
     * A refusal of the transaction the form could not see coming - said above the form, nothing was written; false for
     * anything else (it is thrown on). The form error makes render() answer 422.
     *
     * @param FormInterface<OnlineEveningFormData> $form
     */
    private function explain(\Throwable $failure, FormInterface $form): bool
    {
        $inRound = EventWizardRefusal::find($failure, PuzzleAlreadyInCompetitionRound::class);
        if ($inRound !== null) {
            $form->addError(new FormError($this->translator->trans('competition.round_puzzles.already_in_round', ['%round%' => $inRound->roundName])));

            return true;
        }

        $messages = [
            AutomaticRevealChangedMeanwhile::class => 'event_wizard.puzzles.reveal_changed',
            PuzzleHiddenByHand::class => 'competition.reveal.flash.puzzle_hidden_by_hand',
            PuzzleNameAlreadyPublic::class => 'competition.reveal.flash.name_already_public',
            EventWizardExtraRefused::class => 'event_wizard.extras.online_timing_refused',
            OrganizationNotManaged::class => 'organizer_tools.form.organization_not_managed',
        ];

        foreach ($messages as $class => $key) {
            if (EventWizardRefusal::find($failure, $class) !== null) {
                $form->addError(new FormError($this->translator->trans($key)));

                return true;
            }
        }

        // Into a series: the move's own refusal (MoveEventToSeries)
        $moveRefusal = $this->moveRefusalText->of($failure);
        if ($moveRefusal !== null) {
            $form->get('series')->addError(new FormError($moveRefusal));

            return true;
        }

        return false;
    }

    /**
     * @param FormInterface<OnlineEveningFormData> $form
     */
    private function page(FormInterface $form, OnlineEveningOrganization $organization, null|OnlineEveningPrefill $prefill, null|OnlineEveningSettings $like, string $zone): Response
    {
        return $this->render('event_wizard/online_evening.html.twig', [
            'form' => $form,
            'organization' => $organization,
            'prefill' => $prefill,
            'like' => $like,
            // A door that lets in only the organiser's list turns the join link off for everybody: the last event's comes
            // along, the first evening has the venue's own
            'door_lets_only_the_list' => ($like !== null
                ? $this->venueDoor->joinLinkNote($this->competitionRepository->get($like->competitionId))
                : $this->venueDoor->joinLinkNoteOfNextEvent($organization->id)) === 'door_list',
            'zone' => $zone,
            'zone_assumed' => $form->has('timezone') === false && RoundTimezone::isAssumed(null, CountryCode::fromCode($organization->countryCode)?->name),
            'max_rounds' => OnlineEveningFormData::MAX_ROUNDS,
            'approved_at_once' => $organization->isApproved || $this->isGranted(AdminAccessVoter::ADMIN_ACCESS),
            // The brands of every picker, handed over once (event_wizard_puzzles_controller.js) - a new evening has no
            // secret puzzles of its own to count (only the player's own, as everywhere)
            'brand_choices' => $this->roundPuzzleFormType->brandChoices(null),
            // Per row: how many days after the evening's day it starts (the rows' order - starts_at() decides the same)
            'later_days' => self::laterDays($form->getData()),
        ]);
    }
}
