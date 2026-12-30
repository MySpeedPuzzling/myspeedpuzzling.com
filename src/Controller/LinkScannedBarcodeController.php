<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller;

use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Exceptions\EanAlreadyAssigned;
use SpeedPuzzling\Web\Exceptions\InvalidEan;
use SpeedPuzzling\Web\Exceptions\PuzzleNotFound;
use SpeedPuzzling\Web\Message\LinkEanToPuzzle;
use SpeedPuzzling\Web\Query\GetPuzzleOverview;
use SpeedPuzzling\Web\Query\JustAddedPuzzle;
use SpeedPuzzling\Web\Services\OtherPuzzlesWithBarcode;
use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;
use SpeedPuzzling\Web\Value\EanList;
use SpeedPuzzling\Web\Value\ReturnUrl;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Messenger\Exception\HandlerFailedException;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Contracts\Translation\TranslatorInterface;
use Symfony\UX\Turbo\TurboBundle;

/**
 * "Scan barcode" on a row of "Puzzles needing improvement" (docs/features/puzzles-needing-improvement.md "Scan the
 * barcodes of your puzzles"): the code read by the camera goes on the puzzle with multiscan's linking policy
 * (LinkEanToPuzzle - written at once and self-approved while the puzzle has no code, karma included; a pending
 * proposal when a code appeared meanwhile; refused when another puzzle carries it). Every signed-in player - the box
 * in hand is the proof, the members-only part of multiscan is the batch, not the link. Answers a Turbo stream for the
 * page's scan controller (improvement_scan_controller.js); never a page of its own. From the puzzle's own page (`?card=1`)
 * a barcode another puzzle has is answered with that puzzle and "Is it the same puzzle?" in the place of the line.
 */
final class LinkScannedBarcodeController extends AbstractController
{
    public const string CSRF_TOKEN_ID = 'link_scanned_barcode';

    public function __construct(
        readonly private MessageBusInterface $messageBus,
        readonly private RetrieveLoggedUserProfile $retrieveLoggedUserProfile,
        readonly private GetPuzzleOverview $getPuzzleOverview,
        readonly private TranslatorInterface $translator,
        readonly private OtherPuzzlesWithBarcode $otherPuzzlesWithBarcode,
        readonly private JustAddedPuzzle $justAddedPuzzle,
    ) {
    }

    #[Route(
        path: [
            'cs' => '/puzzle/{puzzleId}/naskenovany-carovy-kod',
            'en' => '/en/puzzle/{puzzleId}/scanned-barcode',
            'es' => '/es/puzzle/{puzzleId}/scanned-barcode',
            'ja' => '/ja/puzzle/{puzzleId}/scanned-barcode',
            'fr' => '/fr/puzzle/{puzzleId}/scanned-barcode',
            'de' => '/de/puzzle/{puzzleId}/scanned-barcode',
        ],
        name: 'link_scanned_barcode',
        methods: ['POST'],
    )]
    #[IsGranted('IS_AUTHENTICATED_REMEMBERED')]
    public function __invoke(Request $request, string $puzzleId): Response
    {
        if (Uuid::isValid($puzzleId) === false) {
            throw new PuzzleNotFound();
        }

        if ($this->isCsrfTokenValid(self::CSRF_TOKEN_ID, $request->request->getString('_token')) === false) {
            throw $this->createAccessDeniedException();
        }

        $profile = $this->retrieveLoggedUserProfile->getProfile() ?? throw $this->createAccessDeniedException();
        $puzzleId = strtolower($puzzleId);
        $code = trim($request->request->getString('ean'));

        // The handler writes the code at once only while the puzzle has none (LinkEanToPuzzleHandler) - read before,
        // so the answer says which of the two happened
        $puzzle = $this->getPuzzleOverview->byId($puzzleId);
        $hadCode = EanList::fromStored($puzzle->puzzleEan)->isEmpty() === false;

        try {
            $this->messageBus->dispatch(new LinkEanToPuzzle($puzzleId, $profile->playerId, $code));
        } catch (HandlerFailedException $e) {
            // Nothing of a puzzle not everybody may see: then it stays at the message
            if ($e->getPrevious() instanceof EanAlreadyAssigned && $request->query->getBoolean('card')) {
                $others = $this->otherPuzzlesWithBarcode->than($puzzleId, $code);

                if ($others !== []) {
                    $request->setRequestFormat(TurboBundle::STREAM_FORMAT);

                    return $this->render('puzzle-report/_barcode_scanned_stream.html.twig', [
                        'puzzle_id' => $puzzleId,
                        'puzzle' => $puzzle,
                        'outcome' => 'taken',
                        'code' => $code,
                        'others' => $others,
                        'joins' => count($others) === 1 && $this->justAddedPuzzle->needsModeratorBecause($puzzleId, $others[0]->puzzleId, $profile->playerId, $code) === [],
                        'return' => ReturnUrl::tryFrom($request->query->getString('return'))?->__toString(),
                    ], new Response(status: Response::HTTP_UNPROCESSABLE_ENTITY));
                }
            }

            return $this->failed($request, $puzzleId, match (true) {
                $e->getPrevious() instanceof EanAlreadyAssigned => 'puzzles_needing_improvement.scan.already_assigned',
                $e->getPrevious() instanceof InvalidEan => 'puzzles_needing_improvement.scan.invalid',
                default => 'puzzles_needing_improvement.scan.failed',
            });
        } catch (PuzzleNotFound) {
            // A puzzle a competition keeps secret (arrives unwrapped, UnwrapHttpExceptionMiddleware) - answered like
            // any other failure
            return $this->failed($request, $puzzleId, 'puzzles_needing_improvement.scan.failed');
        }

        $request->setRequestFormat(TurboBundle::STREAM_FORMAT);

        return $this->render('puzzle-report/_barcode_scanned_stream.html.twig', [
            'puzzle_id' => $puzzleId,
            'outcome' => $hadCode ? 'proposed' : 'added',
            'code' => $code,
        ]);
    }

    private function failed(Request $request, string $puzzleId, string $message): Response
    {
        $request->setRequestFormat(TurboBundle::STREAM_FORMAT);

        return $this->render('puzzle-report/_barcode_scanned_stream.html.twig', [
            'puzzle_id' => $puzzleId,
            'outcome' => 'failed',
            'message' => $this->translator->trans($message),
        ], new Response(status: Response::HTTP_UNPROCESSABLE_ENTITY));
    }
}
