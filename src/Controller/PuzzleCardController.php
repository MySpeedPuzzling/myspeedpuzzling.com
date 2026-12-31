<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller;

use SpeedPuzzling\Web\Exceptions\PuzzleNotFound;
use SpeedPuzzling\Web\Query\GetHiddenResults;
use SpeedPuzzling\Web\Query\GetPuzzleBoxes;
use SpeedPuzzling\Web\Query\GetPuzzleCard;
use SpeedPuzzling\Web\Query\GetPuzzleCardTimes;
use SpeedPuzzling\Web\Query\GetPuzzleRedirect;
use SpeedPuzzling\Web\Query\GetRanking;
use SpeedPuzzling\Web\Query\GetUserPuzzleStatuses;
use SpeedPuzzling\Web\Results\HiddenResultRow;
use SpeedPuzzling\Web\Services\Insights\ResolvePersonalEstimates;
use SpeedPuzzling\Web\Services\PuzzlePictures\SharedBoxPicture;
use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;
use SpeedPuzzling\Web\Services\SecretPuzzleAccess;
use SpeedPuzzling\Web\Value\PuzzleCardBox;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * The puzzle's card (docs/features/puzzle-card.md): a quick look at a puzzle, built like the player's card
 * (PlayerCardController) - the answer for <turbo-frame id="puzzle-card">, a small noindex page otherwise.
 */
final class PuzzleCardController extends AbstractController
{
    public const string FRAME_ID = 'puzzle-card';

    public function __construct(
        readonly private SecretPuzzleAccess $secretPuzzleAccess,
        readonly private GetPuzzleCard $getPuzzleCard,
        readonly private GetPuzzleRedirect $getPuzzleRedirect,
        readonly private RetrieveLoggedUserProfile $retrieveLoggedUserProfile,
        readonly private GetUserPuzzleStatuses $getUserPuzzleStatuses,
        readonly private GetPuzzleCardTimes $getPuzzleCardTimes,
        readonly private GetRanking $getRanking,
        readonly private ResolvePersonalEstimates $resolvePersonalEstimates,
        readonly private GetPuzzleBoxes $getPuzzleBoxes,
        readonly private GetHiddenResults $getHiddenResults,
    ) {
    }

    #[Route(
        path: [
            'cs' => '/karta-puzzle/{puzzleId}',
            'en' => '/en/puzzle-card/{puzzleId}',
            'es' => '/es/tarjeta-puzzle/{puzzleId}',
            'ja' => '/ja/パズルカード/{puzzleId}',
            'fr' => '/fr/carte-puzzle/{puzzleId}',
            'de' => '/de/puzzle-karte/{puzzleId}',
        ],
        name: 'puzzle_card',
        methods: ['GET'],
    )]
    public function __invoke(Request $request, string $puzzleId): Response
    {
        $inFrame = $request->headers->get('Turbo-Frame') === self::FRAME_ID;

        try {
            // A puzzle a competition keeps secret answers like one that does not exist, to everybody but its organisers
            $this->secretPuzzleAccess->assertVisible($puzzleId);
            $card = $this->getPuzzleCard->byId($puzzleId);
        } catch (PuzzleNotFound $exception) {
            $survivorPuzzleId = $this->getPuzzleRedirect->findSurvivorPuzzleId($puzzleId);

            if ($survivorPuzzleId !== null) {
                return $this->redirectToRoute('puzzle_card', ['puzzleId' => $survivorPuzzleId], Response::HTTP_MOVED_PERMANENTLY);
            }

            if ($inFrame === false) {
                throw $exception;
            }

            $response = $this->render('puzzle/_card_unavailable.html.twig', [], new Response(status: Response::HTTP_NOT_FOUND));
            $response->setVary('Turbo-Frame', false);

            return $response;
        }

        $viewer = $this->retrieveLoggedUserProfile->getProfile();
        $statuses = $times = $box = $ranking = null;
        $onlyOwnTimeWaits = false;

        // Nothing personal is saved on a puzzle before its reveal, not even by its organisers
        if ($viewer !== null && $card->isKeptSecret === false) {
            $statuses = $this->getUserPuzzleStatuses->byPlayerId($viewer->playerId);
            $times = $this->getPuzzleCardTimes->ofPlayer($viewer->playerId, $card->puzzleId);
            $ranking = $times->bestSoloSeconds === null ? null : $this->getRanking->ofPuzzleForPlayer($card->puzzleId, $viewer->playerId);
            // Nothing is asked without a membership or with the predictions off
            $estimates = PuzzleCardBox::usesEstimate($times) && $card->isPictureSecret === false ? $this->resolvePersonalEstimates->forViewer($viewer, [$card->puzzleId]) : null;
            $box = PuzzleCardBox::decide($times, $viewer->activeMembership, $viewer->timePredictionsOptedOut, $card->isPictureSecret, $estimates?->of($card->puzzleId));

            if ($card->hasNoNumbers() && $box->saysOnlyNotSolved($times)) {
                $box = null;
            }

            // Their own time waits for verification, or for its moment ("Don't show this result yet"): only they are told that
            // nobody else has one. A hidden result is asked for only where their profile says that one waits somewhere
            $onlyOwnTimeWaits = $card->hasNoNumbers() && ($times->hasWaitingTime() || ($viewer->hasHiddenResults && array_any(
                $this->getHiddenResults->ofPuzzleFor($viewer->playerId, $card->puzzleId),
                static fn (HiddenResultRow $row): bool => $row->hasTime(),
            )));
        }

        // The same one as on the puzzle's page (docs/features/puzzle-pictures.md)
        $boxPicture = $card->mayShowSharedBox()
            ? SharedBoxPicture::boxOf($this->getPuzzleBoxes->ofPuzzle($card->puzzleId))?->image
            : $card->boxPicture?->path;

        $response = $this->render($inFrame ? 'puzzle/_card_frame.html.twig' : 'puzzle/card.html.twig', [
            'card' => $card,
            'box_picture' => $boxPicture,
            'viewer_is_member' => $viewer?->activeMembership === true,
            'puzzle_statuses' => $statuses,
            'times' => $times,
            'box' => $box,
            'ranking' => $ranking,
            'only_own_time_waits' => $onlyOwnTimeWaits,
        ]);

        // Same URL, two bodies: a cache must never hand the frame to a full-page visit or the other way round
        $response->setVary('Turbo-Frame', false);

        return $response;
    }
}
