<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\OnlineModeration;

use SpeedPuzzling\Web\Controller\FirstTry\FirstTryConflictsController;
use SpeedPuzzling\Web\Repository\CompetitionRepository;
use SpeedPuzzling\Web\Security\CompetitionEditVoter;
use SpeedPuzzling\Web\Security\OnlineRoundsVoter;
use SpeedPuzzling\Web\Services\Lounge\LoungeModerationView;
use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;
use SpeedPuzzling\Web\Services\Lounge\LoungeSignal;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * The lounge's moderation page for the hosts (docs/features/online-competitions/venue-parts.md §4 "Moderation"):
 * messages to the hosts (the control room's box), raised hands, open microphones, Tapped Done waiting, reports, the
 * switches, the chat, the people of the day and "What happened". ONLINE_ROUNDS_MANAGE on the event (an organiser of
 * another event: 403). Live by the data-free topic LoungeSignal::hostsTopic() + a 20 s poll of the list part
 * (online_moderation_list), swapped only after 3 s without a touch (assets/controllers/online_moderation_controller.js).
 */
#[IsGranted('IS_AUTHENTICATED_REMEMBERED')]
final class OnlineModerationController extends AbstractController
{
    public function __construct(
        private readonly CompetitionRepository $competitionRepository,
        private readonly LoungeModerationView $loungeModerationView,
        private readonly RetrieveLoggedUserProfile $retrieveLoggedUserProfile,
    ) {
    }

    #[Route(
        path: [
            'cs' => '/online-souteze/{competitionId}/moderace',
            'en' => '/en/online-competitions/{competitionId}/moderation',
            'es' => '/es/online-competitions/{competitionId}/moderation',
            'ja' => '/ja/online-competitions/{competitionId}/moderation',
            'fr' => '/fr/online-competitions/{competitionId}/moderation',
            'de' => '/de/online-competitions/{competitionId}/moderation',
        ],
        name: 'online_moderation',
        requirements: ['competitionId' => FirstTryConflictsController::ID_REQUIREMENT],
        methods: ['GET'],
    )]
    public function __invoke(Request $request, string $competitionId): Response
    {
        $competition = $this->competitionRepository->get($competitionId);
        $competitionId = $competition->id->toString();
        $this->denyAccessUnlessGranted(CompetitionEditVoter::COMPETITION_EDIT, $competitionId);
        $this->denyAccessUnlessGranted(OnlineRoundsVoter::ONLINE_ROUNDS_MANAGE, $competitionId);

        $view = $this->loungeModerationView->of($competitionId, self::query($request, 'day'), self::query($request, 'round'), $this->retrieveLoggedUserProfile->getProfile()?->playerId);

        $response = $this->render('online_moderation/page.html.twig', [
            'competition' => $competition,
            'view' => $view,
            'topic' => LoungeSignal::hostsTopic($competitionId),
        ]);
        $response->headers->set('Cache-Control', 'no-store, private');

        return $response;
    }

    public static function query(Request $request, string $name): null|string
    {
        $value = $request->query->getString($name);

        return $value === '' ? null : $value;
    }
}
