<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\PuzzleReport;

use Psr\Log\LoggerInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Exceptions\PuzzleNotFound;
use SpeedPuzzling\Web\Query\GetPuzzleOverview;
use SpeedPuzzling\Web\Services\OtherPuzzlesWithBarcode;
use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;
use SpeedPuzzling\Web\Services\SamePuzzle\JoinedPuzzleMessage;
use SpeedPuzzling\Web\Services\SamePuzzle\SamePuzzleAnswer;
use SpeedPuzzling\Web\Services\SecretPuzzleAccess;
use SpeedPuzzling\Web\Value\ReturnUrl;
use SpeedPuzzling\Web\Value\SamePuzzleOutcome;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Contracts\Translation\TranslatorInterface;
use Symfony\UX\Turbo\TurboBundle;
use Throwable;

/**
 * "Yes, the same" of the player who has just added the puzzle (JustAddedPuzzle): the two are one at once, and the page comes
 * again with the older puzzle, in the place of the old one. Every other answer stays on the page, as a stream for its card.
 */
final class JoinSamePuzzleController extends AbstractController
{
    public function __construct(
        readonly private SecretPuzzleAccess $secretPuzzleAccess,
        readonly private GetPuzzleOverview $getPuzzleOverview,
        readonly private OtherPuzzlesWithBarcode $otherPuzzlesWithBarcode,
        readonly private SamePuzzleAnswer $samePuzzleAnswer,
        readonly private JoinedPuzzleMessage $joinedPuzzleMessage,
        readonly private RetrieveLoggedUserProfile $retrieveLoggedUserProfile,
        readonly private TranslatorInterface $translator,
        readonly private LoggerInterface $logger,
    ) {
    }

    #[Route(
        path: [
            'cs' => '/puzzle/{puzzleId}/stejne-puzzle/spojit',
            'en' => '/en/puzzle/{puzzleId}/same-puzzle/join',
            'es' => '/es/puzzle/{puzzleId}/same-puzzle/join',
            'ja' => '/ja/puzzle/{puzzleId}/same-puzzle/join',
            'fr' => '/fr/puzzle/{puzzleId}/same-puzzle/join',
            'de' => '/de/puzzle/{puzzleId}/same-puzzle/join',
        ],
        name: 'same_puzzle_join',
        methods: ['POST'],
    )]
    #[IsGranted('IS_AUTHENTICATED_REMEMBERED')]
    public function __invoke(Request $request, string $puzzleId): Response
    {
        if (Uuid::isValid($puzzleId) === false) {
            throw new PuzzleNotFound();
        }

        if ($this->isCsrfTokenValid(ReportSamePuzzleController::CSRF_TOKEN_ID, $request->request->getString('_token')) === false) {
            throw $this->createAccessDeniedException();
        }

        $profile = $this->retrieveLoggedUserProfile->getProfile() ?? throw $this->createAccessDeniedException();
        $puzzleId = strtolower($puzzleId);
        [$ean, $otherId] = [$request->request->getString('ean'), $request->request->getString('other')];

        if ($this->samePuzzleAnswer->onePuzzle($puzzleId, $otherId) !== null) {
            return $this->joined($request, $puzzleId, $otherId, $profile->playerId);
        }

        $this->secretPuzzleAccess->assertVisible($puzzleId, alsoWhileImageHidden: true);

        // Before the merge: a refused one closes the entity manager
        $puzzle = $this->getPuzzleOverview->byId($puzzleId);
        $others = $this->otherPuzzlesWithBarcode->than($puzzleId, $ean);

        try {
            // The barcode went off the other puzzle, or the other one is not for everybody to see: a moderator can tell
            $outcome = $this->otherPuzzlesWithBarcode->one($puzzleId, $ean, $otherId) !== null
                ? $this->samePuzzleAnswer->join($puzzleId, $otherId, $ean, $profile->playerId)
                : SamePuzzleOutcome::NeedsModerator;
        } catch (Throwable $e) {
            $this->logger->error('Joining a just added puzzle with the older one failed', ['exception' => $e, 'puzzleId' => $puzzleId]);
            $outcome = null;
        }

        if ($outcome === SamePuzzleOutcome::Joined) {
            return $this->joined($request, $puzzleId, $otherId, $profile->playerId);
        }

        $request->setRequestFormat(TurboBundle::STREAM_FORMAT);

        if ($outcome === SamePuzzleOutcome::NeedsModerator && $others !== []) {
            // Somebody has used the puzzle meanwhile: the card stays, with the window open over it
            return $this->render('puzzle-report/_barcode_scanned_stream.html.twig', [
                'puzzle_id' => $puzzleId,
                'puzzle' => $puzzle,
                'outcome' => 'taken',
                'code' => $ean,
                'others' => $others,
                'opens' => true,
            ], new Response(status: Response::HTTP_UNPROCESSABLE_ENTITY));
        }

        if ($outcome === SamePuzzleOutcome::Reported || $outcome === SamePuzzleOutcome::ReportedAlready) {
            return $this->render('puzzle-report/_stream.html.twig', [
                'puzzle_id' => $puzzleId,
                'message' => $this->translator->trans($outcome === SamePuzzleOutcome::Reported ? 'puzzle_report.same_puzzle.sent' : 'puzzle_report.flash.duplicate_reported_already'),
                'reported_same' => true,
            ]);
        }

        return $this->render('puzzle-report/_barcode_scanned_stream.html.twig', [
            'puzzle_id' => $puzzleId,
            'outcome' => 'failed',
            'message' => $this->translator->trans('puzzle_report.same_puzzle.failed'),
        ], new Response(status: Response::HTTP_UNPROCESSABLE_ENTITY));
    }

    /**
     * The page the card stood on when that stays (a result's), else the older puzzle's.
     */
    private function joined(Request $request, string $puzzleId, string $otherId, string $playerId): Response
    {
        $onePuzzle = $this->samePuzzleAnswer->onePuzzle($puzzleId, $otherId) ?? $otherId;
        $this->addFlash('success', $this->joinedPuzzleMessage->for($onePuzzle, $playerId));
        $page = ReturnUrl::tryFrom($request->request->getString('return'));

        return $page !== null
            ? $this->redirect((string) $page, Response::HTTP_SEE_OTHER)
            : $this->redirectToRoute('puzzle_detail', ['puzzleId' => $onePuzzle], Response::HTTP_SEE_OTHER);
    }
}
