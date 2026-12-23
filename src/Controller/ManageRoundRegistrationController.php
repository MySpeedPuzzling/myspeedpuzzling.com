<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller;

use SpeedPuzzling\Web\Controller\FirstTry\FirstTryConflictsController;
use SpeedPuzzling\Web\Exceptions\CompetitionParticipantNotFound;
use SpeedPuzzling\Web\Exceptions\RoundRegistrationRefused;
use SpeedPuzzling\Web\Message\ManageRoundRegistration;
use SpeedPuzzling\Web\Query\GetCompetitionEvents;
use SpeedPuzzling\Web\Security\CompetitionEditVoter;
use SpeedPuzzling\Web\Services\ParticipantsSheetLiveUpdates;
use SpeedPuzzling\Web\Value\RoundRegistrationAction;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * One button of "Registrations by round": a place, a payment or its take-back for one person in one round
 */
#[IsGranted('IS_AUTHENTICATED_REMEMBERED')]
final class ManageRoundRegistrationController extends AbstractController
{
    public const string CSRF_PREFIX = 'round-registration-';

    public function __construct(
        private readonly GetCompetitionEvents $getCompetitionEvents,
        private readonly ParticipantsSheetLiveUpdates $sheetLiveUpdates,
        private readonly MessageBusInterface $messageBus,
        private readonly TranslatorInterface $translator,
    ) {
    }

    #[Route(
        path: '/{_locale}/registrations-by-round/{competitionId}/{roundId}/change',
        name: 'manage_round_registration',
        requirements: ['_locale' => 'en|cs|es|ja|fr|de', 'competitionId' => FirstTryConflictsController::ID_REQUIREMENT, 'roundId' => FirstTryConflictsController::ID_REQUIREMENT],
        methods: ['POST'],
    )]
    public function __invoke(Request $request, string $competitionId, string $roundId): Response
    {
        $this->getCompetitionEvents->byId($competitionId);
        $this->denyAccessUnlessGranted(CompetitionEditVoter::COMPETITION_EDIT, $competitionId);

        $action = RoundRegistrationAction::tryFrom($request->request->getString('action')) ?? throw new BadRequestHttpException();

        if ($this->isCsrfTokenValid(self::CSRF_PREFIX . $competitionId, $request->request->getString('_token')) === false) {
            $this->addFlash('danger', $this->translator->trans('competition_registration.flash.form_expired'));
        } else {
            try {
                $this->messageBus->dispatch(new ManageRoundRegistration($competitionId, $request->request->getString('participant'), $action, $roundId));
                $this->sheetLiveUpdates->changedAfterResponse($competitionId);
                $this->addFlash('success', $this->translator->trans('round_registration.manage.done.' . $action->value));
            } catch (RoundRegistrationRefused $refused) {
                $this->addFlash('danger', $this->translator->trans('round_registration.refusal.' . $refused->refusal->value));
            } catch (CompetitionParticipantNotFound) {
                // Removed meanwhile
                $this->addFlash('danger', $this->translator->trans('participants_sheet.registration.error.participant_removed'));
            }
        }

        return $this->redirectToRoute('registrations_by_round', ['competitionId' => $competitionId, 'roundId' => $roundId], Response::HTTP_SEE_OTHER);
    }
}
