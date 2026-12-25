<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\OnlineVenue;

use SpeedPuzzling\Web\Controller\FirstTry\FirstTryConflictsController;
use SpeedPuzzling\Web\Exceptions\CompetitionParticipantNotFound;
use SpeedPuzzling\Web\Exceptions\OnlineCheckInRequestNotFound;
use SpeedPuzzling\Web\Exceptions\VenueAnswerRefused;
use SpeedPuzzling\Web\Exceptions\VenueTogetherNotConfirmed;
use SpeedPuzzling\Web\Message\AnswerVenueCheckInRequest;
use SpeedPuzzling\Web\Results\VenueCheckInAnswer;
use SpeedPuzzling\Web\Security\OnlineRoundsVoter;
use SpeedPuzzling\Web\Services\OnlineVenue\VenueTogetherWords;
use SpeedPuzzling\Web\Services\OnlineRounds\OnlineAccessLight;
use SpeedPuzzling\Web\Services\OnlineVenue\OnlineVenueLiveUpdates;
use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;
use SpeedPuzzling\Web\Value\VenueAnswerRefusal;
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
 * `decision` = `yes` with `participant` = a participant's id or `new` (for "instead of": the person replaced), or `no`;
 * `shown_name` = what a new participant is called when somebody has the typed name already.
 * AnswerVenueCheckInRequest decides under the event's lock. Once committed: the replaced links' cached heartbeat lookups
 * go (OnlineAccessLight::forget()), the waiting page and the event's other attendance views get their signal. A stateless
 * CSRF token; the page's script gets JSON, a plain form a 303 back (AnswersTheHost).
 */
#[IsGranted('IS_AUTHENTICATED_REMEMBERED')]
final class OnlineVenueAnswerController extends AbstractController
{
    use AnswersTheHost;

    public const string CSRF_TOKEN_ID = 'submit';

    /**
     * What a host's answer said when it came without the page's script: a flash of its own ({level, message, at}), shown
     * by the attendance list right above the group it came from, where the 303 lands (ANSWER_PLACE) - base.html.twig never
     * shows it above the page, out of sight
     */
    public const string ANSWER_FLASH = 'venue_answer';
    public const string ANSWER_PLACE = 'venue-answer';

    public function __construct(
        private readonly MessageBusInterface $messageBus,
        private readonly RetrieveLoggedUserProfile $retrieveLoggedUserProfile,
        private readonly OnlineAccessLight $onlineAccessLight,
        private readonly OnlineVenueLiveUpdates $liveUpdates,
        private readonly TranslatorInterface $translator,
        private readonly VenueTogetherWords $togetherWords,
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
        $back = $this->generateUrl('online_venue_attendance', ['competitionId' => $competitionId]) . '#venue-waiting';
        $profile = $this->retrieveLoggedUserProfile->getProfile();

        if ($profile === null || $this->isCsrfTokenValid(self::CSRF_TOKEN_ID, $request->request->getString('_token')) === false) {
            return $this->answerTheHost($request, $back, 'warning', $this->translator->trans('online_venue.attendance.flash.expired'));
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
                shownName: $accept ? $request->request->getString('shown_name') : null,
                withoutPartners: $request->request->getString('with') === 'none',
                partners: $accept ? self::perPartner($request, 'partners') : [],
                partnerNames: $accept ? self::perPartner($request, 'partner_names') : [],
                together: self::togetherConfirmed($request),
            ))->last(HandledStamp::class)?->getResult();
            assert($answer instanceof VenueCheckInAnswer);

            foreach ([...$answer->replacedTokens, ...$answer->changedTokens] as $token) {
                $this->onlineAccessLight->forget($token);
            }

            $this->liveUpdates->checkInAnswered($requestId);
            $this->liveUpdates->attendanceChanged($competitionId);

            $partners = array_values(array_unique(array_merge(...array_column($answer->partners, 'names'))));
            $message = $this->translator->trans(match (true) {
                $accept === false => 'online_venue.attendance.flash.not_let_in',
                $answer->someRoundsStayed => 'online_venue.attendance.flash.let_in_some_rounds',
                $partners !== [] => 'online_venue.attendance.flash.let_in_with',
                default => 'online_venue.attendance.flash.let_in',
            }, ['%name%' => $answer->name, '%partners%' => implode(', ', $partners)]);

            foreach ($answer->leftAlone as $left) {
                $message .= ' ' . $this->translator->trans('online_venue.attendance.flash.left_alone', ['%round%' => $left['round'], '%names%' => implode(', ', $left['names'])]);
            }

            if ($answer->endedRounds !== []) {
                $message .= ' ' . $this->translator->trans('online_venue.attendance.flash.round_over', ['%rounds%' => implode(', ', $answer->endedRounds)]);
            }

            return $this->answerTheHost($request, $back, 'success', $message, $this->answeredCard($accept ? 'in' : 'not_in', $message, $competitionId, $answer->participantId, $answer->name));
        } catch (CompetitionParticipantNotFound) {
            // Named by a page from before somebody took them off the list
            return $this->answerTheHost($request, $back, 'warning', $this->translator->trans('online_venue.attendance.refusal.' . VenueAnswerRefusal::PersonGone->value));
        } catch (HandlerFailedException $failed) {
            $previous = $failed->getPrevious();

            if ($previous instanceof VenueAnswerRefused) {
                return $this->answerTheHost($request, $back, 'warning', $this->translator->trans('online_venue.attendance.refusal.' . $previous->refusal->value));
            }

            if ($previous instanceof VenueTogetherNotConfirmed) {
                return $this->askTheHost($request, $back, $previous, $this->togetherWords);
            }

            if ($previous instanceof OnlineCheckInRequestNotFound) {
                throw $this->createNotFoundException();
            }

            throw $failed;
        }
    }
}
