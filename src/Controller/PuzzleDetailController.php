<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller;

use SpeedPuzzling\Web\Services\SecretPuzzleAccess;
use SpeedPuzzling\Web\Services\WholeBox;
use SpeedPuzzling\Web\Exceptions\PuzzleNotFound;
use SpeedPuzzling\Web\Query\GetPendingPuzzleProposals;
use SpeedPuzzling\Web\Query\GetPuzzleBoxes;
use SpeedPuzzling\Web\Query\GetSolveXpDisplayInfo;
use SpeedPuzzling\Web\Query\GetPuzzleCollections;
use SpeedPuzzling\Web\Query\GetPuzzleDifficulty;
use SpeedPuzzling\Web\Query\GetPuzzleOverview;
use SpeedPuzzling\Web\Query\GetPuzzleQa;
use SpeedPuzzling\Web\Query\GetPuzzleQaWriteContext;
use SpeedPuzzling\Web\Services\PuzzleQa\PuzzleQaFeature;
use SpeedPuzzling\Web\Value\PuzzleQaLanguage;
use SpeedPuzzling\Web\Query\GetPuzzleRedirect;
use SpeedPuzzling\Web\Query\GetPuzzleSummary;
use SpeedPuzzling\Web\Query\GetPuzzlesNeedingImprovement;
use SpeedPuzzling\Web\Security\PuzzleModerationVoter;
use SpeedPuzzling\Web\Query\GetRelatedPuzzles;
use SpeedPuzzling\Web\Query\GetSharedResultPhotos;
use SpeedPuzzling\Web\Query\GetSellSwapListItems;
use SpeedPuzzling\Web\Query\GetTags;
use SpeedPuzzling\Web\Query\GetUserPuzzleStatuses;
use SpeedPuzzling\Web\Results\PuzzleCatalogueLinks;
use SpeedPuzzling\Web\Results\PuzzleMarketplaceOffer;
use SpeedPuzzling\Web\Services\CatalogueStatsProvider;
use SpeedPuzzling\Web\Services\Insights\EstimateCardBuilder;
use SpeedPuzzling\Web\Services\Insights\ResolvePersonalEstimates;
use SpeedPuzzling\Web\Value\EstimateCardRequest;
use SpeedPuzzling\Web\Value\LineUpKind;
use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;
use SpeedPuzzling\Web\Services\PuzzlePictures\SharedBoxPicture;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Core\User\UserInterface;
use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Value\PiecesRange;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

final class PuzzleDetailController extends AbstractController
{
    public function __construct(
        readonly private GetPuzzleOverview $getPuzzleOverview,
        readonly private GetUserPuzzleStatuses $getUserPuzzleStatuses,
        readonly private GetPuzzleRedirect $getPuzzleRedirect,
        readonly private GetTags $getTags,
        readonly private GetPuzzleCollections $getPuzzleCollections,
        readonly private RetrieveLoggedUserProfile $retrieveLoggedUserProfile,
        readonly private GetSellSwapListItems $getSellSwapListItems,
        readonly private GetPendingPuzzleProposals $getPendingPuzzleProposals,
        readonly private ClockInterface $clock,
        readonly private GetPuzzleDifficulty $getPuzzleDifficulty,
        readonly private GetRelatedPuzzles $getRelatedPuzzles,
        readonly private GetPuzzleSummary $getPuzzleSummary,
        readonly private CatalogueStatsProvider $catalogueStatsProvider,
        readonly private SecretPuzzleAccess $secretPuzzleAccess,
        readonly private ResolvePersonalEstimates $resolvePersonalEstimates,
        readonly private EstimateCardBuilder $estimateCardBuilder,
        readonly private GetPuzzlesNeedingImprovement $getPuzzlesNeedingImprovement,
        readonly private GetSharedResultPhotos $getSharedResultPhotos,
        readonly private PuzzleQaFeature $puzzleQaFeature,
        readonly private GetPuzzleQa $getPuzzleQa,
        readonly private GetPuzzleQaWriteContext $getPuzzleQaWriteContext,
        readonly private GetPuzzleBoxes $getPuzzleBoxes,
        readonly private GetSolveXpDisplayInfo $getSolveXpDisplayInfo,
    ) {
    }

    #[Route(
        path: [
            'cs' => '/puzzle/{puzzleId}',
            'en' => '/en/puzzle/{puzzleId}',
            'es' => '/es/puzzle/{puzzleId}',
            'ja' => '/ja/パズル/{puzzleId}',
            'fr' => '/fr/puzzle/{puzzleId}',
            'de' => '/de/puzzle/{puzzleId}',
        ],
        name: 'puzzle_detail',
    )]
    public function __invoke(string $puzzleId, #[CurrentUser] null|UserInterface $user, Request $request): Response
    {
        // A puzzle a competition keeps secret answers 404 to everybody but its organisers (SecretPuzzleAccess)
        $this->secretPuzzleAccess->assertVisible($puzzleId);

        try {
            $puzzle = $this->getPuzzleOverview->byId($puzzleId);
        } catch (PuzzleNotFound $exception) {
            $survivorPuzzleId = $this->getPuzzleRedirect->findSurvivorPuzzleId($puzzleId);

            if ($survivorPuzzleId !== null) {
                return $this->redirectToRoute('puzzle_detail', [
                    'puzzleId' => $survivorPuzzleId,
                ], Response::HTTP_MOVED_PERMANENTLY);
            }

            throw $exception;
        }

        $loggedPlayer = $this->retrieveLoggedUserProfile->getProfile();
        $puzzleStatuses = $this->getUserPuzzleStatuses->byPlayerId($loggedPlayer?->playerId);

        $puzzleCollections = [];
        if ($loggedPlayer !== null) {
            $puzzleCollections = $this->getPuzzleCollections->byPlayerAndPuzzle($loggedPlayer->playerId, $puzzleId);
        }

        $isImageHidden = $puzzle->hideImageUntil !== null && $puzzle->hideImageUntil > $this->clock->now();
        // Only its organisers see a puzzle a competition keeps secret - nothing to send anybody else until it is revealed
        $isShareable = $puzzle->hideUntil === null || $puzzle->hideUntil <= $this->clock->now();

        $puzzleDifficulty = $this->getPuzzleDifficulty->byPuzzleId($puzzleId);

        // Personal time estimates (docs/features/insights/estimates.md): null for a guest. The estimate card shows the
        // prediction (the same number, from the same calculator); the Insights panel has none of its own
        $estimates = $this->resolvePersonalEstimates->forViewer($loggedPlayer, [$puzzleId]);
        $estimate = $estimates?->of($puzzleId);
        $collectionContext = null;

        if ($estimate !== null && $loggedPlayer !== null && in_array($puzzle->puzzleId, $puzzleStatuses->collection, true)) {
            $collectionContext = $this->resolvePersonalEstimates->collectionContext($loggedPlayer, $estimate);
        }

        // The card's Solo · Pair · Team switch (docs/features/pair-team-predictions/README.md): a choice made in the
        // apps' native chooser comes back as a visit of this page (`estimates`, `estimates_team`, `estimates_with`), a
        // result's link says its kind (`estimates_result`) - until the viewer taps another tab (`estimates_at`)
        $asked = $loggedPlayer !== null && EstimateCardRequest::isOver($request->query->all()['estimates_at'] ?? null, $loggedPlayer->estimateCardTabChosenAt)
            ? []
            : $request->query->all();
        $askedTeamId = $asked['estimates_team'] ?? null;
        $estimateCard = $estimates !== null && $loggedPlayer !== null
            ? $this->estimateCardBuilder->build(
                $loggedPlayer,
                $puzzleId,
                $puzzle->piecesCount,
                $estimates,
                LineUpKind::fromQuery($asked['estimates'] ?? null),
                is_string($askedTeamId) && $askedTeamId !== '' ? $askedTeamId : null,
                EstimateCardRequest::fromQuery($asked['estimates_with'] ?? null),
                $collectionContext,
                LineUpKind::fromQuery($asked['estimates_result'] ?? null),
            )
            : null;

        // Only a brand × pieces page can be at stake, and the brand hub stats
        // (which tell whether it is indexable) are cached per brand for 6 hours
        $brandHub = null;
        if ($puzzle->manufacturerSlug !== null && in_array(PiecesRange::classOf($puzzle->piecesCount), PiecesPuzzlesController::ALLOWED_PIECES, true)) {
            $brandHub = $this->catalogueStatsProvider->brandHub($puzzle->manufacturerSlug);
        }

        $marketplaceOffers = $this->getSellSwapListItems->marketplaceOffersByPuzzleId($puzzleId);

        // "More … puzzles" and "About this puzzle" are for search engines and guests only: a signed-in player has
        // every fact higher up (Details, the leaderboard strip) and finds puzzles their own ways (Jan, 2026-10-02).
        // Crawlers come signed out, so they see exactly what a guest sees
        $showSeoSections = $user === null;

        // "Pending proposal" (and its link to the proposals) is moderation in progress - for signed-in players only
        // (a player profile, the same rule as the improvement list's "suggested" badges; Jan, 2026-12-04). Guests get
        // the page without it, the one a shared cache may keep (AnonymousCacheHeadersSubscriber)
        $hasPendingProposals = $loggedPlayer !== null && $this->getPendingPuzzleProposals->hasPendingForPuzzle($puzzleId);

        // What the puzzle misses, for signed-in players (docs/features/puzzles-needing-improvement.md "Puzzle page hint") -
        // one primary-key lookup, none while a suggestion waits; the wrong-picture mark only for admins and community
        // moderators
        $viewerModerates = $loggedPlayer !== null && $this->isGranted(PuzzleModerationVoter::PUZZLE_MODERATION_ACCESS);
        $improvementHint = $loggedPlayer !== null && $hasPendingProposals === false
            ? $this->getPuzzlesNeedingImprovement->hintForPuzzle($puzzleId, $viewerModerates)
            : null;

        // "Tips and questions" (docs/features/home-feed/phase-5-puzzle-qa.md): one statement while FEED_QA is visible to
        // the viewer and the puzzle is approved (D-unapproved) - otherwise null and the page is statement for statement
        // what it was. A guest reads tips and answered questions anonymously - the same for every guest, so the shared
        // edge cache keeps the page as before ("As built: the guest view")
        $puzzleQa = null;
        $puzzleQaSolved = false;
        if ($puzzle->puzzleApproved && $this->puzzleQaFeature->isVisible()) {
            $puzzleQa = $this->getPuzzleQa->sectionOf($puzzleId, $loggedPlayer?->playerId, PuzzleQaLanguage::ofLocale($request->getLocale()));
            // "Add your tip" uses the tip gate's own "solved" (no relay leg, no time waiting for verification) - one
            // statement, and only for a player whose statuses already say solved (the gate is the stricter of the two)
            $puzzleQaSolved = $loggedPlayer !== null
                && $puzzleStatuses->isSolved($puzzleId)
                && $this->getPuzzleQaWriteContext->hasSolved($loggedPlayer->playerId, $puzzleId);
        }

        $puzzleBoxes = $this->getPuzzleBoxes->ofPuzzle($puzzleId);
        $puzzleSummary = $this->getPuzzleSummary->forPuzzle($puzzleId);

        // Beside the main picture (docs/features/puzzle-pictures.md): the puzzle's own box picture, else the one of the box
        // it is sold in with others. Nothing while the puzzle or its picture is hidden, for its organisers too
        $boxPicture = $puzzle->puzzleImage !== null && $isImageHidden === false && $isShareable
            ? $puzzleSummary->boxPicture->path ?? SharedBoxPicture::boxOf($puzzleBoxes)?->image
            : null;

        return $this->render('puzzle_detail.html.twig', [
            'puzzle' => $puzzle,
            'puzzle_statuses' => $puzzleStatuses,
            'tags' => $this->getTags->forPuzzle($puzzleId),
            'puzzle_collections' => $puzzleCollections,
            // "Solved 3×" and the XP of the next solve - counted once for both
            'solve_count' => $loggedPlayer === null ? 0 : $this->getSolveXpDisplayInfo->countPlayerSolvesOfPuzzle($loggedPlayer->playerId, $puzzleId),
            'logged_player' => $loggedPlayer,
            'offers_count' => $this->getSellSwapListItems->countByPuzzleId($puzzleId),
            'marketplace_offers' => $marketplaceOffers,
            'lowest_offer_prices' => PuzzleMarketplaceOffer::lowestPricePerCurrency($marketplaceOffers),
            'has_pending_proposals' => $hasPendingProposals,
            'viewer_moderates' => $viewerModerates,
            'is_image_hidden' => $isImageHidden,
            'is_shareable' => $isShareable,
            'puzzle_difficulty' => $puzzleDifficulty,
            'estimates' => $estimates,
            'estimate_collection_context' => $collectionContext,
            'estimate_card' => $estimateCard,
            'show_seo_sections' => $showSeoSections,
            'related' => $showSeoSections ? $this->getRelatedPuzzles->forPuzzleCached($puzzle->manufacturerId, $puzzle->piecesCount, $puzzleId) : null,
            'puzzle_summary' => $puzzleSummary,
            'box_picture' => $boxPicture,
            'catalogue_links' => PuzzleCatalogueLinks::forPuzzle($puzzle, $brandHub),
            'improvement_hint' => $improvementHint,
            // "Photos from players" (docs/features/result-photos.md "As built: phase 3"): one cheap statement counts them
            // for the link under the puzzle's box
            'result_photos' => $this->getSharedResultPhotos->summaryOfPuzzle($puzzleId),
            // The other puzzles of its box (docs/features/multi-box/README.md) - nothing for a puzzle sold alone
            'puzzle_boxes' => $puzzleBoxes,
            'is_in_shared_box' => WholeBox::withOthers($puzzleBoxes, $puzzleId) !== [],
            'puzzle_qa' => $puzzleQa,
            'puzzle_qa_solved' => $puzzleQaSolved,
        ]);
    }
}
