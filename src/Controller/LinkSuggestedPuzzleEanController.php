<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller;

use Psr\Log\LoggerInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Exceptions\EanAlreadyAssigned;
use SpeedPuzzling\Web\Exceptions\InvalidEan;
use SpeedPuzzling\Web\Exceptions\PuzzleNotFound;
use SpeedPuzzling\Web\Message\LinkEanToPuzzle;
use SpeedPuzzling\Web\Query\FindPuzzlesByExactEan;
use SpeedPuzzling\Web\Query\FindPuzzlesLikeIcecatProduct;
use SpeedPuzzling\Web\Results\MissedScanSuggestion;
use SpeedPuzzling\Web\Results\PuzzleOverview;
use SpeedPuzzling\Web\Services\Icecat\IcecatLookup;
use SpeedPuzzling\Web\Services\MissedScanSuggestions;
use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;
use SpeedPuzzling\Web\Value\Ean;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Messenger\Exception\HandlerFailedException;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Csrf\CsrfToken;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * "This one" of a missed scan in the add form (docs/features/barcode-scanner/missed-scan-suggestions.md): the player
 * saved the form with a puzzle the scan suggested, so the scanned code goes on that puzzle with multiscan's linking
 * policy (LinkEanToPuzzle - written at once and self-approved while the puzzle has no code, karma included; a pending
 * proposal when it has another one; refused when another puzzle carries it). The form's own save is never touched:
 * the browser sends this beside it (`keepalive`), and an answer is never shown.
 *
 * Only a puzzle the server itself suggests for the code is linked - the same suggestion is computed again (another player's
 * pick that waits for a moderator, brand code in the code, else Open Icecat's cached answer), so the endpoint cannot put an arbitrary code on an arbitrary puzzle.
 * `alsoOnOtherPuzzles` (docs/features/barcode-scanner/shared-barcodes.md): the player turned down the puzzle the code
 * finds and picked this one - only for a code another puzzle carries, and only ever a proposal a moderator decides.
 * JSON + the `X-CSRF-Token` header (stateless id `scan_suggestion_link`).
 */
#[IsGranted('IS_AUTHENTICATED_REMEMBERED')]
final class LinkSuggestedPuzzleEanController extends AbstractController
{
    public const string CSRF_TOKEN_ID = 'scan_suggestion_link';

    public function __construct(
        readonly private MessageBusInterface $messageBus,
        readonly private RetrieveLoggedUserProfile $retrieveLoggedUserProfile,
        readonly private CsrfTokenManagerInterface $csrfTokenManager,
        readonly private MissedScanSuggestions $missedScanSuggestions,
        readonly private FindPuzzlesLikeIcecatProduct $findPuzzlesLikeIcecatProduct,
        readonly private FindPuzzlesByExactEan $findPuzzlesByExactEan,
        readonly private IcecatLookup $icecatLookup,
        #[Autowire(service: 'monolog.logger.barcode_scanner')]
        readonly private LoggerInterface $logger,
    ) {
    }

    #[Route(
        path: '/{_locale}/scan-suggestion/{puzzleId}/link',
        name: 'link_suggested_puzzle_ean',
        methods: ['POST'],
    )]
    public function __invoke(Request $request, string $puzzleId): JsonResponse
    {
        if ($this->csrfTokenManager->isTokenValid(new CsrfToken(self::CSRF_TOKEN_ID, (string) $request->headers->get('X-CSRF-Token', ''))) === false) {
            return self::refuse('invalid_csrf_token', Response::HTTP_FORBIDDEN);
        }

        $profile = $this->retrieveLoggedUserProfile->getProfile();

        if ($profile === null) {
            return self::refuse('sign_in_required', Response::HTTP_UNAUTHORIZED);
        }

        $body = json_decode(substr($request->getContent(), 0, 1024), associative: true);
        $ean = is_array($body) && is_string($body['ean'] ?? null) ? Ean::tryFrom($body['ean']) : null;

        if ($ean === null || Uuid::isValid($puzzleId) === false) {
            return self::refuse('invalid_request', Response::HTTP_BAD_REQUEST);
        }

        $puzzleId = strtolower($puzzleId);

        $alsoOnOtherPuzzles = ($body['alsoOnOtherPuzzles'] ?? false) === true;
        // Picked by name after a code no puzzle has: any puzzle, because a moderator sees it before anything is written
        $proposeOnly = ($body['proposeOnly'] ?? false) === true;

        $allowed = match (true) {
            $proposeOnly => true,
            $alsoOnOtherPuzzles => $this->findPuzzlesByExactEan->ids($ean) !== [],
            default => $this->isSuggested($ean->normalized(), $puzzleId, $profile->playerId),
        };

        if ($allowed === false) {
            return self::refuse('not_suggested', Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        try {
            // With its leading zeros: a UPC-A like 036000291452 is no barcode without them, the handler refused it
            $this->messageBus->dispatch(new LinkEanToPuzzle($puzzleId, $profile->playerId, $ean->digits, $alsoOnOtherPuzzles, $proposeOnly));
        } catch (HandlerFailedException $e) {
            $reason = match (true) {
                $e->getPrevious() instanceof EanAlreadyAssigned => 'already_assigned',
                $e->getPrevious() instanceof InvalidEan => 'invalid_ean',
                default => throw $e,
            };

            // Another player linked it meanwhile - routine, nothing to look at
            $this->logger->info('Suggested puzzle not linked', ['reason' => $reason, 'puzzle_id' => $puzzleId]);

            return self::refuse($reason, Response::HTTP_CONFLICT);
        } catch (PuzzleNotFound) {
            return self::refuse('not_suggested', Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        return new JsonResponse(['linked' => true]);
    }

    private function isSuggested(string $ean, string $puzzleId, string $playerId): bool
    {
        $byId = static fn (PuzzleOverview $puzzle): bool => $puzzle->puzzleId === $puzzleId;

        // Never the player's own waiting suggestion: one player cannot confirm it to themselves
        if (array_any($this->missedScanSuggestions->forCode($ean, $playerId), static fn (MissedScanSuggestion $suggestion): bool => $byId($suggestion->puzzle))) {
            return true;
        }

        $product = $this->icecatLookup->byEan($ean);

        if ($product === null) {
            return false;
        }

        $brandIds = array_column($this->findPuzzlesLikeIcecatProduct->brands($ean, $product), 'id');

        return array_filter($this->findPuzzlesLikeIcecatProduct->byProduct($product, $brandIds), $byId) !== [];
    }

    private static function refuse(string $error, int $status): JsonResponse
    {
        return new JsonResponse(['linked' => false, 'error' => $error], $status);
    }
}
