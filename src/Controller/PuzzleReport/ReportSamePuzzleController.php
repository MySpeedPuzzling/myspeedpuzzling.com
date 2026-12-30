<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\PuzzleReport;

use Psr\Log\LoggerInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Exceptions\PuzzleIsStillSecret;
use SpeedPuzzling\Web\Exceptions\PuzzleNotFound;
use SpeedPuzzling\Web\Query\GetPuzzleOverview;
use SpeedPuzzling\Web\Services\OtherPuzzlesWithBarcode;
use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;
use SpeedPuzzling\Web\Services\SamePuzzle\JoinedPuzzleMessage;
use SpeedPuzzling\Web\Services\SamePuzzle\SamePuzzleAnswer;
use SpeedPuzzling\Web\Services\SecretPuzzleAccess;
use SpeedPuzzling\Web\Value\SamePuzzleOutcome;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Contracts\Translation\TranslatorInterface;
use Symfony\UX\Turbo\TurboBundle;
use Throwable;

/**
 * "Send" in the window "The same puzzle twice" (SamePuzzleWindowController): a report of a duplicate that knows the scanned barcode.
 */
final class ReportSamePuzzleController extends AbstractController
{
    public const string CSRF_TOKEN_ID = 'same_puzzle';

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
            'cs' => '/puzzle/{puzzleId}/stejne-puzzle',
            'en' => '/en/puzzle/{puzzleId}/same-puzzle',
            'es' => '/es/puzzle/{puzzleId}/same-puzzle',
            'ja' => '/ja/puzzle/{puzzleId}/same-puzzle',
            'fr' => '/fr/puzzle/{puzzleId}/same-puzzle',
            'de' => '/de/puzzle/{puzzleId}/same-puzzle',
        ],
        name: 'same_puzzle_report',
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
        [$ean, $otherId] = [$request->request->getString('ean'), $request->request->getString('other')];
        $onePuzzle = $this->samePuzzleAnswer->onePuzzle($puzzleId, $otherId);

        if ($onePuzzle !== null) {
            return $this->joined($request, $onePuzzle, $profile->playerId);
        }

        $this->secretPuzzleAccess->assertVisible($puzzleId, alsoWhileImageHidden: true);
        $other = $this->otherPuzzlesWithBarcode->one($puzzleId, $ean, $otherId);

        if ($other === null) {
            return $this->redirectToRoute('puzzle_suggest_change', ['puzzleId' => $puzzleId, 'tab' => 'report'], Response::HTTP_SEE_OTHER);
        }

        $outcome = $problem = null;

        try {
            $outcome = $this->samePuzzleAnswer->report($puzzleId, $otherId, $ean, $profile->playerId);
        } catch (PuzzleIsStillSecret) {
            $problem = 'puzzle_report.flash.secret_puzzle_involved';
        } catch (Throwable $e) {
            if ($e instanceof NotFoundHttpException) {
                throw $e;
            }

            $this->logger->error('A report of the same puzzle after a scanned barcode failed', ['exception' => $e, 'puzzleId' => $puzzleId]);
            $problem = 'puzzle_report.same_puzzle.failed';
        }

        if ($problem !== null) {
            return $this->render('puzzle-report/same_puzzle_modal.html.twig', [
                'puzzle' => $this->getPuzzleOverview->byId($puzzleId),
                'other' => $other,
                'code' => $ean,
                'problem' => $this->translator->trans($problem),
            ], new Response(status: Response::HTTP_UNPROCESSABLE_ENTITY));
        }

        if ($outcome === SamePuzzleOutcome::Joined) {
            return $this->joined($request, $this->samePuzzleAnswer->onePuzzle($puzzleId, $otherId) ?? $otherId, $profile->playerId);
        }

        $message = $this->translator->trans($outcome === SamePuzzleOutcome::ReportedAlready
            ? 'puzzle_report.flash.duplicate_reported_already'
            : 'puzzle_report.same_puzzle.sent');

        if ($this->isInWindow($request)) {
            $request->setRequestFormat(TurboBundle::STREAM_FORMAT);

            return $this->render('puzzle-report/_stream.html.twig', ['puzzle_id' => strtolower($puzzleId), 'message' => $message, 'reported_same' => true]);
        }

        $this->addFlash('success', $message);

        return $this->redirectToRoute('puzzle_detail', ['puzzleId' => $puzzleId], Response::HTTP_SEE_OTHER);
    }

    private function joined(Request $request, string $onePuzzle, string $playerId): Response
    {
        $this->addFlash('success', $this->joinedPuzzleMessage->for($onePuzzle, $playerId));

        if ($this->isInWindow($request)) {
            $request->setRequestFormat(TurboBundle::STREAM_FORMAT);

            return $this->render('puzzle-report/_joined_stream.html.twig', ['puzzle_id' => $onePuzzle]);
        }

        return $this->redirectToRoute('puzzle_detail', ['puzzleId' => $onePuzzle], Response::HTTP_SEE_OTHER);
    }

    private function isInWindow(Request $request): bool
    {
        return $request->headers->get('Turbo-Frame') === 'modal-frame' && TurboBundle::STREAM_FORMAT === $request->getPreferredFormat();
    }
}
