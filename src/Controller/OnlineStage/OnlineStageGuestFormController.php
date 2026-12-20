<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\OnlineStage;

use SpeedPuzzling\Web\Controller\FirstTry\FirstTryConflictsController;
use SpeedPuzzling\Web\Repository\CompetitionRepository;
use SpeedPuzzling\Web\Security\CompetitionEditVoter;
use SpeedPuzzling\Web\Security\OnlineRoundsVoter;
use SpeedPuzzling\Web\Services\Lounge\LoungeDays;
use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;
use SpeedPuzzling\Web\Services\Stage\StageGuestActs;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * "Ask to the stage" from the lounge's moderation lists (venue-parts.md §3 "People on the stage": raised hands, open
 * microphones, the people of the day) - a form like the lists' own (`_token`, `day`, `act` = `ask_guest`,
 * `participant_id`), sent as JSON by the page's script (`{level, message}`, as online_moderation_act answers) or posted
 * plainly (a flash, back to the moderation page). Its own route, so the lounge's moderation controller stays as it is.
 */
final class OnlineStageGuestFormController extends AbstractController
{
    public function __construct(
        private readonly CompetitionRepository $competitionRepository,
        private readonly RetrieveLoggedUserProfile $retrieveLoggedUserProfile,
        private readonly LoungeDays $loungeDays,
        private readonly StageGuestActs $stageGuestActs,
        private readonly TranslatorInterface $translator,
    ) {
    }

    #[Route(
        path: [
            'cs' => '/online-souteze/{competitionId}/scena/pozvat',
            'en' => '/en/online-competitions/{competitionId}/stage/ask',
            'es' => '/es/online-competitions/{competitionId}/stage/ask',
            'ja' => '/ja/online-competitions/{competitionId}/stage/ask',
            'fr' => '/fr/online-competitions/{competitionId}/stage/ask',
            'de' => '/de/online-competitions/{competitionId}/stage/ask',
        ],
        name: 'online_stage_guest_form',
        requirements: ['competitionId' => FirstTryConflictsController::ID_REQUIREMENT],
        methods: ['POST'],
    )]
    public function __invoke(Request $request, string $competitionId): Response
    {
        $competition = $this->competitionRepository->get($competitionId);
        $competitionId = $competition->id->toString();
        $this->denyAccessUnlessGranted(CompetitionEditVoter::COMPETITION_EDIT, $competitionId);
        $this->denyAccessUnlessGranted(OnlineRoundsVoter::ONLINE_ROUNDS_MANAGE, $competitionId);
        $profile = $this->retrieveLoggedUserProfile->getProfile();
        $day = $this->loungeDays->ofScope($competitionId, $request->request->getString('day'));

        if ($profile === null || $day === null || $this->isCsrfTokenValid('submit', $request->request->getString('_token')) === false) {
            return $this->answer($request, $competitionId, $day?->scope, 'warning', $this->translator->trans('online_moderation.flash.expired'));
        }

        $refusal = $request->request->getString('act') === 'ask_guest'
            ? $this->stageGuestActs->ask($day, strtolower($request->request->getString('participant_id')), $profile->playerId)
            : 'other';

        return $refusal === null
            ? $this->answer($request, $competitionId, $day->scope, 'success', $this->translator->trans('online_stage.guests.asked'))
            : $this->answer($request, $competitionId, $day->scope, 'warning', $this->translator->trans('online_stage.guests.refused.' . (in_array($refusal, StageGuestActs::REFUSALS, true) ? $refusal : 'other')));
    }

    private function answer(Request $request, string $competitionId, null|string $scope, string $level, string $message): Response
    {
        if (in_array('application/json', $request->getAcceptableContentTypes(), true)) {
            $response = new JsonResponse(['level' => $level, 'message' => $message], $level === 'success' ? 200 : 422);
            $response->headers->set('Cache-Control', 'no-store, private');

            return $response;
        }

        $this->addFlash($level, $message);

        return $this->redirectToRoute('online_moderation', ['competitionId' => $competitionId, 'day' => $scope], Response::HTTP_SEE_OTHER);
    }
}
