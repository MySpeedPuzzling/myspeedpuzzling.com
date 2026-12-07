<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\Barcode;

use SpeedPuzzling\Web\Message\RecordEanScanMiss;
use SpeedPuzzling\Web\Services\AfterResponse;
use SpeedPuzzling\Web\Services\PlatformDetector;
use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;
use SpeedPuzzling\Web\Value\ScanInput;
use SpeedPuzzling\Web\Value\ScanSurface;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * The one way the scanner screens record a barcode that found no puzzle (docs/features/barcode-scanner/scan-misses.md):
 * signed-in players only (no guests, no bots), the platform from the request, and the write after the response
 * (AfterResponse) - a lookup never waits for it, and a failed write is only logged, never shown to the player.
 */
readonly final class EanScanMissRecorder
{
    public function __construct(
        private RetrieveLoggedUserProfile $retrieveLoggedUserProfile,
        private PlatformDetector $platformDetector,
        private MessageBusInterface $messageBus,
        private AfterResponse $afterResponse,
    ) {
    }

    public function record(string $ean, ScanSurface $surface, null|ScanInput $input = null): void
    {
        $profile = $this->retrieveLoggedUserProfile->getProfile();

        if ($profile === null) {
            return;
        }

        $message = new RecordEanScanMiss(
            playerId: $profile->playerId,
            ean: $ean,
            surface: $surface,
            platform: $this->platformDetector->detect(),
            input: $input,
        );

        $this->afterResponse->defer(function () use ($message): void {
            $this->messageBus->dispatch($message);
        });
    }
}
