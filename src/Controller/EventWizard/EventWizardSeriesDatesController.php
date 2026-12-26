<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\EventWizard;

use DateTimeImmutable;
use Psr\Clock\ClockInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Controller\FirstTry\FirstTryConflictsController;
use SpeedPuzzling\Web\Entity\CompetitionRound;
use SpeedPuzzling\Web\Exceptions\InvalidLocalTime;
use SpeedPuzzling\Web\FormData\AddEditionsFormData;
use SpeedPuzzling\Web\FormData\EventWizardDatesFormData;
use SpeedPuzzling\Web\FormType\EventWizardDatesFormType;
use SpeedPuzzling\Web\Message\AddCompetitionRound;
use SpeedPuzzling\Web\Message\AddEditions;
use SpeedPuzzling\Web\Message\AddEventWizardEditions;
use SpeedPuzzling\Web\Query\GetCompetitionSeries;
use SpeedPuzzling\Web\Query\GetEventWizardSeries;
use SpeedPuzzling\Web\Query\GetMovableEvents;
use SpeedPuzzling\Web\Results\CompetitionSeriesOverview;
use SpeedPuzzling\Web\Results\EventWizardSeriesEdition;
use SpeedPuzzling\Web\Services\EventsPage\EventsPageDates;
use SpeedPuzzling\Web\Services\EventWizard\EventWizardDatesPrefill;
use SpeedPuzzling\Web\Services\EventWizard\EventWizardDefaults;
use SpeedPuzzling\Web\Services\EventWizard\EventWizardSeriesAccess;
use SpeedPuzzling\Web\Services\EventWizard\SeriesScheduleText;
use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;
use SpeedPuzzling\Web\Services\SeriesEditions\EditionsPreview;
use SpeedPuzzling\Web\Value\EventWizard\DateRoundRow;
use SpeedPuzzling\Web\Value\EventWizard\EventWizardStep;
use SpeedPuzzling\Web\Value\NewEdition;
use SpeedPuzzling\Web\Value\OccurrenceDates;
use SpeedPuzzling\Web\Value\RoundPuzzleReveal;
use SpeedPuzzling\Web\Services\Leagues\LeagueWizardTimezones;
use SpeedPuzzling\Web\Value\GeneratedRoundName;
use SpeedPuzzling\Web\Value\RoundTimezone;
use SpeedPuzzling\Web\Value\TimezoneIdentifier;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\Form\FormFactoryInterface;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\HandledStamp;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * The event creation wizard's "Dates and rounds" (W-creation-wizard-research.md §3.7, W3) - "Add several dates" (the same
 * rule, preview and idempotent ids: AddEditionsFormData, EditionsPreview) plus each new date's rounds: "Rounds on each
 * date" is a template (who competes, the time limit, the start - local in the series' zone: the zone of its last date's
 * round, else of its country, RoundTimezone) that fills every date of the list, where each date's rounds are changed,
 * removed or added one by one (creation-wizard.md "Each date's rounds", DateRoundRow) - or "No rounds - just dates on
 * the calendar". Puzzles are not asked per date (§3.7) - the series page offers a quick "Add puzzle" per date.
 *
 * - In the wizard (`event_wizard_series_dates`, a draft series): the dates are drafts like the series; saved → Review.
 * - "Add the next dates" (`event_wizard_series_next_dates`, any series the player edits, from its management page):
 *   prefilled from the series' last dates (EventWizardDatesPrefill), the dates are drafts only while the series is;
 *   saved → the series' management page.
 *
 * Step 1 is a GET form (the rule and the template in the query string), step 2 posts the checked days and their rounds
 * to the same URL - one AddEventWizardEditions (dates + rounds in one transaction). A refused POST answers 422 with the
 * list as it was sent.
 */
#[IsGranted('IS_AUTHENTICATED_REMEMBERED')]
final class EventWizardSeriesDatesController extends AbstractController
{
    public const string CSRF_TOKEN_PREFIX = 'event_wizard_dates_';
    // The list's rounds: date_rounds[<Y-m-d>][<n>][category|startTime|minutesLimit|teamSize] (DateRoundRow), and a
    // marker that they were sent at all (a date whose every round was removed sends none)
    public const string DATE_ROUNDS = 'date_rounds';
    public const string DATE_ROUNDS_SENT = 'date_rounds_sent';

    public function __construct(
        private readonly EventWizardSeriesAccess $seriesAccess,
        private readonly GetCompetitionSeries $getCompetitionSeries,
        private readonly GetEventWizardSeries $getEventWizardSeries,
        private readonly EditionsPreview $editionsPreview,
        private readonly EventsPageDates $eventsPageDates,
        private readonly FormFactoryInterface $formFactory,
        private readonly MessageBusInterface $messageBus,
        private readonly TranslatorInterface $translator,
        private readonly ClockInterface $clock,
        private readonly EventWizardDefaults $defaults,
        private readonly SeriesScheduleText $seriesScheduleText,
        private readonly GetMovableEvents $getMovableEvents,
        private readonly RetrieveLoggedUserProfile $retrieveLoggedUserProfile,
    ) {
    }

    #[Route(
        path: '/{_locale}/new-event/series/{seriesId}/dates',
        name: 'event_wizard_series_dates',
        requirements: ['_locale' => 'en|cs|es|ja|fr|de', 'seriesId' => FirstTryConflictsController::ID_REQUIREMENT],
        methods: ['GET', 'POST'],
    )]
    #[Route(
        path: '/{_locale}/new-event/series/{seriesId}/next-dates',
        name: 'event_wizard_series_next_dates',
        requirements: ['_locale' => 'en|cs|es|ja|fr|de', 'seriesId' => FirstTryConflictsController::ID_REQUIREMENT],
        methods: ['GET', 'POST'],
    )]
    public function __invoke(Request $request, string $seriesId): Response
    {
        $inWizard = $request->attributes->get('_route') === 'event_wizard_series_dates';

        // "Add the next dates" of its pages and menus too: what the league still needs is asked by its own wizard
        $leagueId = $this->seriesAccess->unfinishedLeague($this->seriesAccess->state($seriesId));

        if ($leagueId !== null) {
            return $this->redirectToRoute('league_wizard_continue', ['leagueId' => $leagueId]);
        }

        if ($inWizard) {
            $progress = $this->seriesAccess->draft($seriesId, EventWizardStep::Dates);

            if ($progress === null) {
                // Published meanwhile: its next dates
                return $this->redirectToRoute('event_wizard_series_next_dates', ['seriesId' => $seriesId]);
            }
        } else {
            $progress = null;
        }

        $series = $this->getCompetitionSeries->byId($seriesId);
        $editions = $this->getEventWizardSeries->editions($seriesId);
        $today = OccurrenceDates::today($this->clock->now());

        $data = new EventWizardDatesFormData(
            weekday: (int) $today->format('N'),
            starting: $today,
            namePattern: AddEditionsFormData::defaultNamePattern($series->name),
        );
        $roundsLike = EventWizardDatesPrefill::apply($data, $editions);

        // The next dates are never in the past, however long ago the last one was
        if ($data->starting === null || $data->starting->format('Y-m-d') < $today->format('Y-m-d')) {
            $data->starting = $today;
        }

        $country = $series->locationCountryCode?->name;
        $seriesZone = $this->timezone($series, $editions);
        $data->timezone = in_array($seriesZone, LeagueWizardTimezones::ofCountry($country), true) ? $seriesZone : LeagueWizardTimezones::defaultOf($country);

        /** @var FormInterface<EventWizardDatesFormData> $form */
        $form = $this->formFactory->createNamed('', EventWizardDatesFormType::class, $data, ['country' => $country]);
        $isPost = $request->isMethod('POST');

        if ($isPost) {
            if ($this->isCsrfTokenValid(self::CSRF_TOKEN_PREFIX . $seriesId, $request->request->getString('_token')) === false) {
                throw $this->createAccessDeniedException();
            }

            // The rule stays in the query string of the form's action: the dates are worked out again, never posted
            $form->submit($request->query->all());
        } else {
            $form->handleRequest($request);
        }

        $kept = self::kept($request);
        $postedIds = $isPost ? $request->request->all('ids') : [];
        $preview = $form->isSubmitted() && $form->isValid() ? $this->editionsPreview->of($form->getData(), $seriesId, $request->getLocale(), $postedIds, $isPost ? $request->request->all('names') : $kept['names']) : null;
        $selected = $isPost ? array_values(array_filter($request->request->all('selected'), is_string(...))) : null;
        $selectionError = null;
        // Each date's rounds: the template's, or - once the list was sent - what the organiser made of them
        $dateRows = $preview !== null ? $this->dateRows($form->getData(), $preview, $isPost ? $request : null, $kept['rounds']) : [];
        $rowErrors = [];

        if ($selected !== null && $preview !== null) {
            $formData = $form->getData();
            $newEditions = [];

            foreach ($preview as $item) {
                if (in_array($item['value'], $selected, true)) {
                    $newEditions[] = new NewEdition(competitionId: Uuid::fromString($item['id']), name: $item['name'], date: $item['date']);
                }
            }

            if ($newEditions === []) {
                $selectionError = $this->translator->trans('add_editions.none_selected', [], 'validators');
            } else {
                $rounds = $this->rounds($newEditions, $dateRows, self::chosenZone($formData, $country) ?? $seriesZone, $rowErrors);

                if ($rounds !== null) {
                    $created = $this->messageBus->dispatch(new AddEventWizardEditions(
                        editions: new AddEditions(
                            seriesId: $seriesId,
                            editions: $newEditions,
                            // Who can enter and the event types: the series' - its dates follow it
                            isDraft: $series->isDraft,
                        ),
                        rounds: $rounds,
                        // Filled only while the series has no "When it happens" (never over a typed one)
                        schedule: $this->seriesScheduleText->of($formData, $request->getLocale()),
                    ))->last(HandledStamp::class)?->getResult();

                    // A form sent again creates nothing - and says nothing
                    if (is_int($created) && $created > 0) {
                        $this->addFlash('success', $this->translator->trans(
                            $rounds !== [] ? 'event_wizard_series.flash.dates_added_with_rounds' : 'event_wizard_series.flash.dates_added',
                            ['%count%' => $created],
                        ));
                    }

                    if ($inWizard) {
                        return $this->redirectToRoute(EventWizardStep::SeriesReview->route(), ['seriesId' => $seriesId], Response::HTTP_SEE_OTHER);
                    }

                    return $this->redirectToRoute('manage_competition_series', ['seriesId' => $seriesId], Response::HTTP_SEE_OTHER);
                }

                $selectionError = $this->translator->trans('event_wizard_series.dates.rounds_refused');
            }
        }

        $player = $this->retrieveLoggedUserProfile->getProfile();

        $response = $this->render('event_wizard/series_dates.html.twig', [
            // "Add existing events" instead of typing them again - on "Add the next dates" only
            'has_events_to_add' => $progress === null && $player !== null && $series->rejectedAt === null && $this->getMovableEvents->hasAny($player->playerId),
            'form' => $form,
            'series' => $series,
            'progress' => $progress,
            'step' => EventWizardStep::Dates,
            'preview' => $preview,
            'selected' => $selected ?? self::ticked($preview ?? [], $kept['ticks']),
            // The days whose rounds are not the template's any more: "Update the list" keeps them
            'own_rounds' => array_keys(array_filter($dateRows, static fn (array $rows): bool => $rows != $form->getData()->templateRows())),
            'selection_error' => $selectionError,
            'date_rows' => $dateRows,
            'row_errors' => $rowErrors,
            'max_rounds_per_date' => DateRoundRow::MAX_PER_DATE,
            'csrf_token_id' => self::CSRF_TOKEN_PREFIX . $seriesId,
            'existing_count' => count($editions),
            // The date whose rounds are filled in - said until the form is sent
            'rounds_like' => $form->isSubmitted() ? null : $roundsLike,
            'name_example' => $this->nameExample($form, $preview, $request->getLocale()),
            'timezone' => $seriesZone,
            'timezone_assumed' => RoundTimezone::isAssumed(null, $series->locationCountryCode?->name),
        ]);

        // A refused POST (an invalid rule, nothing checked, a time a clock change skips) never answers 200
        if ($isPost) {
            $response->setStatusCode(Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        return $response;
    }

    /**
     * What the organiser had changed by hand on the list before "Update the list of dates" (stale_preview_controller.js):
     * names, ticks and rounds by day, next to the rule - each is kept for a day that is on the new list too
     *
     * @return array{names: array<mixed>, ticks: array<mixed>, rounds: array<mixed>}
     */
    private static function kept(Request $request): array
    {
        $kept = $request->query->all()['kept'] ?? [];
        $of = static fn (string $what): array => is_array($kept) && is_array($kept[$what] ?? null) ? $kept[$what] : [];

        return ['names' => $of('names'), 'ticks' => $of('ticks'), 'rounds' => $of('rounds')];
    }

    /**
     * The days ticked on a new list: every one the series has no date on yet, but for those the organiser had set otherwise
     *
     * @param list<array{date: DateTimeImmutable, value: string, name: string, patternName: string, taken: bool, id: string}> $preview
     * @param array<mixed> $ticks
     * @return list<string>
     */
    private static function ticked(array $preview, array $ticks): array
    {
        return array_values(array_map(
            static fn (array $item): string => $item['value'],
            array_filter($preview, static fn (array $item): bool => isset($ticks[$item['value']]) ? $ticks[$item['value']] === '1' : $item['taken'] === false),
        ));
    }

    /**
     * Each previewed date's rounds: the template's rows (EventWizardDatesFormData::templateRows()) on the first look, and
     * what the list posted once it was sent - a list sent by an older page (no `date_rounds_sent`) keeps the template, and
     * a list made again the rounds changed by hand ($kept, by day)
     *
     * @param list<array{date: DateTimeImmutable, value: string, name: string, patternName: string, taken: bool, id: string}> $preview
     * @param array<mixed> $kept
     * @return array<string, list<DateRoundRow>> by the date's value (Y-m-d)
     */
    private function dateRows(EventWizardDatesFormData $data, array $preview, null|Request $post, array $kept): array
    {
        $template = $data->templateRows();
        $posted = $post !== null && $post->request->has(self::DATE_ROUNDS_SENT) ? $post->request->all(self::DATE_ROUNDS) : null;
        $rows = [];

        foreach ($preview as $item) {
            if ($posted === null) {
                $ofDay = $kept[$item['value']] ?? null;
                $rows[$item['value']] = array_key_exists($item['value'], $kept)
                    ? array_map(DateRoundRow::fromPosted(...), is_array($ofDay) ? array_slice(array_values($ofDay), 0, DateRoundRow::MAX_PER_DATE) : [])
                    : $template;

                continue;
            }

            $dateRows = isset($posted[$item['value']]) && is_array($posted[$item['value']]) ? array_values($posted[$item['value']]) : [];
            $rows[$item['value']] = array_map(DateRoundRow::fromPosted(...), $dateRows);
        }

        return $rows;
    }

    /**
     * The rounds of the new dates - each date's own rows, starting at their time of that day in $timezone. Null when a
     * row is wrong ($errors: date → row → field → message), a time a clock change skips included
     *
     * @param list<NewEdition> $editions
     * @param array<string, list<DateRoundRow>> $dateRows
     * @param array<string, array<int, array<string, string>>> $errors
     * @return null|list<AddCompetitionRound>
     */
    private function rounds(array $editions, array $dateRows, string $timezone, array &$errors): null|array
    {
        $rounds = [];

        foreach ($editions as $edition) {
            $day = $edition->date->format('Y-m-d');
            $rows = $dateRows[$day] ?? [];

            if (count($rows) > DateRoundRow::MAX_PER_DATE) {
                $errors[$day][0][DateRoundRow::FIELD_CATEGORY] = $this->translator->trans('event_wizard_series.dates.too_many_rounds', ['%max%' => DateRoundRow::MAX_PER_DATE]);

                continue;
            }

            // Two rounds of one kind on a date are told apart by a number ("Solo 1", "Solo 2")
            $perCategory = array_count_values(array_map(static fn (DateRoundRow $row): string => $row->category, $rows));
            $numbers = [];
            // ...numbered by start time, whatever order the rows were added in; the keys stay the posted rows' (errors)
            uasort($rows, static fn (DateRoundRow $a, DateRoundRow $b): int => ($a->normalizedStartTime() ?? '99:99') <=> ($b->normalizedStartTime() ?? '99:99'));

            foreach ($rows as $index => $row) {
                foreach ($row->invalidFields() as $field) {
                    $errors[$day][$index][$field] = $this->translator->trans(EventWizardDatesFormType::rowErrorKey($field), [
                        '%min%' => CompetitionRound::TEAM_SIZE_MIN,
                        '%max%' => CompetitionRound::TEAM_SIZE_MAX,
                    ]);
                }

                $category = $row->roundCategory();
                $startTime = $row->normalizedStartTime();
                $minutes = $row->minutes();

                if ($category === null || $startTime === null || $minutes === null || isset($errors[$day][$index])) {
                    continue;
                }

                try {
                    $startsAt = RoundTimezone::toInstant($day . ' ' . $startTime, $timezone);
                } catch (InvalidLocalTime) {
                    $errors[$day][$index][DateRoundRow::FIELD_START_TIME] = $this->translator->trans('event_wizard_series.dates.invalid_local_time_row');

                    continue;
                }

                $name = $this->defaults->roundName($category);

                if ($perCategory[$row->category] > 1) {
                    $numbers[$row->category] = ($numbers[$row->category] ?? 0) + 1;
                    $name .= ' ' . $numbers[$row->category];
                }

                $rounds[] = new AddCompetitionRound(
                    roundId: Uuid::uuid7(),
                    competitionId: $edition->competitionId->toString(),
                    name: $name,
                    minutesLimit: $minutes,
                    startsAt: $startsAt,
                    timezone: $timezone,
                    // Automatic colour, text picked for contrast (RoundBadgeColor)
                    badgeBackgroundColor: null,
                    badgeTextColor: null,
                    category: $category,
                    revealDelayMinutes: RoundPuzzleReveal::DEFAULT_DELAY_MINUTES,
                    teamSize: $row->size(),
                    generatedName: GeneratedRoundName::category($category, $perCategory[$row->category] > 1 ? $numbers[$row->category] : null),
                );
            }
        }

        return $errors === [] ? $rounds : null;
    }

    /**
     * The zone chosen on the form - only for a series in a country with several clocks, and only one of its zones
     */
    private static function chosenZone(EventWizardDatesFormData $data, null|string $country): null|string
    {
        if (LeagueWizardTimezones::hasSeveralClocks($country) && $data->timezone !== null && in_array($data->timezone, LeagueWizardTimezones::ofCountry($country), true)) {
            return $data->timezone;
        }

        return null;
    }

    /**
     * The zone of the series' last date's round (the organiser may have chosen it), else of its country
     *
     * @param list<EventWizardSeriesEdition> $editions
     */
    private function timezone(CompetitionSeriesOverview $series, array $editions): string
    {
        foreach (array_reverse($editions) as $edition) {
            foreach ($edition->rounds as $round) {
                $zone = TimezoneIdentifier::known($round->timezone);

                if ($zone !== null) {
                    return $zone;
                }
            }
        }

        return RoundTimezone::resolve(null, $series->locationCountryCode?->name);
    }

    /**
     * What the name pattern makes of the first date ("Cup 16 January 2027")
     *
     * @param FormInterface<EventWizardDatesFormData> $form
     * @param null|list<array{date: DateTimeImmutable, value: string, name: string, patternName: string, taken: bool, id: string}> $preview
     */
    private function nameExample(FormInterface $form, null|array $preview, string $locale): string
    {
        if ($preview !== null && $preview !== []) {
            return $preview[0]['name'];
        }

        $data = $form->getData();
        $day = $data->starting ?? OccurrenceDates::today($this->clock->now());

        return $data->nameFor($this->eventsPageDates->format($day, 'yMMMMd', $locale));
    }
}
