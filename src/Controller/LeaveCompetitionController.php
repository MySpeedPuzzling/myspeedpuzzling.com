<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller;

use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Exceptions\RoundRegistrationRefused;
use SpeedPuzzling\Web\Message\LeaveCompetition;
use SpeedPuzzling\Web\Query\GetCompetitionEvents;
use SpeedPuzzling\Web\Query\GetCompetitionParticipants;
use SpeedPuzzling\Web\Repository\CompetitionRepository;
use SpeedPuzzling\Web\Security\CompetitionEditVoter;
use SpeedPuzzling\Web\Services\CompetitionDetailUrl;
use SpeedPuzzling\Web\Services\ParticipantsSheetLiveUpdates;
use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\HandledStamp;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Contracts\Translation\TranslatorInterface;

#[IsGranted('IS_AUTHENTICATED_REMEMBERED')]
final class LeaveCompetitionController extends AbstractController
{
    /**
     * The registration card's cancel/leave form of an event that manages registration - per event, behind a step that
     * says what happens first (docs/features/competitions-management/registration.md). Events without management keep
     * main's plain button.
     */
    public const string CSRF_PREFIX = 'competition-leave-';

    /**
     * "Not me" of the ParticipantListedYou notification (participant-linking.md §6.6) - per participant
     */
    public const string CSRF_NOT_ME_PREFIX = 'participant-not-me-';

    public function __construct(
        private readonly GetCompetitionEvents $getCompetitionEvents,
        private readonly GetCompetitionParticipants $getCompetitionParticipants,
        private readonly CompetitionRepository $competitionRepository,
        private readonly CompetitionDetailUrl $competitionDetailUrl,
        private readonly RetrieveLoggedUserProfile $retrieveLoggedUserProfile,
        private readonly MessageBusInterface $messageBus,
        private readonly TranslatorInterface $translator,
        private readonly ParticipantsSheetLiveUpdates $sheetLiveUpdates,
    ) {
    }

    #[Route(
        path: [
            'cs' => '/odhlasit-se-z-udalosti/{competitionId}',
            'en' => '/en/leave-event/{competitionId}',
            'es' => '/es/dejar-evento/{competitionId}',
            'ja' => '/ja/イベント退出/{competitionId}',
            'fr' => '/fr/quitter-evenement/{competitionId}',
            'de' => '/de/event-verlassen/{competitionId}',
        ],
        name: 'leave_competition',
        methods: ['POST'],
    )]
    public function __invoke(string $competitionId, Request $request): Response
    {
        // Also the 404 of an unknown competition. For an edition its own page, never event_detail with its slug
        $competitionUrl = $this->competitionDetailUrl->of($competitionId);

        // A draft's URL is its team's (docs/features/organizations/README.md "Drafts") - anybody else goes to the events page
        if ($this->competitionRepository->get($competitionId)->isHiddenAsDraft() && $this->isGranted(CompetitionEditVoter::COMPETITION_EDIT, $competitionId) === false) {
            $competitionUrl = $this->generateUrl('events');
        }

        $profile = $this->retrieveLoggedUserProfile->getProfile();

        if ($request->request->getBoolean('not_me')) {
            return $this->notMe($competitionId, $profile?->playerId, $request, $competitionUrl);
        }

        // A registration (possibly paid) is cancelled only through the card's confirmation, never by a bare POST
        if (
            $profile !== null
            && $this->getCompetitionEvents->byId($competitionId)->registrationManaged
            && !$this->isCsrfTokenValid(self::CSRF_PREFIX . $competitionId, $request->request->getString('_token'))
        ) {
            $this->addFlash('warning', $this->translator->trans('competition_registration.flash.form_expired'));

            return $this->redirect($competitionUrl, Response::HTTP_SEE_OTHER);
        }

        if ($profile !== null) {
            try {
                $this->messageBus->dispatch(new LeaveCompetition(
                    competitionId: $competitionId,
                    playerId: $profile->playerId,
                    releasedPayments: array_values(array_filter($request->request->all('paid'), is_string(...))),
                ));
            } catch (RoundRegistrationRefused) {
                // Paid since the card was opened - it says so now
                $this->addFlash('warning', $this->translator->trans('competition_registration.flash.form_expired'));

                return $this->redirect($competitionUrl, Response::HTTP_SEE_OTHER);
            }

            // The organiser's open participants sheets learn about it (participant-linking.md §5.8)
            $this->sheetLiveUpdates->changedAfterResponse($competitionId);

            if ($this->getCompetitionParticipants->getPlayerConnections($competitionId, $profile->playerId) !== []) {
                // A round of theirs began meanwhile
                $this->addFlash('success', $this->translator->trans('round_registration.flash.began_stays'));

                return $this->redirect($competitionUrl);
            }

            // "Not me" of an event that is over: nobody leaves it any more
            $this->addFlash('success', $this->translator->trans($request->request->getBoolean('is_past') ? 'flashes.competition_not_on_list_success' : 'flashes.competition_leave_success'));
        }

        return $this->redirect($competitionUrl);
    }

    /**
     * "Not me": only the participant the notification names is let go of, as a refused pair (`not_me`); the event page's
     * own "Disconnect" / "Leave" keep their meaning. Its own CSRF token on every event, 303 back to the event page.
     */
    private function notMe(string $competitionId, null|string $playerId, Request $request, string $competitionUrl): Response
    {
        $participantId = strtolower($request->request->getString('participant'));

        if ($playerId === null) {
            return $this->redirect($competitionUrl, Response::HTTP_SEE_OTHER);
        }

        if (Uuid::isValid($participantId) === false) {
            $this->addFlash('warning', $this->translator->trans('participant_linking.flash.not_me_refused'));

            return $this->redirect($competitionUrl, Response::HTTP_SEE_OTHER);
        }

        if ($this->isCsrfTokenValid(self::CSRF_NOT_ME_PREFIX . $participantId, $request->request->getString('_token')) === false) {
            $this->addFlash('warning', $this->translator->trans('participant_linking.flash.form_expired'));

            return $this->redirect($competitionUrl, Response::HTTP_SEE_OTHER);
        }

        $done = $this->messageBus->dispatch(new LeaveCompetition(
            competitionId: strtolower($competitionId),
            playerId: $playerId,
            notMeParticipantId: $participantId,
        ))->last(HandledStamp::class)?->getResult();

        if ($done !== true) {
            $this->addFlash('warning', $this->translator->trans('participant_linking.flash.not_me_refused'));

            return $this->redirect($competitionUrl, Response::HTTP_SEE_OTHER);
        }

        // The organiser's open participants sheets learn about it (participant-linking.md §5.8)
        $this->sheetLiveUpdates->changedAfterResponse(strtolower($competitionId));
        $this->addFlash('success', $this->translator->trans('participant_linking.flash.not_me'));

        return $this->redirect($competitionUrl, Response::HTTP_SEE_OTHER);
    }
}
