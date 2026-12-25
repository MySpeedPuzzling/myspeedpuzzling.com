<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\EventResultClaim;

use SpeedPuzzling\Web\Controller\FirstTry\FirstTryConflictsController;
use SpeedPuzzling\Web\Exceptions\EventResultClaimRefused;
use SpeedPuzzling\Web\Message\RemoveEventResultClaim;
use SpeedPuzzling\Web\Query\GetEventResultClaims;
use SpeedPuzzling\Web\Results\EventResultClaimContext;
use SpeedPuzzling\Web\Results\PlayerProfile;
use SpeedPuzzling\Web\Security\CompetitionEditVoter;
use SpeedPuzzling\Web\Services\EventResultsImport\EventResultClaimMark;
use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * "Not on our team" (docs/features/event-results-import/README.md "Gates"): another claimer of the result, the
 * organizer's team of its event or an admin takes a player's claim back. Nobody else has this page (404); the handler
 * (RemoveEventResultClaimHandler) asks again. The claim is named by its mark (EventResultClaimMark).
 */
final class RemoveEventResultClaimController extends AbstractEventResultClaimController
{
    public function __construct(
        readonly private RetrieveLoggedUserProfile $retrieveLoggedUserProfile,
        readonly private GetEventResultClaims $getEventResultClaims,
        readonly private EventResultClaimMark $eventResultClaimMark,
        readonly private MessageBusInterface $messageBus,
        readonly private TranslatorInterface $translator,
    ) {
    }

    #[Route(
        path: '/{_locale}/event-result/{timeId}/not-on-our-team/{claimMark}',
        name: 'event_result_claim_remove',
        requirements: ['timeId' => FirstTryConflictsController::ID_REQUIREMENT, 'claimMark' => EventResultClaimMark::REQUIREMENT],
        methods: ['GET', 'POST'],
    )]
    #[IsGranted('IS_AUTHENTICATED_REMEMBERED')]
    public function __invoke(string $timeId, string $claimMark, Request $request): Response
    {
        $viewer = $this->retrieveLoggedUserProfile->getProfile();

        if ($viewer === null) {
            return $this->redirectToRoute('login');
        }

        $context = $this->getEventResultClaims->context($timeId, null);
        $claimer = $context !== null ? $this->eventResultClaimMark->claimer($context, $timeId, $claimMark) : null;

        // Before anything is said of the claim, for the question and the answer alike
        if ($context === null || $claimer?->playerId === null || $claimer->playerId === $viewer->playerId || $this->mayRemove($context, $viewer) === false) {
            throw new NotFoundHttpException();
        }

        $error = null;

        if ($request->isMethod('POST')) {
            if ($this->isCsrfValid($request) === false) {
                $error = $this->translator->trans('event_result_claim.flash.expired');
            } else {
                try {
                    $this->messageBus->dispatch(new RemoveEventResultClaim(
                        timeId: $context->timeId,
                        playerId: $claimer->playerId,
                        byPlayerId: $viewer->playerId,
                        reason: $request->request->getString('reason'),
                    ));

                    return $this->done(
                        $request,
                        $this->translator->trans('event_result_claim.flash.removed'),
                        $this->generateUrl('puzzle_result_detail', ['timeId' => $context->timeId]),
                    );
                } catch (EventResultClaimRefused $refused) {
                    $error = $this->translator->trans($refused->translationKey());
                }
            }
        }

        return $this->renderConfirmation(
            $request,
            $this->translator->trans($context->isSolo ? 'event_result_solo.remove_title' : 'event_result_claim.remove.title'),
            'remove',
            ['context' => $context, 'claimer' => $claimer, 'error' => $error],
            $error !== null ? Response::HTTP_UNPROCESSABLE_ENTITY : Response::HTTP_OK,
        );
    }

    /**
     * As RemoveEventResultClaimHandler::mayRemove(): the voter knows the event's team and the admins
     */
    private function mayRemove(EventResultClaimContext $context, PlayerProfile $viewer): bool
    {
        return $viewer->isAdmin
            || $context->isClaimer($viewer->playerId)
            || ($context->competitionId !== null && $this->isGranted(CompetitionEditVoter::COMPETITION_EDIT, $context->competitionId));
    }
}
