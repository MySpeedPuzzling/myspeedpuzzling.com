<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\ResultPage;

use SpeedPuzzling\Web\Exceptions\PuzzleSolvingTimeNotFound;
use SpeedPuzzling\Web\Query\GetPlayerMonthSoFar;
use SpeedPuzzling\Web\Query\GetPlayerSolvedPuzzles;
use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;
use SpeedPuzzling\Web\Value\DatePrecision;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Requirement\Requirement;

/**
 * "This month" on the result page (docs/features/result-page.md): the viewer's own month of the solve, for everybody who
 * was in it. A frame loaded after the page, like the board.
 */
final class RecapMonthController extends AbstractController
{
    public function __construct(
        readonly private RetrieveLoggedUserProfile $retrieveLoggedUserProfile,
        readonly private GetPlayerSolvedPuzzles $getPlayerSolvedPuzzles,
        readonly private GetPlayerMonthSoFar $getPlayerMonthSoFar,
    ) {
    }

    #[Route(
        path: '/{_locale}/result/{timeId}/month',
        name: 'result_page_month',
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

        $solvedOn = $solve->finishedAt ?? $solve->trackedAt;

        if (!$solve->isOwnedBy($viewer->playerId) || $solvedOn === null || $solve->datePrecision === DatePrecision::Year) {
            throw $this->createNotFoundException();
        }

        $response = $this->render('result_page/month.html.twig', [
            'month' => ($this->getPlayerMonthSoFar)($viewer->playerId, $solvedOn),
            'player_id' => $viewer->playerId,
            'time_id' => $solve->timeId,
        ]);
        $response->headers->set('Cache-Control', 'private, no-store');
        $response->headers->set('X-Robots-Tag', 'noindex');

        return $response;
    }
}
