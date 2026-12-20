<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\OnlineVenue;

use SpeedPuzzling\Web\Controller\FirstTry\FirstTryConflictsController;
use SpeedPuzzling\Web\Exceptions\CompetitionParticipantNotFound;
use SpeedPuzzling\Web\Message\TakeBackVenueCheckIn;
use SpeedPuzzling\Web\Repository\CompetitionParticipantRepository;
use SpeedPuzzling\Web\Security\OnlineRoundsVoter;
use SpeedPuzzling\Web\Services\OnlineRounds\OnlineAccessLight;
use SpeedPuzzling\Web\Services\OnlineVenue\OnlineVenueLiveUpdates;
use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;
use SpeedPuzzling\Web\Value\VenueAnswerRefusal;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\HandledStamp;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * "Take back" in the attendance view (docs/features/online-competitions/venue.md §3): TakeBackVenueCheckIn - the person
 * gets a new link, their check-in empties; once committed the old link's cached heartbeat lookup goes
 * (OnlineAccessLight::forget()), so their open pages stop on the next beat. Confirmed in the page; a stateless CSRF
 * token; JSON for the page's script, else a 303 back (AnswersTheHost).
 */
#[IsGranted('IS_AUTHENTICATED_REMEMBERED')]
final class OnlineVenueTakeBackController extends AbstractController
{
    use AnswersTheHost;

    public function __construct(
        private readonly MessageBusInterface $messageBus,
        private readonly CompetitionParticipantRepository $participantRepository,
        private readonly RetrieveLoggedUserProfile $retrieveLoggedUserProfile,
        private readonly OnlineAccessLight $onlineAccessLight,
        private readonly OnlineVenueLiveUpdates $liveUpdates,
        private readonly TranslatorInterface $translator,
    ) {
    }

    #[Route(
        path: [
            'cs' => '/online-souteze/{competitionId}/prichody/zpet/{participantId}',
            'en' => '/en/online-competitions/{competitionId}/attendance/take-back/{participantId}',
            'es' => '/es/online-competitions/{competitionId}/attendance/take-back/{participantId}',
            'ja' => '/ja/online-competitions/{competitionId}/attendance/take-back/{participantId}',
            'fr' => '/fr/online-competitions/{competitionId}/attendance/take-back/{participantId}',
            'de' => '/de/online-competitions/{competitionId}/attendance/take-back/{participantId}',
        ],
        name: 'online_venue_take_back',
        requirements: [
            'competitionId' => FirstTryConflictsController::ID_REQUIREMENT,
            'participantId' => FirstTryConflictsController::ID_REQUIREMENT,
        ],
        methods: ['POST'],
    )]
    public function __invoke(Request $request, string $competitionId, string $participantId): Response
    {
        $this->denyAccessUnlessGranted(OnlineRoundsVoter::ONLINE_ROUNDS_MANAGE, $competitionId);
        $back = $this->generateUrl('online_venue_attendance', ['competitionId' => $competitionId]);
        $profile = $this->retrieveLoggedUserProfile->getProfile();

        if ($profile === null || $this->isCsrfTokenValid(OnlineVenueAnswerController::CSRF_TOKEN_ID, $request->request->getString('_token')) === false) {
            return $this->answerTheHost($request, $back, 'warning', $this->translator->trans('online_venue.attendance.flash.expired'));
        }

        try {
            $changed = $this->messageBus->dispatch(new TakeBackVenueCheckIn($competitionId, $participantId, $profile->playerId))->last(HandledStamp::class)?->getResult();
        } catch (CompetitionParticipantNotFound) {
            // A page from before somebody took them off the list
            return $this->answerTheHost($request, $back, 'warning', $this->translator->trans('online_venue.attendance.refusal.' . VenueAnswerRefusal::PersonGone->value));
        }

        foreach (is_array($changed) ? array_filter($changed, is_string(...)) : [] as $token) {
            $this->onlineAccessLight->forget($token);
        }

        $this->liveUpdates->attendanceChanged($competitionId);

        $message = $this->translator->trans('online_venue.attendance.flash.taken_back', ['%name%' => $this->participantRepository->get($participantId)->name]);

        return $this->answerTheHost($request, $back, 'success', $message, $this->answeredCard('taken_back', $message, $competitionId));
    }
}
