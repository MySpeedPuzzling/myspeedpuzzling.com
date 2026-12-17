<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller;

use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Controller\Leagues\ManageLeagueWeeksController;
use SpeedPuzzling\Web\Exceptions\InvalidLocalTime;
use SpeedPuzzling\Web\FormData\CompetitionRoundFormData;
use SpeedPuzzling\Web\FormType\CompetitionRoundFormType;
use SpeedPuzzling\Web\Message\AddCompetitionRound;
use SpeedPuzzling\Web\Query\GetCompetitionEvents;
use SpeedPuzzling\Web\Query\GetCompetitionRoundsForManagement;
use SpeedPuzzling\Web\Query\GetEventWizardSeries;
use SpeedPuzzling\Web\Repository\CompetitionRepository;
use SpeedPuzzling\Web\Value\ReturnUrl;
use SpeedPuzzling\Web\Value\RoundBadgeColor;
use SpeedPuzzling\Web\Value\RoundCategory;
use SpeedPuzzling\Web\Value\RoundTimezone;
use SpeedPuzzling\Web\Security\CompetitionEditVoter;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\Form\FormError;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Contracts\Translation\TranslatorInterface;
use SpeedPuzzling\Web\Services\CompetitionToolkit\CompetitionDisplayLiveUpdates;

#[IsGranted('IS_AUTHENTICATED_REMEMBERED')]
final class AddCompetitionRoundController extends AbstractController
{
    public function __construct(
        private readonly MessageBusInterface $messageBus,
        private readonly GetCompetitionEvents $getCompetitionEvents,
        private readonly GetCompetitionRoundsForManagement $getCompetitionRoundsForManagement,
        private readonly GetEventWizardSeries $getEventWizardSeries,
        private readonly CompetitionRepository $competitionRepository,
        private readonly TranslatorInterface $translator,
        private readonly CompetitionDisplayLiveUpdates $displayLiveUpdates,
    ) {
    }

    #[Route(
        path: [
            'cs' => '/pridat-kolo-udalosti/{competitionId}',
            'en' => '/en/add-event-round/{competitionId}',
            'es' => '/es/add-event-round/{competitionId}',
            'ja' => '/ja/add-event-round/{competitionId}',
            'fr' => '/fr/add-event-round/{competitionId}',
            'de' => '/de/add-event-round/{competitionId}',
        ],
        name: 'add_competition_round',
    )]
    public function __invoke(Request $request, string $competitionId): Response
    {
        // Loaded before the access check: a missing event (a deleted draft) is 404, not 403
        $competition = $this->getCompetitionEvents->byId($competitionId);
        $this->denyAccessUnlessGranted(CompetitionEditVoter::COMPETITION_EDIT, $competitionId);

        $singleDay = $competition->singleDay();

        // An organiser picks the zone once: a new round starts in the zone of the event's other rounds, the first round of a
        // series' date in the zone of the series' latest one
        $otherRounds = $this->getCompetitionRoundsForManagement->ofCompetition($competitionId);
        $series = $this->competitionRepository->get($competitionId)->series;
        $timezone = $otherRounds !== []
            ? $otherRounds[array_key_last($otherRounds)]->timezone
            : RoundTimezone::resolve(
                $series !== null ? $this->getEventWizardSeries->latestRoundTimezone($series->id->toString()) : null,
                $competition->locationCountryCode?->name,
                $series?->locationCountryCode,
            );

        $formData = CompetitionRoundFormData::forNewRound($timezone);
        // A league's weeks page sends its organiser here for a night of the league's own category
        $formData->category = RoundCategory::tryFrom($request->query->getString('category')) ?? $formData->category;
        $form = $this->createForm(CompetitionRoundFormType::class, $formData, [
            'single_day' => $singleDay !== null,
            'timezone_offset_at' => $competition->dateFrom,
        ]);
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            $data = $form->getData();
            assert($data->name !== null);
            assert($data->minutesLimit !== null);
            assert($data->timezone !== null);
            assert($data->revealDelayMinutes !== null);
            assert($data->stopwatchRevealDelayMinutes !== null);

            try {
                $startsAt = $data->startsAtInstant($singleDay);
            } catch (InvalidLocalTime) {
                // A time skipped or repeated by a daylight-saving change - say so instead of guessing
                $form->get($singleDay !== null ? 'startsAtTime' : 'startsAt')->addError(new FormError(
                    $this->translator->trans('competition.round.form.invalid_local_time'),
                ));

                return $this->render('add_competition_round.html.twig', [
                    'form' => $form,
                    'competition' => $competition,
                    'single_day' => $singleDay,
                    'schedule_position' => count($otherRounds),
                ]);
            }

            $roundId = Uuid::uuid7();

            $this->messageBus->dispatch(new AddCompetitionRound(
                roundId: $roundId,
                competitionId: $competitionId,
                name: $data->name,
                minutesLimit: $data->minutesLimit,
                startsAt: $startsAt,
                timezone: $data->timezone,
                badgeBackgroundColor: RoundBadgeColor::chosen($data->badgeBackgroundColor),
                // The form asks for no text colour - it is picked for contrast wherever the round is shown
                badgeTextColor: RoundBadgeColor::textForChosen($data->badgeBackgroundColor),
                category: $data->category,
                resultsLink: $data->resultsLink,
                revealDelayMinutes: $data->revealDelayMinutes,
                // Ignored for solo and pair rounds (AddCompetitionRoundHandler)
                teamSize: $data->teamSize,
                stopwatchRevealDelayMinutes: $data->stopwatchRevealDelayMinutes,
            ));

            // After the commit: a display following "the current round" may pick the new one (competition toolkit D5)
            $this->displayLiveUpdates->roundsChanged($competitionId);

            $this->addFlash('success', $this->translator->trans('competition.flash.round_added'));

            // Back where the organiser came from (the series page's "Add round", the rounds page) - as the edit form does
            $returnUrl = ReturnUrl::tryFrom($request->query->getString('return'));
            $roundsUrl = $this->generateUrl('manage_competition_rounds', ['competitionId' => $competitionId]);

            if ($returnUrl === null || $returnUrl->path === $roundsUrl) {
                // The list shows which row it is
                $this->addFlash(ManageLeagueWeeksController::LANDING_FLASH, 'round-' . $roundId->toString());

                return $this->redirect($roundsUrl);
            }

            return $this->redirect($returnUrl->path);
        }

        return $this->render('add_competition_round.html.twig', [
            'form' => $form,
            'competition' => $competition,
            'single_day' => $singleDay,
            // The badge preview's automatic colour: the new round, likely the last of the schedule (RoundBadgeColor)
            'schedule_position' => count($otherRounds),
        ]);
    }
}
