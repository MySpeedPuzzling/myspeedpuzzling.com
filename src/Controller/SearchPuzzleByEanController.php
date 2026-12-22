<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller;

use SpeedPuzzling\Web\Query\GetManufacturers;
use SpeedPuzzling\Web\Query\FindPuzzlesByBrandCodeInEan;
use SpeedPuzzling\Web\Query\FindPuzzlesByScannedEan;
use SpeedPuzzling\Web\Services\Barcode\EanScanMissRecorder;
use SpeedPuzzling\Web\Value\ScanInput;
use SpeedPuzzling\Web\Value\ScanSurface;
use SpeedPuzzling\Web\Services\PuzzleChoicesBuilder;
use SpeedPuzzling\Web\Services\ScanSuggestionRows;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;

final class SearchPuzzleByEanController extends AbstractController
{
    public function __construct(
        readonly private FindPuzzlesByScannedEan $findPuzzlesByScannedEan,
        readonly private GetManufacturers $getManufacturers,
        readonly private PuzzleChoicesBuilder $puzzleChoicesBuilder,
        readonly private FindPuzzlesByBrandCodeInEan $findPuzzlesByBrandCodeInEan,
        readonly private ScanSuggestionRows $scanSuggestionRows,
        readonly private EanScanMissRecorder $eanScanMissRecorder,
    ) {
    }

    #[Route(
        path: '/{_locale}/puzzle-by-ean-search/{ean}',
        name: 'puzzle_by_ean_search',
    )]
    public function __invoke(Request $request, string $ean): JsonResponse
    {
        // A misread scan finds the puzzle of the code it was misread from (README §3.3)
        $lookup = $this->findPuzzlesByScannedEan->byEan($ean);
        $puzzleResults = $lookup->puzzles;

        if ($puzzleResults === []) {
            // A missed scan (docs/features/barcode-scanner/scan-misses.md) - `?surface=` names the screen, `?input=typed` a number typed by hand
            $this->eanScanMissRecorder->record(
                $ean,
                ScanSurface::fromInput($request->query->getString('surface')),
                ScanInput::fromInput($request->query->getString('input')),
            );

            // No puzzles found - try to find manufacturers by EAN prefix
            $manufacturerResults = $this->getManufacturers->allByEanPrefix($ean);

            $brands = [];
            foreach ($manufacturerResults as $manufacturer) {
                $brands[] = [
                    'id' => $manufacturer['manufacturer_id'],
                    'name' => $manufacturer['manufacturer_name'],
                    'eanPrefix' => $manufacturer['manufacturer_ean_prefix'],
                ];
            }

            return new JsonResponse([
                'puzzles' => [],
                'brands' => $brands,
                'ean' => $ean,
                'correctedEan' => null,
                // "Is it this one?" (docs/features/barcode-scanner/missed-scan-suggestions.md)
                'suggestions' => $this->scanSuggestionRows->rows(
                    $this->findPuzzlesByBrandCodeInEan->byScannedCode($ean),
                    $request->getLocale(),
                    ScanSuggestionRows::REASON_BRAND_CODE,
                ),
            ]);
        }

        // Puzzles found - return them with their unique brands
        $puzzles = [];
        $brands = [];
        $seenBrandIds = [];
        // Each puzzle as an option of the puzzle pickers (Tom Select) - "Report duplicate" offers the scanned ones
        $options = $this->puzzleChoicesBuilder->build($puzzleResults, $request->getLocale());

        foreach ($puzzleResults as $index => $result) {
            $puzzles[] = [
                'id' => $result->puzzleId,
                'name' => $result->puzzleName,
                'piecesCount' => $result->piecesCount,
                'image' => $result->puzzleImage,
                'ean' => $result->puzzleEan,
                'brandId' => $result->manufacturerId,
                'brandName' => $result->manufacturerName,
                'option' => $options[$index],
            ];

            // Add unique brands
            if (!isset($seenBrandIds[$result->manufacturerId])) {
                $seenBrandIds[$result->manufacturerId] = true;
                $brands[] = [
                    'id' => $result->manufacturerId,
                    'name' => $result->manufacturerName,
                ];
            }
        }

        return new JsonResponse([
            'puzzles' => $puzzles,
            'brands' => $brands,
            'ean' => $ean,
            'correctedEan' => $lookup->correctedEan,
        ]);
    }
}
