<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\Estimates;

use SpeedPuzzling\Web\Query\GetPuzzleOverview;
use SpeedPuzzling\Web\Services\Insights\EstimateCardBuilder;
use SpeedPuzzling\Web\Services\Insights\ResolvePersonalEstimates;
use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;
use SpeedPuzzling\Web\Services\SecretPuzzleAccess;
use SpeedPuzzling\Web\Value\EstimateCardRequest;
use SpeedPuzzling\Web\Value\LineUpKind;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * The puzzle page's estimate card alone, as its Turbo frame (`estimate-card`): the Solo · Pair · Team switch and the
 * web chooser re-render only the card, never the page (docs/features/pair-team-predictions/README.md). Nothing but the
 * frame - a guest or a puzzle kept secret gets 404.
 */
final class PuzzleEstimateCardController extends AbstractController
{
    public function __construct(
        readonly private RetrieveLoggedUserProfile $retrieveLoggedUserProfile,
        readonly private SecretPuzzleAccess $secretPuzzleAccess,
        readonly private GetPuzzleOverview $getPuzzleOverview,
        readonly private ResolvePersonalEstimates $resolvePersonalEstimates,
        readonly private EstimateCardBuilder $estimateCardBuilder,
    ) {
    }

    #[Route(path: '/{_locale}/puzzle/{puzzleId}/estimate-card', name: 'puzzle_estimate_card', methods: ['GET'])]
    public function __invoke(string $puzzleId, Request $request): Response
    {
        $viewer = $this->retrieveLoggedUserProfile->getProfile();

        if ($viewer === null) {
            throw $this->createNotFoundException();
        }

        $this->secretPuzzleAccess->assertVisible($puzzleId);
        $puzzle = $this->getPuzzleOverview->byId($puzzleId);
        $tab = LineUpKind::fromQuery($request->query->get('tab'));
        $solo = $this->resolvePersonalEstimates->forViewer($viewer, [$puzzleId]);
        $estimate = $solo?->of($puzzleId);
        // The collection line belongs to the Solo tab only
        $context = $estimate !== null && ($tab ?? LineUpKind::Solo) === LineUpKind::Solo ? $this->resolvePersonalEstimates->collectionContext($viewer, $estimate) : null;

        $card = $solo !== null ? $this->estimateCardBuilder->build(
            $viewer,
            $puzzleId,
            $puzzle->piecesCount,
            $solo,
            $tab,
            $request->query->getString('team') ?: null,
            EstimateCardRequest::fromQuery($request->query->all()['with'] ?? null),
            $context,
        ) : null;

        $response = $this->render('insights/estimate/_card.html.twig', ['card' => $card]);
        $response->headers->set('Cache-Control', 'private, no-store');

        return $response;
    }
}
