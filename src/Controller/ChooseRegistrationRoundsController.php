<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller;

use SpeedPuzzling\Web\Controller\FirstTry\FirstTryConflictsController;
use SpeedPuzzling\Web\Exceptions\CompetitionNotFound;
use SpeedPuzzling\Web\Exceptions\RegistrationAnswersMissing;
use SpeedPuzzling\Web\Exceptions\RegistrationNotOpen;
use SpeedPuzzling\Web\Exceptions\RoundRegistrationRefused;
use SpeedPuzzling\Web\Message\ChooseRegistrationRounds;
use SpeedPuzzling\Web\Query\GetCompetitionEvents;
use SpeedPuzzling\Web\Query\GetEventAttendance;
use SpeedPuzzling\Web\Query\IsCompetitionPubliclyVisible;
use SpeedPuzzling\Web\Results\RoundChoicePlan;
use SpeedPuzzling\Web\Services\CompetitionDetailUrl;
use SpeedPuzzling\Web\Services\ParticipantsSheetLiveUpdates;
use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;
use SpeedPuzzling\Web\Value\RegistrationAnswerRefusal;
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
 * what is ticked, given back only what it showed and is not ticked - a round the organiser added meanwhile stays.
 */
#[IsGranted('IS_AUTHENTICATED_REMEMBERED')]
final class ChooseRegistrationRoundsController extends AbstractController
{
    /** Per event - a token of one event registers nowhere else */
    public const string CSRF_PREFIX = 'choose-rounds-';

    public function __construct(
        private readonly GetCompetitionEvents $getCompetitionEvents,
        private readonly GetEventAttendance $getEventAttendance,
        private readonly IsCompetitionPubliclyVisible $isCompetitionPubliclyVisible,
        private readonly CompetitionDetailUrl $competitionDetailUrl,
        private readonly RetrieveLoggedUserProfile $retrieveLoggedUserProfile,
        private readonly ParticipantsSheetLiveUpdates $sheetLiveUpdates,
        private readonly MessageBusInterface $messageBus,
        private readonly TranslatorInterface $translator,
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
        $answers = RegistrationAnswers::fromRequest($request);

        if ($request->isMethod('POST')) {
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

        if ($refusal === null && $missing === [] && $registration->choice->canChange($registration->isOpen()) === false) {
            return $this->redirect($competitionUrl . '#registration');
        }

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
            'not_on_list' => $notOnTheList,
            // What was ticked stays ticked after a refusal
            'ticked' => match (true) {
                $request->isMethod('POST') => self::ids($request, 'rounds'),
                default => $registration->choice->tickedFirst(),
            },
            'division_id' => $request->request->getString('division'),
            'csrf_id' => self::CSRF_PREFIX . $competitionId,
        ], $refusal !== null || $missing !== [] ? new Response(status: Response::HTTP_UNPROCESSABLE_ENTITY) : null);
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

        try {
            $plan = $this->messageBus->dispatch(new ChooseRegistrationRounds(
                competitionId: $competitionId,
                playerId: $playerId,
                addRoundIds: $ticked,
                cancelRoundIds: array_values(array_diff(self::ids($request, 'had'), $ticked)),
                divisionId: $request->request->getString('division'),
                releasedPayments: $request->request->getBoolean('release_paid') ? self::ids($request, 'paid') : [],
                notOnTheList: $request->request->getBoolean('not_on_list'),
                answers: $answers,
            ))->last(HandledStamp::class)?->getResult();
        } catch (RoundRegistrationRefused $refused) {
            return $refused->refusal === RoundRegistrationRefusal::NotByRound
                ? 'competition_registration.flash.form_expired'
                : 'round_registration.refusal.' . $refused->refusal->value;
        } catch (RegistrationAnswersMissing $e) {
            $missing = RegistrationAnswerRefusal::messages($e->refusals);

            return null;
        } catch (HandlerFailedException $e) {
            $notOpen = $e->getPrevious();

            return $notOpen instanceof RegistrationNotOpen
                ? 'competition_registration.flash.not_open.' . $notOpen->availability->value
                : throw $e;
        }

        assert($plan instanceof RoundChoicePlan);
        $this->sheetLiveUpdates->changedAfterResponse($competitionId);

        $this->addFlash('success', $this->result($plan));

        return null;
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
