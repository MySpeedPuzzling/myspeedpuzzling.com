<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller;

use SpeedPuzzling\Web\Controller\FirstTry\FirstTryConflictsController;
use SpeedPuzzling\Web\Exceptions\InvalidLocalTime;
use SpeedPuzzling\Web\Exceptions\WholeTeamsRegistered;
use SpeedPuzzling\Web\FormData\CompetitionRegistrationFormData;
use SpeedPuzzling\Web\FormData\RoundPlacesFormData;
use SpeedPuzzling\Web\FormType\CompetitionRegistrationFormType;
use SpeedPuzzling\Web\Message\ChangeCompetitionRegistrationSettings;
use SpeedPuzzling\Web\Query\CountCompetitionRegistrations;
use SpeedPuzzling\Web\Query\GetCompetitionEvents;
use SpeedPuzzling\Web\Query\GetCompetitionRoundsForManagement;
use SpeedPuzzling\Web\Query\GetRegistrationQuestions;
use SpeedPuzzling\Web\Query\GetRegistrationRounds;
use SpeedPuzzling\Web\Query\GetRoundRegistrations;
use SpeedPuzzling\Web\Query\IsCompetitionPubliclyVisible;
use SpeedPuzzling\Web\Repository\CompetitionDivisionRepository;
use SpeedPuzzling\Web\Repository\CompetitionRepository;
use SpeedPuzzling\Web\Results\RegistrationRound;
use SpeedPuzzling\Web\Security\CompetitionEditVoter;
use SpeedPuzzling\Web\Services\RegistrationAnswersForOrganisers;
use SpeedPuzzling\Web\Value\RoundChoiceSettings;
use SpeedPuzzling\Web\Value\RoundPlaces;
use SpeedPuzzling\Web\Value\RoundTimezone;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\Form\FormError;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Managed registration of one event or edition (docs/features/competitions-management/registration.md) - its own page
 * and message, so editing the event never changes it. Every existing event stays as it is until its organiser
 * switches management on here.
 */
#[IsGranted('IS_AUTHENTICATED_REMEMBERED')]
final class ManageCompetitionRegistrationController extends AbstractController
{
    public function __construct(
        private readonly GetCompetitionEvents $getCompetitionEvents,
        private readonly GetCompetitionRoundsForManagement $getCompetitionRoundsForManagement,
        private readonly CompetitionRepository $competitionRepository,
        private readonly CountCompetitionRegistrations $countCompetitionRegistrations,
        private readonly IsCompetitionPubliclyVisible $isCompetitionPubliclyVisible,
        private readonly GetRegistrationRounds $getRegistrationRounds,
        private readonly GetRoundRegistrations $getRoundRegistrations,
        private readonly CompetitionDivisionRepository $competitionDivisionRepository,
        private readonly GetRegistrationQuestions $getRegistrationQuestions,
        private readonly RegistrationAnswersForOrganisers $answersForOrganisers,
        private readonly MessageBusInterface $messageBus,
        private readonly TranslatorInterface $translator,
    ) {
    }

    #[Route(
        path: [
            'cs' => '/registrace-na-udalost/{competitionId}',
            'en' => '/en/manage-event-registration/{competitionId}',
            'es' => '/es/manage-event-registration/{competitionId}',
            'ja' => '/ja/manage-event-registration/{competitionId}',
            'fr' => '/fr/manage-event-registration/{competitionId}',
            'de' => '/de/manage-event-registration/{competitionId}',
        ],
        name: 'manage_competition_registration',
        requirements: ['competitionId' => FirstTryConflictsController::ID_REQUIREMENT],
    )]
    public function __invoke(Request $request, string $competitionId): Response
    {
        // Loaded before the access check: a missing event (a deleted draft) is 404, not 403
        $competition = $this->getCompetitionEvents->byId($competitionId);
        $this->denyAccessUnlessGranted(CompetitionEditVoter::COMPETITION_EDIT, $competitionId);

        $rounds = $this->getRegistrationRounds->ofCompetition($competitionId);
        // Switched on, it can always be switched off - also with every round deleted
        $asksAboutRounds = $rounds !== [] || $competition->registrationByRound;
        $questions = $this->getRegistrationQuestions->ofCompetition($competitionId);
        $formData = CompetitionRegistrationFormData::fromCompetition(
            $competition,
            $this->defaultTimezone($competitionId),
            $this->competitionRepository->get($competitionId)->registrationByRound,
            $this->competitionRepository->get($competitionId)->registrationWithoutAccount,
        );
        $form = $this->createForm(CompetitionRegistrationFormType::class, $formData, [
            // Asked with the rounds only (_registration_rounds.html.twig)
            'has_divisions' => $asksAboutRounds && $this->competitionDivisionRepository->ofCompetition($this->competitionRepository->get($competitionId)) !== [],
            'has_own_questions' => $questions !== [],
        ]);
        $form->handleRequest($request);

        $typedPlaces = $form->isSubmitted() ? self::typedPlaces($request, $rounds) : [];
        $placesError = null;

        if ($formData->registrationByRound) {
            foreach ($typedPlaces as $roundId => $typed) {
                if ($typed->isCapacityWrong()) {
                    $placesError = $roundId;
                    $form->get('registrationByRound')->addError(new FormError($this->translator->trans('round_registration.settings.wrong_places')));

                    break;
                }
            }
        }

        if ($form->isSubmitted() && $form->isValid()) {
            assert($formData->timezone !== null);

            try {
                $opensAt = $formData->opensAtInstant();
            } catch (InvalidLocalTime) {
                $opensAt = false;
                $form->get('opensAt')->addError(new FormError($this->translator->trans('competition.round.form.invalid_local_time')));
            }

            try {
                $closesAt = $formData->closesAtInstant();
            } catch (InvalidLocalTime) {
                $closesAt = false;
                $form->get('closesAt')->addError(new FormError($this->translator->trans('competition.round.form.invalid_local_time')));
            }

            if ($opensAt !== false && $closesAt !== false) {
                $settings = new ChangeCompetitionRegistrationSettings(
                    competitionId: $competitionId,
                    registrationManaged: $formData->registrationManaged,
                    capacity: $formData->capacity,
                    registrationOpensAt: $opensAt,
                    registrationClosesAt: $closesAt,
                    timezone: $formData->timezone,
                    entryFeeText: $formData->trimmedEntryFee(),
                    paymentInstructions: $formData->trimmedPaymentInstructions(),
                    // A form that did not ask about the rounds has nothing to say about them
                    roundChoice: $asksAboutRounds ? new RoundChoiceSettings(
                        byRound: $formData->registrationByRound,
                        divisionQuestion: $formData->divisionQuestion,
                        // Switched off, the numbers stay as they were saved
                        places: $formData->registrationByRound ? array_map(static fn (RoundPlacesFormData $typed): RoundPlaces => $typed->places(), array_values($typedPlaces)) : [],
                    ) : null,
                    withoutAccount: $formData->withoutAccount,
                    questions: $formData->questions(),
                );

                try {
                    $this->messageBus->dispatch($settings);
                    $this->addFlash('success', $this->translator->trans('competition_registration.flash.settings_saved'));

                    return $this->redirectToRoute('manage_competition_registration', [
                        'competitionId' => $competitionId,
                        ...array_filter([
                            'return' => $request->query->getString('return'),
                            'return_title' => $request->query->getString('return_title'),
                        ], static fn (string $value): bool => $value !== ''),
                    ]);
                } catch (WholeTeamsRegistered $registered) {
                    // Somebody registered a pair or team while the page was open - otherwise the page does not offer it
                    $form->get($formData->registrationManaged ? 'registrationByRound' : 'registrationManaged')
                        ->addError(new FormError($this->translator->trans($registered->translationKey(), $registered->translationParameters())));
                }
            }
        }

        $isPubliclyVisible = $this->isCompetitionPubliclyVisible->check($competitionId);

        // A refused form answers 422 (render() sets it when handed the form itself)
        return $this->render('manage_competition_registration.html.twig', [
            'competition' => $competition,
            'form' => $form,
            'rounds' => array_values($rounds),
            'round_places' => $typedPlaces + array_map(RoundPlacesFormData::saved(...), $rounds),
            'places_error' => $placesError,
            'questions' => array_values($questions),
            'answers' => $questions !== [] ? $this->answersForOrganisers->countAnswered($competitionId) : [],
            'numbers' => $questions !== [] && $competition->registrationManaged ? $this->answersForOrganisers->numbersAt($competitionId) : [],
            'partly_paid' => $competition->registrationByRound ? $this->getRoundRegistrations->countPartlyPaid($competitionId) : 0,
            'counts' => $this->countCompetitionRegistrations->of($competitionId),
            // Switched on, they are asked to choose - the page says how many
            'without_round' => $rounds !== [] && $competition->registrationByRound === false ? $this->countCompetitionRegistrations->goingWithoutRound($competitionId) : 0,
            'is_publicly_visible' => $isPubliclyVisible,
            // A draft (or an edition of a draft series) says so instead of the approval wording
            // (docs/features/organizations/README.md "Drafts") - asked only of an event that is not public
            'is_draft' => $isPubliclyVisible === false && $this->competitionRepository->get($competitionId)->isHiddenAsDraft(),
        ]);
    }

    /**
     * What was typed per round - only rounds of the event that were on the page
     *
     * @param array<string, RegistrationRound> $rounds
     * @return array<string, RoundPlacesFormData> round id => what was typed
     */
    private static function typedPlaces(Request $request, array $rounds): array
    {
        $offered = $request->request->all('round_offered');
        $wholeTeams = $request->request->all('round_whole_teams');
        $units = $request->request->all('round_unit');
        $typed = [];

        foreach ($request->request->all('round_places') as $roundId => $capacity) {
            if (isset($rounds[$roundId]) && is_string($capacity)) {
                $unit = $units[$roundId] ?? null;
                $typed[(string) $roundId] = RoundPlacesFormData::typed(
                    $rounds[$roundId],
                    $capacity,
                    offered: in_array($roundId, $offered, true),
                    wholeTeams: in_array($roundId, $wholeTeams, true),
                    unit: is_string($unit) ? $unit : null,
                );
            }
        }

        return $typed;
    }

    /**
     * The zone of the event's rounds, else of its country (or its series' country) - as a new round's form picks it
     * (AddCompetitionRoundController).
     */
    private function defaultTimezone(string $competitionId): string
    {
        $rounds = $this->getCompetitionRoundsForManagement->ofCompetition($competitionId);

        if ($rounds !== []) {
            return $rounds[array_key_last($rounds)]->timezone;
        }

        $competition = $this->competitionRepository->get($competitionId);

        return RoundTimezone::resolve(null, $competition->locationCountryCode, $competition->series?->locationCountryCode);
    }
}
