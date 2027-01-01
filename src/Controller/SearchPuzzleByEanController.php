<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller;

use SpeedPuzzling\Web\Query\FindPuzzlesByScannedEan;
use SpeedPuzzling\Web\Query\GetManufacturers;
use SpeedPuzzling\Web\Results\ScannedBoxes;
use SpeedPuzzling\Web\Services\Barcode\EanScanMissRecorder;
use SpeedPuzzling\Web\Services\MissedScanSuggestions;
use SpeedPuzzling\Web\Services\PuzzleChoicesBuilder;
use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;
use SpeedPuzzling\Web\Services\ScannedBoxesForForm;
use SpeedPuzzling\Web\Services\ScanSuggestionRows;
use SpeedPuzzling\Web\Value\ScanInput;
use SpeedPuzzling\Web\Value\ScanSurface;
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
        readonly private MissedScanSuggestions $missedScanSuggestions,
        readonly private RetrieveLoggedUserProfile $retrieveLoggedUserProfile,
        readonly private ScanSuggestionRows $scanSuggestionRows,
        readonly private EanScanMissRecorder $eanScanMissRecorder,
        readonly private ScannedBoxesForForm $scannedBoxesForForm,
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
        $surface = ScanSurface::fromInput($request->query->getString('surface'));
        // The boxes the code is printed on (docs/features/multi-box/README.md) - only the add form asks which puzzle it is
        $scanned = $surface === ScanSurface::TimeForm
            ? $this->scannedBoxesForForm->of($lookup->correctedEan ?? $ean, $lookup->puzzles)
            : new ScannedBoxes($lookup->puzzles);
        $puzzleResults = $scanned->puzzles;

        // `?quiet=1`: a barcode typed straight into the add form's "EAN code" - asked only whether others have it
        if ($puzzleResults === [] && $request->query->getBoolean('quiet')) {
            return new JsonResponse(['puzzles' => [], 'brands' => [], 'ean' => $ean, 'correctedEan' => null]);
        }

        if ($puzzleResults === []) {
            // A missed scan (docs/features/barcode-scanner/scan-misses.md) - `?surface=` names the screen, `?input=typed` a number typed by hand
            $this->eanScanMissRecorder->record(
                $ean,
                $surface,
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
                'suggestions' => $this->scanSuggestionRows->ofOurCatalogue(
                    $this->missedScanSuggestions->forCode($ean, $this->retrieveLoggedUserProfile->getProfile()?->playerId),
                    $request->getLocale(),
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
            ...($scanned->boxes === [] ? [] : ['boxes' => $scanned->boxes]),
            // Separate boxes, a moderator said: a new puzzle with the code is not asked whether it comes with them
            ...($scanned->toldApart ? ['separateBoxes' => true] : []),
        ]);
    }
}
