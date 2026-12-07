<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller;

use SpeedPuzzling\Web\Query\FindPuzzlesLikeIcecatProduct;
use SpeedPuzzling\Web\Services\Icecat\IcecatLookup;
use SpeedPuzzling\Web\Services\ScanSuggestionRows;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * The second try of a missed scan (docs/features/barcode-scanner/missed-scan-suggestions.md, "Open Icecat"): asked by
 * the add form's scanner only when the barcode lookup found no puzzle and suggested none. Answers what Open Icecat
 * says the code is and the catalogue's puzzles that are that product - or `{found: false}` for anything else: Icecat
 * switched off, not knowing it, slow or down (IcecatLookup gives up after 2.5 s). Never an error status - the page
 * then shows today's "not found" as if it had not asked.
 */
#[IsGranted('IS_AUTHENTICATED_REMEMBERED')]
final class SearchPuzzleByEanIcecatController extends AbstractController
{
    public function __construct(
        readonly private IcecatLookup $icecatLookup,
        readonly private FindPuzzlesLikeIcecatProduct $findPuzzlesLikeIcecatProduct,
        readonly private ScanSuggestionRows $scanSuggestionRows,
    ) {
    }

    #[Route(
        path: '/{_locale}/puzzle-by-ean-icecat/{ean}',
        name: 'puzzle_by_ean_icecat',
        requirements: ['ean' => '\d{8,14}'],
        methods: ['GET'],
    )]
    public function __invoke(Request $request, string $ean): JsonResponse
    {
        $product = $this->icecatLookup->byEan($ean);

        if ($product === null) {
            return self::answer(['found' => false]);
        }

        $brands = $this->findPuzzlesLikeIcecatProduct->brands($ean, $product);
        $puzzles = $this->findPuzzlesLikeIcecatProduct->byProduct($product, array_column($brands, 'id'));

        return self::answer([
            'found' => true,
            'product' => $product->toArray(),
            // Ours when exactly one brand is it - the form selects it for "Add it"
            'brand' => count($brands) === 1 ? $brands[0] : null,
            'candidates' => $this->scanSuggestionRows->rows($puzzles, $request->getLocale(), ScanSuggestionRows::REASON_ICECAT),
        ]);
    }

    /**
     * @param array<string, mixed> $data
     */
    private static function answer(array $data): JsonResponse
    {
        $response = new JsonResponse($data);
        // A player's own lookup - the next scan asks again (the server caches what Icecat said)
        $response->setPrivate();

        return $response;
    }
}
