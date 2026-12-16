<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\ResultPage;

use SpeedPuzzling\Web\Exceptions\PuzzleSolvingTimeNotFound;
use SpeedPuzzling\Web\Query\GetPlayerSolvedPuzzles;
use SpeedPuzzling\Web\Query\GetPuzzleSolvers;
use SpeedPuzzling\Web\Services\Recap\RecapBoardBuilder;
use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Requirement\Requirement;

/**
 * The puzzle's times around the player's own, on the result page (docs/features/result-page.md): a frame the page loads
 * after itself, so neither a slow nor a failing board ever keeps the result away. For the player of a solo time only;
 * everybody else 404s - the page does not render the frame for them either.
 */
final class RecapBoardController extends AbstractController
{
    public function __construct(
        readonly private RetrieveLoggedUserProfile $retrieveLoggedUserProfile,
        readonly private GetPlayerSolvedPuzzles $getPlayerSolvedPuzzles,
        readonly private GetPuzzleSolvers $getPuzzleSolvers,
    ) {
    }

    #[Route(
        path: '/{_locale}/result/{timeId}/board',
        name: 'result_page_board',
        requirements: ['timeId' => Requirement::UID_RFC4122],
        methods: ['GET'],
    )]
    public function __invoke(string $timeId): Response
    {
        $viewer = $this->retrieveLoggedUserProfile->getProfile();

        if ($viewer === null) {
            throw $this->createNotFoundException();
        }

        try {
            $solve = $this->getPlayerSolvedPuzzles->byTimeId($timeId);
        } catch (PuzzleSolvingTimeNotFound) {
            throw $this->createNotFoundException();
        }

        if ($solve->playerId !== $viewer->playerId || $solve->players !== null || $solve->time === null || $viewer->rankingOptedOut) {
            throw $this->createNotFoundException();
        }

        $response = $this->render('result_page/board.html.twig', [
            'solve' => $solve,
            'board' => RecapBoardBuilder::build(
                $this->getPuzzleSolvers->soloByPuzzleId($solve->puzzleId),
                $viewer->playerId,
                array_values($viewer->favoritePlayers),
            ),
        ]);
        $response->headers->set('Cache-Control', 'private, no-store');
        $response->headers->set('X-Robots-Tag', 'noindex');

        return $response;
    }
}
