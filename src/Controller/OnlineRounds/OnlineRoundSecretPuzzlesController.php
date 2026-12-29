<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\OnlineRounds;

use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Controller\FirstTry\FirstTryConflictsController;
use SpeedPuzzling\Web\Exceptions\OnlineRoundNotFound;
use SpeedPuzzling\Web\Repository\CompetitionRoundRepository;
use SpeedPuzzling\Web\Repository\OnlineRoundRepository;
use SpeedPuzzling\Web\Security\CompetitionEditVoter;
use SpeedPuzzling\Web\Security\OnlineRoundsVoter;
use SpeedPuzzling\Web\Services\OnlineRounds\OnlineControlSecretPuzzles;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * The control room's secret puzzles read again after a reveal made elsewhere, at the start or at its moment
 * (assets/online/secret_puzzles.js) - like the page, no more of a hidden one than a puzzler sees.
 */
#[IsGranted('IS_AUTHENTICATED_REMEMBERED')]
final class OnlineRoundSecretPuzzlesController extends AbstractController
{
    public function __construct(
        private readonly CompetitionRoundRepository $competitionRoundRepository,
        private readonly OnlineRoundRepository $onlineRoundRepository,
        private readonly OnlineControlSecretPuzzles $onlineControlSecretPuzzles,
        private readonly ClockInterface $clock,
    ) {
    }

    #[Route(
        path: [
            'cs' => '/online-kola/{roundId}/tajna-puzzle',
            'en' => '/en/online-rounds/{roundId}/secret-puzzles',
            'es' => '/es/online-rounds/{roundId}/secret-puzzles',
            'ja' => '/ja/online-rounds/{roundId}/secret-puzzles',
            'fr' => '/fr/online-rounds/{roundId}/secret-puzzles',
            'de' => '/de/online-rounds/{roundId}/secret-puzzles',
        ],
        // Not online_…: only a script reads it, and those names count as pages (OnlineEventPages, the apps' path configuration)
        name: 'control_room_secret_puzzles',
        requirements: ['roundId' => FirstTryConflictsController::ID_REQUIREMENT],
        methods: ['GET'],
    )]
    public function __invoke(string $roundId): Response
    {
        $round = $this->competitionRoundRepository->get($roundId);
        $competitionId = $round->competition->id->toString();
        $this->denyAccessUnlessGranted(CompetitionEditVoter::COMPETITION_EDIT, $competitionId);
        $this->denyAccessUnlessGranted(OnlineRoundsVoter::ONLINE_ROUNDS_MANAGE, $competitionId);
        $this->onlineRoundRepository->ofRound($round->id->toString()) ?? throw new OnlineRoundNotFound();

        $response = new JsonResponse($this->onlineControlSecretPuzzles->answer($round, $this->clock->now()));
        $response->headers->set('Cache-Control', 'private, no-store');

        return $response;
    }
}
