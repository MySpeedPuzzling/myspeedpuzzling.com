<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller;

use Psr\Clock\ClockInterface;
use Symfony\Component\Security\Core\User\UserInterface;
use SpeedPuzzling\Web\Query\GetPlayerSolvedPuzzles;
use SpeedPuzzling\Web\Services\AddFormSameBox;
use SpeedPuzzling\Web\Value\RecapProgress;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[IsGranted('IS_AUTHENTICATED_REMEMBERED')]
final class AddedTrackingRecapController extends AbstractController
{
    public function __construct(
        readonly private GetPlayerSolvedPuzzles $getPlayerSolvedPuzzles,
        readonly private ClockInterface $clock,
        readonly private AddFormSameBox $addFormSameBox,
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
        #[CurrentUser] UserInterface $user,
        string $trackingId,
    ): Response {
        $trackedPuzzle = $this->getPlayerSolvedPuzzles->byTimeId($trackingId);

        return $this->render('added_tracking_recap.html.twig', [
            'tracked_puzzle' => $trackedPuzzle,
            // The browser that added it (docs/features/multi-box/README.md)
            'box_asks_for_next' => $this->addFormSameBox->asksForNext($request, $trackedPuzzle->puzzleId),
            'celebrate' => $trackedPuzzle->trackedAt !== null && RecapProgress::isFresh($trackedPuzzle->trackedAt, $this->clock->now()),
        ]);
    }
}
