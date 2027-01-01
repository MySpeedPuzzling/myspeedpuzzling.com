<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller;

use SpeedPuzzling\Web\Controller\FirstTry\FirstTryConflictsController;
use SpeedPuzzling\Web\Exceptions\CompetitionNotFound;
use SpeedPuzzling\Web\Exceptions\RegistrationAnswersMissing;
use SpeedPuzzling\Web\Exceptions\RegistrationNotOpen;
use SpeedPuzzling\Web\Exceptions\RoundRegistrationRefused;
use SpeedPuzzling\Web\Exceptions\WholeTeamRefused;
use SpeedPuzzling\Web\Message\ChangeRegistrationPhone;
use SpeedPuzzling\Web\Message\ChooseRegistrationRounds;
use SpeedPuzzling\Web\Query\GetCompetitionEvents;
use SpeedPuzzling\Web\Query\GetEventAttendance;
use SpeedPuzzling\Web\Query\GetOwnWholeTeams;
use SpeedPuzzling\Web\Query\GetRegistrationPhones;
use SpeedPuzzling\Web\Query\GetRegistrationQuestions;
use SpeedPuzzling\Web\Query\IsCompetitionPubliclyVisible;
use SpeedPuzzling\Web\Results\CompetitionEvent;
use SpeedPuzzling\Web\Results\RegistrationQuestionForm;
use SpeedPuzzling\Web\Results\WholeTeamForm;
use SpeedPuzzling\Web\Results\RoundChoicePlan;
use SpeedPuzzling\Web\Services\CompetitionDetailUrl;
use SpeedPuzzling\Web\Services\ParticipantsSheetLiveUpdates;
use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;
use SpeedPuzzling\Web\Services\WholeTeamPages;
use SpeedPuzzling\Web\Services\WholeTeamsGivenBack;
use SpeedPuzzling\Web\Value\RegistrationAnswers;
use SpeedPuzzling\Web\Value\RoundRegistrationRefusal;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Messenger\Exception\HandlerFailedException;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\HandledStamp;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * "Choose your rounds" (docs/features/competitions-management/registration.md "Per round"): a first registration and
 * every later change of it. The form sends the ticked rounds and the ones it showed as the player's (`had`): added is
 * what is ticked, given back only what it showed and is not ticked - a round the organiser added meanwhile stays. Once
 * registered, the phone number is changed by a form of its own (`action=phone`).
 */
#[IsGranted('IS_AUTHENTICATED_REMEMBERED')]
final class ChooseRegistrationRoundsController extends AbstractController
{
    /** Per event - a token of one event registers nowhere else */
    public const string CSRF_PREFIX = 'choose-rounds-';

    public function __construct(
        private readonly GetCompetitionEvents $getCompetitionEvents,
        private readonly GetEventAttendance $getEventAttendance,
        private readonly GetRegistrationPhones $getRegistrationPhones,
        private readonly IsCompetitionPubliclyVisible $isCompetitionPubliclyVisible,
        private readonly CompetitionDetailUrl $competitionDetailUrl,
        private readonly RetrieveLoggedUserProfile $retrieveLoggedUserProfile,
        private readonly ParticipantsSheetLiveUpdates $sheetLiveUpdates,
        private readonly MessageBusInterface $messageBus,
        private readonly TranslatorInterface $translator,
        private readonly GetRegistrationQuestions $getRegistrationQuestions,
        private readonly GetOwnWholeTeams $getOwnWholeTeams,
        private readonly WholeTeamPages $wholeTeamPages,
        private readonly WholeTeamsGivenBack $wholeTeamsGivenBack,
    ) {
    }

    #[Route(
        path: [
            'cs' => '/vyber-kol/{competitionId}',
            'en' => '/en/choose-rounds/{competitionId}',
            'es' => '/es/choose-rounds/{competitionId}',
            'ja' => '/ja/choose-rounds/{competitionId}',
            'fr' => '/fr/choose-rounds/{competitionId}',
            'de' => '/de/choose-rounds/{competitionId}',
        ],
        name: 'choose_registration_rounds',
        requirements: ['competitionId' => FirstTryConflictsController::ID_REQUIREMENT],
    )]
    public function __invoke(string $competitionId, Request $request): Response
    {
        if ($this->isCompetitionPubliclyVisible->check($competitionId) === false) {
            throw new CompetitionNotFound();
        }

        $competition = $this->getCompetitionEvents->byId($competitionId);
        $competitionUrl = $this->competitionDetailUrl->of($competitionId);
        $profile = $this->retrieveLoggedUserProfile->getProfile();

        if ($profile === null || $competition->registrationByRound === false) {
            return $this->redirect($competitionUrl);
        }

        $refusal = null;
        $missing = [];
        $phoneError = null;
        $answers = RegistrationAnswers::fromRequest($request);
        $changesPhone = $request->isMethod('POST') && $request->request->getString('action') === 'phone';

        if ($changesPhone && $this->isCsrfTokenValid(self::CSRF_PREFIX . $competitionId, $request->request->getString('_token'))) {
            $phoneError = $this->changePhone($competitionId, $profile->playerId, $request);

            if ($phoneError === null) {
                return $this->redirectToRoute('choose_registration_rounds', ['competitionId' => $competitionId], Response::HTTP_SEE_OTHER);
            }
        } elseif ($changesPhone) {
            $refusal = 'competition_registration.flash.form_expired';
        } elseif ($request->isMethod('POST')) {
            $refusal = $this->isCsrfTokenValid(self::CSRF_PREFIX . $competitionId, $request->request->getString('_token'))
                ? $this->choose($competitionId, $profile->playerId, $request, $answers, $missing)
                : 'competition_registration.flash.form_expired';

            if ($refusal === null && $missing === []) {
                return $this->redirect($competitionUrl . '#registration', Response::HTTP_SEE_OTHER);
            }
        }

        $registration = $this->getEventAttendance->forEvent($competition, $profile->playerId, true)->registration;
        assert($registration !== null && $registration->choice !== null);

        // "Not on the list?" of the join page: they register themselves, not the name they are connected to
        $notOnTheList = ($request->query->getBoolean('not_on_list') || $request->request->getBoolean('not_on_list'))
            && $registration->isRegistered()
            && $registration->playerSelfJoined === false;

        if ($notOnTheList) {
            $registration = $registration->ofSomebodyNew();
            assert($registration->choice !== null);
        }

        if ($refusal === null && $missing === [] && $phoneError === null && $registration->choice->canChange($registration->isOpen()) === false) {
            return $this->redirect($competitionUrl . '#registration');
        }

        // What was ticked stays ticked after a refusal
        $ticked = $request->isMethod('POST') && $changesPhone === false ? self::ids($request, 'rounds') : $registration->choice->tickedFirst();

        return $this->render('choose_registration_rounds.html.twig', [
            'competition' => $competition,
            'competition_url' => $competitionUrl,
            'profile' => $profile,
            'registration' => $registration,
            'choice' => $registration->choice,
            'refusal' => $refusal,
            'questions' => $registration->isFirstTime() ? $competition->registrationQuestions : null,
            'answers' => $answers,
            'missing' => $missing,
            'own_phone' => $registration->isFirstTime() ? null : $this->ownPhone($competition, $profile->playerId, $changesPhone ? $request : null, $phoneError),
            'phone_sent' => $changesPhone,
            'not_on_list' => $notOnTheList,
            'ticked' => $ticked,
            'own_questions' => $registration->isOpen() ? RegistrationQuestionForm::ofRegistration(
                $registration->ownQuestions ?? $this->getRegistrationQuestions->forSomebodyNew($competition),
                $answers->ownAnswers,
                $missing,
                $registration->choice->listedIds(),
                $ticked,
                choosesRounds: true,
            ) : null,
            'whole_teams' => $registration->choice->leadsAWholeTeam() ? $this->getOwnWholeTeams->ofPlayer($competitionId, $profile->playerId) : [],
            'own_teams' => $registration->isOpen() ? WholeTeamForm::of($registration->choice, $answers->teams, $missing, $ticked) : null,
            'division_id' => $request->request->getString('division'),
            'csrf_id' => self::CSRF_PREFIX . $competitionId,
        ], $refusal !== null || $missing !== [] || $phoneError !== null ? new Response(status: Response::HTTP_UNPROCESSABLE_ENTITY) : null);
    }

    /**
     * @param array<string, string> $missing
     * @param-out array<string, string> $missing field => translation key of an answer the organiser asks for: nothing changed
     *
     * @return null|string the translation key of why nothing changed, null when it did or an answer is missing
     */
    private function choose(string $competitionId, string $playerId, Request $request, RegistrationAnswers $answers, array &$missing): null|string
    {
        $ticked = self::ids($request, 'rounds');
        $page = $this->wholeTeamPages->ofAccount($competitionId, $playerId);

        try {
            $endings = $this->wholeTeamsGivenBack->read($request, $page, array_values(array_diff(self::ids($request, 'had'), $ticked)));
            $plan = $this->messageBus->dispatch(new ChooseRegistrationRounds(
                competitionId: $competitionId,
                playerId: $playerId,
                addRoundIds: $ticked,
                cancelRoundIds: $endings->cancelRoundIds,
                divisionId: $request->request->getString('division'),
                releasedPayments: $request->request->getBoolean('release_paid') ? self::ids($request, 'paid') : [],
                notOnTheList: $request->request->getBoolean('not_on_list'),
                answers: $answers,
            ))->last(HandledStamp::class)?->getResult();
            $isHandedOver = $this->wholeTeamsGivenBack->handOver($page, $endings);
        } catch (WholeTeamRefused $refused) {
            return $refused->refusal->message();
        } catch (RoundRegistrationRefused $refused) {
            return $refused->refusal === RoundRegistrationRefusal::NotByRound
                ? 'competition_registration.flash.form_expired'
                : 'round_registration.refusal.' . $refused->refusal->value;
        } catch (RegistrationAnswersMissing $e) {
            $missing = $e->messages();

            return null;
        } catch (HandlerFailedException $e) {
            $notOpen = $e->getPrevious();

            return $notOpen instanceof RegistrationNotOpen
                ? 'competition_registration.flash.not_open.' . $notOpen->availability->value
                : throw $e;
        }

        assert($plan instanceof RoundChoicePlan);
        $this->sheetLiveUpdates->changedAfterResponse($competitionId);

        if ($isHandedOver === false) {
            $this->addFlash('warning', $this->translator->trans('whole_team.end.stayed'));

            return null;
        }

        // Counted before they left the pair or team they handed over
        $this->addFlash('success', $endings->handedOver !== [] ? $this->translator->trans('round_registration.flash.saved') : $this->result($plan));

        return null;
    }

    /**
     * @return null|string the translation key of what is wrong with the number, null when it was saved
     */
    private function changePhone(string $competitionId, string $playerId, Request $request): null|string
    {
        try {
            $this->messageBus->dispatch(new ChangeRegistrationPhone(
                competitionId: $competitionId,
                playerId: $playerId,
                phone: $request->request->getString('phone'),
                shownPhone: $request->request->getString('had_phone'),
            ));
        } catch (RegistrationAnswersMissing $e) {
            return array_first($e->messages());
        }

        $this->sheetLiveUpdates->changedAfterResponse($competitionId);
        $this->addFlash('success', $this->translator->trans('registration_phone.saved'));

        return null;
    }

    /**
     * The number they gave, or may give now
     *
     * @param null|Request $typed what was sent and not saved
     *
     * @return null|array{value: string, had: string, error: null|string} null = the event asks for none and has none of theirs
     */
    private function ownPhone(CompetitionEvent $competition, string $playerId, null|Request $typed, null|string $error): null|array
    {
        $phone = $this->getRegistrationPhones->ofPlayer($competition->id, $playerId);

        return match (true) {
            $typed !== null => ['value' => $typed->request->getString('phone'), 'had' => $typed->request->getString('had_phone'), 'error' => $error],
            $phone !== null || $competition->registrationQuestions->asksForPhone() => ['value' => $phone ?? '', 'had' => $phone ?? '', 'error' => null],
            default => null,
        };
    }

    /** What the person has now, not only what changed */
    private function result(RoundChoicePlan $plan): string
    {
        if ($plan->leavesNothing()) {
            return $this->translator->trans('flashes.competition_leave_success');
        }

        $result = match (true) {
            $plan->placesCount > 0 && $plan->waitsCount > 0 => $this->translator->trans('round_registration.flash.saved_both', ['%count%' => $plan->placesCount, '%waits%' => $plan->waitsCount]),
            $plan->waitsCount > 0 => $this->translator->trans('round_registration.flash.saved_waits', ['%count%' => $plan->waitsCount]),
            $plan->placesCount > 0 => $this->translator->trans('round_registration.flash.saved_places', ['%count%' => $plan->placesCount]),
            // Only rounds that are over are left
            default => $this->translator->trans('round_registration.flash.saved'),
        };

        return $plan->waiting() !== [] ? $result . ' ' . $this->translator->trans('round_registration.flash.waits_email') : $result;
    }

    /**
     * @return list<string>
     */
    private static function ids(Request $request, string $field): array
    {
        return array_values(array_map(
            strtolower(...),
            array_filter($request->request->all($field), is_string(...)),
        ));
    }
}
