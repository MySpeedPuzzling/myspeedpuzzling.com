<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller;

use SpeedPuzzling\Web\Services\Barcode\EanScanMissRecorder;
use SpeedPuzzling\Web\Value\ScanInput;
use SpeedPuzzling\Web\Value\ScanSurface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * The camera scanner of a search screen (header search, puzzle search, site search) reports each code it read
 * (barcode_scanner_controller.js, navigator.sendBeacon) - those screens search by text, so only the server learns here
 * whether the code is a miss (RecordEanScanMissHandler checks it). docs/features/barcode-scanner/scan-misses.md.
 *
 * Always 204: a guest, a bad token or an invalid code records nothing and the scanner never learns or cares.
 */
final class RecordScannedBarcodeController extends AbstractController
{
    public const string CSRF_TOKEN_ID = 'scanned_barcode';

    public function __construct(
        readonly private EanScanMissRecorder $eanScanMissRecorder,
    ) {
    }

    #[Route(path: '/scanned-barcode', name: 'record_scanned_barcode', methods: ['POST'])]
    public function __invoke(Request $request): Response
    {
        if ($this->isCsrfTokenValid(self::CSRF_TOKEN_ID, $request->request->getString('_token'))) {
            $this->eanScanMissRecorder->record(
                $request->request->getString('ean'),
                ScanSurface::fromInput($request->request->getString('surface')),
                ScanInput::fromInput($request->request->getString('input')),
            );
        }

        return new Response(null, Response::HTTP_NO_CONTENT);
    }
}
