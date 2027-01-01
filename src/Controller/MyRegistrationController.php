<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller;

use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Controller\FirstTry\FirstTryConflictsController;
use SpeedPuzzling\Web\Exceptions\CompetitionNotFound;
use SpeedPuzzling\Web\Exceptions\CompetitionParticipantNotFound;
use SpeedPuzzling\Web\Exceptions\RegistrationAnswersClosed;
use SpeedPuzzling\Web\Exceptions\RegistrationAnswersMissing;
use SpeedPuzzling\Web\Message\ChangeRegistrationAnswers;
use SpeedPuzzling\Web\Query\GetCompetitionEvents;
use SpeedPuzzling\Web\Query\GetEventAttendance;
use SpeedPuzzling\Web\Query\GetNamedTeammates;
use SpeedPuzzling\Web\Query\GetOwnWholeTeams;
use SpeedPuzzling\Web\Query\GetPersonsTeams;
use SpeedPuzzling\Web\Query\GetRegistrationRounds;
use SpeedPuzzling\Web\Results\RegistrationChangeWindow;
use SpeedPuzzling\Web\Query\IsCompetitionPubliclyVisible;
use SpeedPuzzling\Web\Results\OwnRegistrationAnswers;
use SpeedPuzzling\Web\Services\Calendar\OwnEventCalendars;
use SpeedPuzzling\Web\Services\CompetitionDetailUrl;
use SpeedPuzzling\Web\Services\OrganisersContactUrl;
use SpeedPuzzling\Web\Services\ParticipantsSheetLiveUpdates;
use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;
use SpeedPuzzling\Web\Services\WholeTeamPages;
use SpeedPuzzling\Web\Value\RegistrationOwnAnswers;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * "Your registration" of somebody registered with their account (docs/features/competitions-management/registration.md "Own
 * questions"): their place or wait, their rounds, their pair or team and what is to pay, the way to change or cancel it until
 * the event begins, their answers to the organiser's own questions and whom to write to. Who is not registered yet but was named as a
 * teammate finds here by whom, and the way to register. Always there, afterwards to read. Without an account the
 * personal link is that page (GuestRegistrationLinkController).
 */
#[IsGranted('IS_AUTHENTICATED_REMEMBERED')]
final class MyRegistrationController extends AbstractController
{
    /** Per event - a token of one event changes nothing at another */
    public const string CSRF_PREFIX = 'registration-answers-';
    /** What the page showed: only what they changed is written */
    public const string SHOWN_FIELD = 'had_own';

    public function __construct(
        private readonly GetCompetitionEvents $getCompetitionEvents,
        private readonly GetEventAttendance $getEventAttendance,
        private readonly GetPersonsTeams $getPersonsTeams,
        private readonly GetNamedTeammates $getNamedTeammates,
        private readonly GetRegistrationRounds $getRegistrationRounds,
        private readonly ClockInterface $clock,
        private readonly IsCompetitionPubliclyVisible $isCompetitionPubliclyVisible,
        private readonly CompetitionDetailUrl $competitionDetailUrl,
        private readonly OrganisersContactUrl $organisersContactUrl,
        private readonly RetrieveLoggedUserProfile $retrieveLoggedUserProfile,
        private readonly MessageBusInterface $messageBus,
        private readonly TranslatorInterface $translator,
        private readonly ParticipantsSheetLiveUpdates $sheetLiveUpdates,
        private readonly OwnEventCalendars $ownEventCalendars,
        private readonly GetOwnWholeTeams $getOwnWholeTeams,
        private readonly WholeTeamPages $wholeTeamPages,
    ) {
    }

    #[Route(
        path: [
            'cs' => '/moje-registrace/{competitionId}',
            'en' => '/en/my-registration/{competitionId}',
            'es' => '/es/my-registration/{competitionId}',
            'ja' => '/ja/my-registration/{competitionId}',
            'fr' => '/fr/my-registration/{competitionId}',
            'de' => '/de/my-registration/{competitionId}',
        ],
        name: 'my_registration',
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

        if ($profile === null || $competition->registrationManaged === false) {
            return $this->redirect($competitionUrl);
        }

        $typed = null;
        $shown = null;
        $errors = [];

        if ($request->isMethod('POST')) {
            $typed = RegistrationOwnAnswers::fromRequest($request);
            $shown = RegistrationOwnAnswers::fromRequest($request, self::SHOWN_FIELD);
            $errors = $this->isCsrfTokenValid(self::CSRF_PREFIX . $competitionId, $request->request->getString('_token'))
                ? $this->change($competitionId, $profile->playerId, $typed, $shown)
                : ['form' => 'competition_registration.flash.form_expired'];

            if ($errors === []) {
                $this->sheetLiveUpdates->changedAfterResponse($competitionId);
                $this->addFlash('success', $this->translator->trans('registration_answers.saved'));

                return $this->redirectToRoute('my_registration', ['competitionId' => $competitionId], Response::HTTP_SEE_OTHER);
            }
        }

        $attendance = $this->getEventAttendance->forEvent($competition, $profile->playerId, true);
        $registration = $attendance->registration;

        $namedBy = $competition->asksOwnRegistrationQuestions() ? $this->getNamedTeammates->whoNamed($competitionId, $profile->playerId) : [];
        $isRegistered = $registration !== null && $registration->isFirstTime() === false;

        if ($registration === null || ($isRegistered === false && $namedBy === [])) {
            // Not registered, or no round of theirs yet - and nobody named them either
            return $this->redirect($competitionUrl . '#registration', $request->isMethod('POST') ? Response::HTTP_SEE_OTHER : Response::HTTP_FOUND);
        }

        // Without a question about them there is nothing to be refused
        $answers = $isRegistered ? OwnRegistrationAnswers::of($competition, $registration, $typed, $shown, $errors) : null;

        $rounds = $registration->choice->rounds ?? $this->getRegistrationRounds->ofCompetition($competitionId);

        $response = $this->render('my_registration.html.twig', [
            'competition' => $competition,
            'competition_url' => $competitionUrl,
            'attendance' => $attendance,
            'own_calendar' => $isRegistered ? $this->ownEventCalendars->onPage($competitionId, $profile->playerId, $attendance, true, $competition->isOnline, false) : null,
            'registration' => $registration,
            'is_registered' => $isRegistered,
            'named_by' => $namedBy,
            'change' => RegistrationChangeWindow::of($registration, $competition, $rounds, $this->clock->now()),
            'first_round' => array_first($rounds),
            'teams' => $this->getPersonsTeams->ofPlayer($competitionId, $profile->playerId),
            'whole_teams' => $registration->choice?->hasWholeTeams() === true ? $this->getOwnWholeTeams->ofPlayer($competitionId, $profile->playerId) : [],
            'whole_team_page' => $this->wholeTeamPages->ofAccount($competitionId, $profile->playerId),
            'answers' => $answers,
            'contact_url' => $this->organisersContactUrl->of($competition),
            'known_contact_url' => $this->organisersContactUrl->known($competition),
            'errors' => $errors,
            'csrf_id' => self::CSRF_PREFIX . $competitionId,
        ], $errors !== [] ? new Response(status: Response::HTTP_UNPROCESSABLE_ENTITY) : null);
        // Names of others stand here: nothing of it stays in the service worker's pages
        $response->headers->set('Cache-Control', 'no-store, private');

        return $response;
    }

    /**
     * @return array<string, string> field => translation key; empty = saved
     */
    private function change(string $competitionId, string $playerId, RegistrationOwnAnswers $typed, RegistrationOwnAnswers $shown): array
    {
        try {
            $this->messageBus->dispatch(new ChangeRegistrationAnswers($competitionId, $playerId, $typed, $shown));
        } catch (RegistrationAnswersMissing $missing) {
            return $missing->messages();
        } catch (RegistrationAnswersClosed) {
            return ['form' => 'registration_answers.closed_meanwhile'];
        } catch (CompetitionParticipantNotFound) {
            // Cancelled in another window: the page leads to the event, where the card says so
            return ['form' => 'competition_registration.flash.form_expired'];
        }

        return [];
    }
}
