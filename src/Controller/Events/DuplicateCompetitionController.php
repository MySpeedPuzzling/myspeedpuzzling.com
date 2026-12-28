<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\Events;

use DateTimeImmutable;
use DateTimeZone;
use IntlDateFormatter;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Controller\FirstTry\FirstTryConflictsController;
use SpeedPuzzling\Web\FormData\DuplicateCompetitionFormData;
use SpeedPuzzling\Web\FormType\DuplicateCompetitionFormType;
use SpeedPuzzling\Web\Message\DuplicateCompetition;
use SpeedPuzzling\Web\Query\GetCompetitionRoundsForManagement;
use SpeedPuzzling\Web\Query\GetPreviousEditionDay;
use SpeedPuzzling\Web\Query\GetRoundsUsingOnlineTiming;
use SpeedPuzzling\Web\Results\CompetitionRoundForManagement;
use SpeedPuzzling\Web\Repository\CompetitionRepository;
use SpeedPuzzling\Web\Repository\EventCollectionRepository;
use SpeedPuzzling\Web\Repository\LeagueWeekRoundRepository;
use SpeedPuzzling\Web\Repository\OnlineSlideRepository;
use SpeedPuzzling\Web\Security\CompetitionEditVoter;
use SpeedPuzzling\Web\Security\CompetitionSeriesEditVoter;
use SpeedPuzzling\Web\Services\DateLocale;
use SpeedPuzzling\Web\Services\EventDateShift;
use SpeedPuzzling\Web\Services\Lounge\LoungeDays;
use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;
use SpeedPuzzling\Web\Value\EventCollectionHome;
use SpeedPuzzling\Web\Value\LoungeDay;
use SpeedPuzzling\Web\Value\NextEditionName;
use SpeedPuzzling\Web\Value\OnlineLoungeChat;
use SpeedPuzzling\Web\Value\RoundPuzzleFormat;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\Form\FormError;
use Symfony\Component\Form\FormFactoryInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * "Duplicate" of a one-time event or an edition (docs/features/competitions-management/README.md "Duplicating an
 * event") - from the ⋯ menu, "Manage events" and the edit page (and the creation wizard). GET asks for the copy's new
 * date and name, POST makes the copy: its rounds and registration window move by the same number of days
 * (DuplicateCompetition `dateFrom`, EventDateShift), then a 303 to the new draft's rounds page (a copy without rounds:
 * its edit page) - a round's time or who competes is what a copy changes most. A plain page - it works
 * from inside the events list's frames (the links leave them, `_top`) and without JavaScript.
 *
 * Rounds are copied without their puzzles, so a `pick` round's copy is "One result for the round" (competition toolkit
 * G3, round-formats.md "Known edges") - the page and a second flash name each such round and its format, so the organiser
 * sets it again once the copy has its puzzles. The same for puzzle labels and puzzles unboxed on their own (they go with
 * the puzzles; spws-wizard.md package D) - a third list and flash; the page also says what each round keeps.
 */
#[IsGranted('IS_AUTHENTICATED_REMEMBERED')]
final class DuplicateCompetitionController extends AbstractController
{
    // Stateless (config/packages/csrf.php): the form used to sit in every ⋯ menu and on "Manage events" - kept for the
    // form of this page, so a POST of an older page still carries a valid token
    public const string CSRF_TOKEN_ID = 'competition_duplicate';

    public function __construct(
        readonly private MessageBusInterface $messageBus,
        readonly private RetrieveLoggedUserProfile $retrieveLoggedUserProfile,
        readonly private TranslatorInterface $translator,
        readonly private CompetitionRepository $competitionRepository,
        readonly private EventDateShift $eventDateShift,
        readonly private GetPreviousEditionDay $getPreviousEditionDay,
        readonly private FormFactoryInterface $formFactory,
        readonly private GetCompetitionRoundsForManagement $getCompetitionRoundsForManagement,
        readonly private GetRoundsUsingOnlineTiming $getRoundsUsingOnlineTiming,
        readonly private OnlineSlideRepository $onlineSlideRepository,
        readonly private LoungeDays $loungeDays,
        readonly private EventCollectionRepository $eventCollectionRepository,
        readonly private LeagueWeekRoundRepository $leagueWeekRoundRepository,
    ) {
    }

    #[Route(
        path: '/{_locale}/duplicate-event/{competitionId}',
        name: 'duplicate_competition',
        requirements: ['competitionId' => FirstTryConflictsController::ID_REQUIREMENT],
        methods: ['GET', 'POST'],
    )]
    public function __invoke(Request $request, string $competitionId): Response
    {
        $competitionId = strtolower($competitionId);
        // Loaded before the access check: a missing event (a deleted draft) is 404, not 403
        $this->competitionRepository->get($competitionId);
        $this->denyAccessUnlessGranted(CompetitionEditVoter::COMPETITION_EDIT, $competitionId);

        if ($request->isMethod('POST') && $this->isCsrfTokenValid(self::CSRF_TOKEN_ID, $request->request->getString('_token')) === false) {
            throw $this->createAccessDeniedException();
        }

        $profile = $this->retrieveLoggedUserProfile->getProfile();

        if ($profile === null) {
            throw $this->createAccessDeniedException();
        }

        $source = $this->competitionRepository->get($competitionId);
        $sourceDay = $this->eventDateShift->firstDayOf($source);
        $seriesId = $source->series?->id->toString();
        $seriesName = $source->series?->name;

        // The next edition of a series: the number in its name +1 and the date after the same gap as the one before it
        $proposedDay = null;

        if ($seriesId !== null && $sourceDay !== null) {
            $previousDay = $this->getPreviousEditionDay->before($seriesId, $competitionId, $sourceDay);

            if ($previousDay !== null) {
                $gap = (int) $previousDay->diff(new DateTimeImmutable($sourceDay->format('Y-m-d'), new DateTimeZone('UTC')))->format('%a');
                $proposedDay = new DateTimeImmutable($sourceDay->format('Y-m-d'), new DateTimeZone('UTC'))->modify(sprintf('+%d days', $gap));
            }
        }

        $formData = new DuplicateCompetitionFormData(
            name: $seriesId !== null ? NextEditionName::of($source->name) : $source->name,
            dateFrom: $proposedDay,
        );
        $form = $this->formFactory->createNamed('', DuplicateCompetitionFormType::class, $formData);
        // The rounds whose format the copy does not keep (it has no puzzles to pick from)
        $rounds = $this->getCompetitionRoundsForManagement->ofCompetition($competitionId);
        $pickRounds = array_values(array_filter(
            $rounds,
            static fn (CompetitionRoundForManagement $round): bool => $round->puzzleFormat === RoundPuzzleFormat::Pick && $round->puzzlesToSolve !== null,
        ));
        // The rounds whose puzzles carry labels or their own Unboxed mark - they go with the puzzles (spws-wizard.md
        // package D); a whole-round Unboxed switch is a round setting and copied
        $markedRounds = array_values(array_filter(
            $rounds,
            static fn (CompetitionRoundForManagement $round): bool => $round->labelledPuzzleCount > 0 || ($round->unboxed === false && $round->unboxedPuzzleCount > 0),
        ));
        $form->handleRequest($request);

        // The date is what the copy is about - its own message rather than the validator's generic one (an unreadable
        // date has its error already)
        if ($form->isSubmitted() && $formData->dateFrom === null && $form->get('dateFrom')->getErrors()->count() === 0) {
            $form->get('dateFrom')->addError(new FormError($this->translator->trans('event_duplicate.form.date_required')));
        }

        if ($form->isSubmitted() && $form->isValid() && $formData->dateFrom !== null) {
            $newCompetitionId = Uuid::uuid7();

            $this->messageBus->dispatch(new DuplicateCompetition(
                newCompetitionId: $newCompetitionId,
                sourceCompetitionId: $competitionId,
                actingPlayerId: $profile->playerId,
                name: trim((string) $formData->name),
                dateFrom: $formData->dateFrom,
            ));

            // One message: what is left to do, each thing that did not come along once - the form listed them before
            $said = [$this->translator->trans($rounds !== [] ? 'event_duplicate.flash_dated_rounds' : 'event_duplicate.flash_dated', [
                '%date%' => $this->formatDay($formData->dateFrom, $request->getLocale()),
            ])];

            if ($pickRounds !== []) {
                $said[] = $this->translator->trans('event_duplicate.flash_formats');
            }

            if ($markedRounds !== []) {
                $said[] = $this->translator->trans('event_duplicate.flash_marks');
            }

            $this->addFlash('success', implode(' ', $said));

            // The copy's rounds moved by the same days - what is left to change is mostly a round's time or who competes
            // (solo → pairs), so a copy with rounds opens its rounds page (back to the series page for an edition);
            // without rounds its Overview
            if ($rounds !== []) {
                $parameters = ['competitionId' => $newCompetitionId->toString()];

                if ($seriesId !== null && $this->isGranted(CompetitionSeriesEditVoter::COMPETITION_SERIES_EDIT, $seriesId)) {
                    $parameters['return'] = $this->generateUrl('manage_competition_series', ['seriesId' => $seriesId]);
                    $parameters['return_title'] = $seriesName;
                }

                return $this->redirectToRoute('manage_competition_rounds', $parameters, Response::HTTP_SEE_OTHER);
            }

            return $this->redirectToRoute(
                'manage_competition',
                ['competitionId' => $newCompetitionId->toString()],
                Response::HTTP_SEE_OTHER,
            );
        }

        $onlineRounds = $rounds !== [] ? $this->getRoundsUsingOnlineTiming->ofCompetition($competitionId) : [];
        $loungeDays = $onlineRounds !== [] ? array_values($this->loungeDays->allOf($competitionId)) : [];

        // An invalid submit answers 422 (render() with the form itself)
        return $this->render('duplicate_competition.html.twig', [
            'form' => $form,
            'source' => $source,
            'source_day' => $sourceDay,
            'pick_rounds' => $pickRounds,
            'has_rounds' => $rounds !== [],
            // Their settings come along, what belongs to the one event does not (venue-parts.md "As built: season")
            'online_rounds' => $onlineRounds,
            // The lounge as the copy gets it (DuplicateCompetitionHandler::copyLounges())
            'lounge_closed' => array_any($loungeDays, static fn (LoungeDay $day): bool => $day->wasClosedBeforehand()),
            'lounge_opens_again' => array_any($loungeDays, static fn (LoungeDay $day): bool => $day->lounge?->closedAt !== null && $day->wasClosedBeforehand() === false),
            'lounge_switched' => array_any($loungeDays, static fn (LoungeDay $day): bool => $day->chat() !== OnlineLoungeChat::Open || $day->handsForced()),
            'has_collection' => $this->eventCollectionRepository->findByHome(EventCollectionHome::competition($competitionId))?->enabled === true,
            // A league counts rounds, not events: the copy's are put into it anew (ManageLeagueAddEventController)
            'in_league' => $rounds !== [] && $this->leagueWeekRoundRepository->holdsRoundOf($competitionId),
            // The stage's slide deck comes along with files of its own (DuplicateCompetitionHandler::copySlides())
            'has_slides' => $this->onlineSlideRepository->countOf($competitionId) > 0,
            'marked_rounds' => array_map(
                fn (CompetitionRoundForManagement $round): array => ['id' => $round->id, 'line' => $this->puzzleMarksLine($round)],
                $markedRounds,
            ),
        ]);
    }

    /**
     * "Pairs – Challenges 3 + 4: 2 puzzle labels, 1 puzzle unboxed" - what the copy's round loses with its puzzles
     */
    private function puzzleMarksLine(CompetitionRoundForManagement $round): string
    {
        $marks = [];

        if ($round->labelledPuzzleCount > 0) {
            $marks[] = $this->translator->trans('event_duplicate.puzzle_marks.labels', ['%count%' => $round->labelledPuzzleCount]);
        }

        if ($round->unboxed === false && $round->unboxedPuzzleCount > 0) {
            $marks[] = $this->translator->trans('event_duplicate.puzzle_marks.unboxed', ['%count%' => $round->unboxedPuzzleCount]);
        }

        return $this->translator->trans('event_duplicate.puzzle_marks.round', ['%round%' => $round->name, '%marks%' => implode(', ', $marks)]);
    }

    private function formatDay(DateTimeImmutable $day, string $locale): string
    {
        $formatter = new IntlDateFormatter(DateLocale::of($locale), IntlDateFormatter::LONG, IntlDateFormatter::NONE, $day->getTimezone());
        $formatted = $formatter->format($day);

        return $formatted !== false ? $formatted : $day->format('Y-m-d');
    }
}
