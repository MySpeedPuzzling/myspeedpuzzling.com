<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller;

use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Query\GetPlayerProfile;
use SpeedPuzzling\Web\Query\GetPlayerSolvedPuzzles;
use SpeedPuzzling\Web\Services\AddFormSameBox;
use SpeedPuzzling\Web\Services\PuzzleBoxes\BagQuestions;
use SpeedPuzzling\Web\Services\Recap\RecapBarcodeHint;
use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;
use SpeedPuzzling\Web\Value\RecapProgress;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * The page after a result without a time. Only for the people of the result - whoever saved it and every registered
 * member of its pair or team, the rule of ResultShareSheetController: it shows the photo and the comment as they are.
 */
#[IsGranted('IS_AUTHENTICATED_REMEMBERED')]
final class AddedTrackingRecapController extends AbstractController
{
    public function __construct(
        readonly private GetPlayerSolvedPuzzles $getPlayerSolvedPuzzles,
        readonly private GetPlayerProfile $getPlayerProfile,
        readonly private RetrieveLoggedUserProfile $retrieveLoggedUserProfile,
        readonly private ClockInterface $clock,
        readonly private AddFormSameBox $addFormSameBox,
        readonly private RecapBarcodeHint $recapBarcodeHint,
        readonly private BagQuestions $bagQuestions,
    ) {
    }

    #[Route(
        path: [
            'cs' => '/sledovani-pridano/{trackingId}',
            'en' => '/en/tracking-added/{trackingId}',
            'es' => '/es/seguimiento-anadido/{trackingId}',
            'ja' => '/ja/トラッキング追加済み/{trackingId}',
            'fr' => '/fr/suivi-ajoute/{trackingId}',
            'de' => '/de/tracking-hinzugefuegt/{trackingId}',
        ],
        name: 'added_tracking_recap',
    )]
    public function __invoke(
        Request $request,
        string $trackingId,
    ): Response {
        $trackedPuzzle = $this->getPlayerSolvedPuzzles->byTimeId($trackingId);
        $viewer = $this->retrieveLoggedUserProfile->getProfile();

        if ($viewer === null || $trackedPuzzle->isOwnedBy($viewer->playerId) === false) {
            throw $this->createNotFoundException();
        }

        // One bag of a big puzzle: how far the player is, and the next bag (docs/features/bag-question.md)
        $bags = $viewer->playerId === $trackedPuzzle->playerId ? $this->bagQuestions->afterResultOn($trackedPuzzle->puzzleId, $viewer->playerId) : null;

        // The browser that added it (docs/features/multi-box/README.md)
        $boxAsksForNext = $bags === null && $this->addFormSameBox->asksForNext($request, $trackedPuzzle->puzzleId);

        return $this->render('added_tracking_recap.html.twig', [
            'tracked_puzzle' => $trackedPuzzle,
            // `players` are the others of whoever saved the result: a partner who opens the page meets them too
            'saved_by' => $viewer->playerId === $trackedPuzzle->playerId ? null : $this->getPlayerProfile->byId($trackedPuzzle->playerId),
            'viewer_player_id' => $viewer->playerId,
            'box_asks_for_next' => $boxAsksForNext,
            'bags' => $bags,
            'barcode_hint' => $this->recapBarcodeHint->forResult($trackedPuzzle, $viewer->playerId, $boxAsksForNext),
            'celebrate' => $trackedPuzzle->trackedAt !== null && RecapProgress::isFresh($trackedPuzzle->trackedAt, $this->clock->now()),
        ]);
    }
}
