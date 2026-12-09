<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller;

use SpeedPuzzling\Web\Exceptions\PuzzleSolvingTimeNotFound;
use SpeedPuzzling\Web\Query\GetPlayerProfile;
use SpeedPuzzling\Web\Query\GetPlayerSolvedPuzzles;
use SpeedPuzzling\Web\Query\GetSolvingTimePrediction;
use SpeedPuzzling\Web\Services\PuzzleIntelligence\RecapPredictionCards;
use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * The recap prediction card's "Why?" as a page: what the apps open as their native sheet
 * (NativePathConfiguration::PREDICTION_SHEET_ROUTES - iOS medium detent with a grabber, Android's modal bottom sheet,
 * Back closes it first). The web expands the same facts in place on the recap (<details>), so it links here never.
 * The recap card's own gates: a member, a timed solo with a prediction, the player not opted out - else 404.
 */
#[IsGranted('IS_AUTHENTICATED_REMEMBERED')]
final class AddedTimeRecapPredictionController extends AbstractController
{
    public function __construct(
        readonly private GetPlayerSolvedPuzzles $getPlayerSolvedPuzzles,
        readonly private GetPlayerProfile $getPlayerProfile,
        readonly private GetSolvingTimePrediction $getSolvingTimePrediction,
        readonly private RecapPredictionCards $recapPredictionCards,
        readonly private RetrieveLoggedUserProfile $retrieveLoggedUserProfile,
    ) {
    }

    #[Route(
        path: [
            'cs' => '/cas-pridan/{timeId}/predikce',
            'en' => '/en/time-added/{timeId}/prediction',
            'es' => '/es/tiempo-anadido/{timeId}/prediccion',
            'ja' => '/ja/時間追加済み/{timeId}/予測',
            'fr' => '/fr/temps-ajoute/{timeId}/prediction',
            'de' => '/de/zeit-hinzugefuegt/{timeId}/vorhersage',
        ],
        name: 'added_time_recap_prediction',
        requirements: ['timeId' => '[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}'],
    )]
    public function __invoke(string $timeId): Response
    {
        $viewer = $this->retrieveLoggedUserProfile->getProfile();

        if ($viewer === null || $viewer->activeMembership !== true) {
            throw $this->createNotFoundException();
        }

        try {
            $solve = $this->getPlayerSolvedPuzzles->byTimeId($timeId);
        } catch (PuzzleSolvingTimeNotFound) {
            throw $this->createNotFoundException();
        }

        if ($solve->players !== null || $solve->time === null || $this->getPlayerProfile->byId($solve->playerId)->timePredictionsOptedOut) {
            throw $this->createNotFoundException();
        }

        $prediction = $this->getSolvingTimePrediction->resultForTime($timeId);
        $card = $prediction !== null ? $this->recapPredictionCards->forSolve($solve, $prediction, withNextTry: false) : null;

        if ($card === null) {
            throw $this->createNotFoundException();
        }

        return $this->render('added_time_recap/prediction_why.html.twig', [
            'card' => $card,
            'solved_puzzle' => $solve,
        ]);
    }
}
