<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller;

use SpeedPuzzling\Web\Query\GetPlayerBestSoloTimes;
use SpeedPuzzling\Web\Query\GetPuzzleBoxes;
use SpeedPuzzling\Web\Query\GetUserPuzzleStatuses;
use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;
use SpeedPuzzling\Web\Services\WholeBoxLending;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Requirement\Requirement;

/**
 * A box with its puzzles (docs/features/multi-box/README.md "The box page"). No page for a box with less than two puzzles
 * to show - secret and unapproved ones are not told (GetPuzzleBoxes).
 */
final class PuzzleBoxController extends AbstractController
{
    public function __construct(
        readonly private GetPuzzleBoxes $getPuzzleBoxes,
        readonly private GetUserPuzzleStatuses $getUserPuzzleStatuses,
        readonly private GetPlayerBestSoloTimes $getPlayerBestSoloTimes,
        readonly private RetrieveLoggedUserProfile $retrieveLoggedUserProfile,
    ) {
    }

    #[Route(
        path: [
            'cs' => '/krabice/{boxId}',
            'en' => '/en/box/{boxId}',
            'es' => '/es/caja/{boxId}',
            'ja' => '/ja/box/{boxId}',
            'fr' => '/fr/boite/{boxId}',
            'de' => '/de/schachtel/{boxId}',
        ],
        name: 'puzzle_box',
        requirements: ['boxId' => Requirement::UUID],
    )]
    public function __invoke(string $boxId): Response
    {
        $box = $this->getPuzzleBoxes->byId($boxId) ?? throw $this->createNotFoundException();
        $player = $this->retrieveLoggedUserProfile->getProfile();
        $wholeIds = array_map(static fn ($whole): string => $whole->puzzleId, $box->wholes);

        $statuses = $this->getUserPuzzleStatuses->byPlayerId($player?->playerId);

        return $this->render('puzzle_box.html.twig', [
            'box' => $box,
            'puzzle_statuses' => $statuses,
            'can_lend' => WholeBoxLending::lendable($box, $statuses)->isPossible(),
            'my_times' => $player !== null ? $this->getPlayerBestSoloTimes->forPuzzles($player->playerId, [...$box->puzzleIds(), ...$wholeIds]) : [],
        ]);
    }
}
