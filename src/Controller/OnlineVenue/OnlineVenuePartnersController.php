<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\OnlineVenue;

use SpeedPuzzling\Web\Controller\FirstTry\FirstTryConflictsController;
use SpeedPuzzling\Web\Exceptions\CompetitionParticipantNotFound;
use SpeedPuzzling\Web\Exceptions\OnlineCheckInRequestNotFound;
use SpeedPuzzling\Web\Exceptions\VenueAnswerRefused;
use SpeedPuzzling\Web\Exceptions\VenueTogetherNotConfirmed;
use SpeedPuzzling\Web\Message\ConfirmVenuePartners;
use SpeedPuzzling\Web\Results\VenueCheckInAnswer;
use SpeedPuzzling\Web\Security\OnlineRoundsVoter;
use SpeedPuzzling\Web\Services\OnlineVenue\VenueTogetherWords;
use SpeedPuzzling\Web\Services\OnlineRounds\OnlineAccessLight;
use SpeedPuzzling\Web\Services\OnlineVenue\OnlineVenueLiveUpdates;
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
 * A host says who the partners of somebody are who is in already (docs/features/online-competitions/venue-parts.md §9):
 * `decision` = `yes` with `partners[round][place]` (a button of its own where one name is asked) or `no`.
 * ConfirmVenuePartners decides under the event's lock. Once committed the changed links' cached heartbeat lookups go and
 * the event's other attendance views get their signal. Answers like a check-in's answer (OnlineVenueAnswerController).
 */
#[IsGranted('IS_AUTHENTICATED_REMEMBERED')]
final class OnlineVenuePartnersController extends AbstractController
{
    use AnswersTheHost;

    public function __construct(
        private readonly MessageBusInterface $messageBus,
        private readonly OnlineAccessLight $onlineAccessLight,
        private readonly OnlineVenueLiveUpdates $liveUpdates,
        private readonly TranslatorInterface $translator,
        private readonly VenueTogetherWords $togetherWords,
    ) {
    }

    #[Route(
        path: [
            'cs' => '/online-souteze/{competitionId}/prichody/{requestId}/partneri',
            'en' => '/en/online-competitions/{competitionId}/attendance/{requestId}/partners',
            'es' => '/es/online-competitions/{competitionId}/attendance/{requestId}/partners',
            'ja' => '/ja/online-competitions/{competitionId}/attendance/{requestId}/partners',
            'fr' => '/fr/online-competitions/{competitionId}/attendance/{requestId}/partners',
            'de' => '/de/online-competitions/{competitionId}/attendance/{requestId}/partners',
        ],
        name: 'online_venue_partners',
        requirements: [
            'competitionId' => FirstTryConflictsController::ID_REQUIREMENT,
            'requestId' => FirstTryConflictsController::ID_REQUIREMENT,
        ],
        methods: ['POST'],
    )]
    public function __invoke(Request $request, string $competitionId, string $requestId): Response
    {
        $this->denyAccessUnlessGranted(OnlineRoundsVoter::ONLINE_ROUNDS_MANAGE, $competitionId);
        $back = $this->generateUrl('online_venue_attendance', ['competitionId' => $competitionId]) . '#venue-partners';

        if ($this->isCsrfTokenValid(OnlineVenueAnswerController::CSRF_TOKEN_ID, $request->request->getString('_token')) === false) {
            return $this->answerTheHost($request, $back, 'warning', $this->translator->trans('online_venue.attendance.flash.expired'));
        }

        $accept = $request->request->getString('decision') === 'yes';
        $roundIds = array_values(array_map(strtolower(...), array_filter($request->request->all('rounds'), is_string(...))));

        try {
            $answer = $this->messageBus->dispatch(new ConfirmVenuePartners(
                competitionId: $competitionId,
                requestId: $requestId,
                accept: $accept,
                partners: $accept ? self::perPartner($request, 'partners') : [],
                partnerNames: $accept ? self::perPartner($request, 'partner_names') : [],
                // None named: a page from before it said which - all that waits
                roundIds: $roundIds === [] ? null : $roundIds,
                together: self::togetherConfirmed($request),
            ))->last(HandledStamp::class)?->getResult();
            assert($answer instanceof VenueCheckInAnswer);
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

        foreach ($answer->changedTokens as $token) {
            $this->onlineAccessLight->forget($token);
        }

        $this->liveUpdates->attendanceChanged($competitionId);

        $partners = array_values(array_unique(array_merge(...array_column($answer->partners, 'names'))));
        $said = [];

        if ($partners !== []) {
            $said[] = $this->translator->trans('online_venue.attendance.flash.partners_confirmed', ['%name%' => $answer->name, '%partners%' => implode(', ', $partners)]);
        } elseif ($answer->stays !== []) {
            $said[] = $this->translator->trans('online_venue.attendance.flash.stays', ['%name%' => $answer->name, '%partners%' => implode(', ', $answer->stays)]);
        } elseif ($answer->endedRounds === []) {
            $said[] = $this->translator->trans('online_venue.attendance.flash.no_partner', ['%name%' => $answer->name]);
        }

        foreach ($answer->leftAlone as $left) {
            $said[] = $this->translator->trans('online_venue.attendance.flash.left_alone', ['%round%' => $left['round'], '%names%' => implode(', ', $left['names'])]);
        }

        if ($answer->endedRounds !== []) {
            $said[] = $this->translator->trans('online_venue.attendance.flash.round_over', ['%rounds%' => implode(', ', $answer->endedRounds)]);
        }

        $message = implode(' ', $said);

        return $this->answerTheHost($request, $back, 'success', $message, $this->answeredCard($partners !== [] ? 'in' : 'not_in', $message, $competitionId));
    }
}
