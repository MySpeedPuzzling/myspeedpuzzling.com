<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\OnlineVenue;

use SpeedPuzzling\Web\Controller\FirstTry\FirstTryConflictsController;
use SpeedPuzzling\Web\Exceptions\CompetitionParticipantNotFound;
use SpeedPuzzling\Web\Exceptions\OnlineCheckInRequestNotFound;
use SpeedPuzzling\Web\Exceptions\VenueAnswerRefused;
use SpeedPuzzling\Web\Message\AnswerVenueCheckInRequest;
use SpeedPuzzling\Web\Results\VenueCheckInAnswer;
use SpeedPuzzling\Web\Security\OnlineRoundsVoter;
use SpeedPuzzling\Web\Services\OnlineRounds\OnlineAccessLight;
use SpeedPuzzling\Web\Services\OnlineVenue\OnlineVenueLiveUpdates;
use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;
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
 * A host answers a waiting check-in from the attendance view (docs/features/online-competitions/venue.md §3):
 * `decision` = `yes` with `participant` = a participant's id or `new` (for "instead of": the person replaced), or `no`.
 * AnswerVenueCheckInRequest decides under the event's lock. Once committed: the replaced links' cached heartbeat lookups
 * go (OnlineAccessLight::forget()), the waiting page and the event's other attendance views get their signal. A stateless
 * CSRF token; always a 303 back to the attendance view.
 */
#[IsGranted('IS_AUTHENTICATED_REMEMBERED')]
final class OnlineVenueAnswerController extends AbstractController
{
    public const string CSRF_TOKEN_ID = 'submit';

    public function __construct(
        private readonly MessageBusInterface $messageBus,
        private readonly RetrieveLoggedUserProfile $retrieveLoggedUserProfile,
        private readonly OnlineAccessLight $onlineAccessLight,
        private readonly OnlineVenueLiveUpdates $liveUpdates,
        private readonly TranslatorInterface $translator,
    ) {
    }

    #[Route(
        path: [
            'cs' => '/online-souteze/{competitionId}/prichody/{requestId}',
            'en' => '/en/online-competitions/{competitionId}/attendance/{requestId}',
            'es' => '/es/online-competitions/{competitionId}/attendance/{requestId}',
            'ja' => '/ja/online-competitions/{competitionId}/attendance/{requestId}',
            'fr' => '/fr/online-competitions/{competitionId}/attendance/{requestId}',
            'de' => '/de/online-competitions/{competitionId}/attendance/{requestId}',
        ],
        name: 'online_venue_answer',
        requirements: [
            'competitionId' => FirstTryConflictsController::ID_REQUIREMENT,
            'requestId' => FirstTryConflictsController::ID_REQUIREMENT,
        ],
        methods: ['POST'],
    )]
    public function __invoke(Request $request, string $competitionId, string $requestId): Response
    {
        $this->denyAccessUnlessGranted(OnlineRoundsVoter::ONLINE_ROUNDS_MANAGE, $competitionId);
        $back = $this->generateUrl('online_venue_attendance', ['competitionId' => $competitionId]);
        $profile = $this->retrieveLoggedUserProfile->getProfile();

        if ($profile === null || $this->isCsrfTokenValid(self::CSRF_TOKEN_ID, $request->request->getString('_token')) === false) {
            $this->addFlash('warning', $this->translator->trans('online_venue.attendance.flash.expired'));

            return $this->redirect($back, Response::HTTP_SEE_OTHER);
        }

        $accept = $request->request->getString('decision') === 'yes';
        $participant = $request->request->getString('participant');

        try {
            $answer = $this->messageBus->dispatch(new AnswerVenueCheckInRequest(
                competitionId: $competitionId,
                requestId: $requestId,
                actingPlayerId: $profile->playerId,
                accept: $accept,
                participantId: $accept && $participant !== '' && $participant !== 'new' ? $participant : null,
                asNewPerson: $accept && $participant === 'new',
                roundIds: $accept ? array_values(array_filter($request->request->all('rounds'), is_string(...))) : [],
            ))->last(HandledStamp::class)?->getResult();
            assert($answer instanceof VenueCheckInAnswer);

            foreach ($answer->replacedTokens as $token) {
                $this->onlineAccessLight->forget($token);
            }

            $this->liveUpdates->checkInAnswered($requestId);
            $this->liveUpdates->attendanceChanged($competitionId);
            $this->addFlash('success', $this->translator->trans(match (true) {
                $accept === false => 'online_venue.attendance.flash.not_let_in',
                $answer->someRoundsStayed => 'online_venue.attendance.flash.let_in_some_rounds',
                default => 'online_venue.attendance.flash.let_in',
            }));
        } catch (HandlerFailedException $failed) {
            $previous = $failed->getPrevious();

            if ($previous instanceof VenueAnswerRefused) {
                $this->addFlash('warning', $this->translator->trans('online_venue.attendance.refusal.' . $previous->refusal->value));
            } elseif ($previous instanceof OnlineCheckInRequestNotFound || $previous instanceof CompetitionParticipantNotFound) {
                throw $this->createNotFoundException();
            } else {
                throw $failed;
            }
        }

        return $this->redirect($back . '#venue-waiting', Response::HTTP_SEE_OTHER);
    }
}
