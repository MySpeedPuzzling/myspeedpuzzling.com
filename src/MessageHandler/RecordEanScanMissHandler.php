<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use Psr\Clock\ClockInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\EanScanMiss;
use SpeedPuzzling\Web\Exceptions\PlayerNotFound;
use SpeedPuzzling\Web\Message\RecordEanScanMiss;
use SpeedPuzzling\Web\Query\FindPuzzlesByScannedEan;
use SpeedPuzzling\Web\Repository\EanScanMissRepository;
use SpeedPuzzling\Web\Repository\PlayerRepository;
use SpeedPuzzling\Web\Value\Ean;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * Records a missed barcode lookup (docs/features/barcode-scanner/scan-misses.md). Nothing is written for:
 * - a code that is no valid EAN/UPC (a brand code or a typo - the camera only reads valid ones),
 * - a code the scanner lookup finds, misread correction included (FindPuzzlesByScannedEan - the very lookup the
 *   scanners use, so "miss" means the same everywhere),
 * - a code the same player missed within the last hour (the same box scanned again).
 */
#[AsMessageHandler]
readonly final class RecordEanScanMissHandler
{
    public const string SAME_MISS_WITHIN = '-1 hour';

    public function __construct(
        private EanScanMissRepository $eanScanMissRepository,
        private PlayerRepository $playerRepository,
        private FindPuzzlesByScannedEan $findPuzzlesByScannedEan,
        private ClockInterface $clock,
    ) {
    }

    /**
     * @throws PlayerNotFound
     */
    public function __invoke(RecordEanScanMiss $message): void
    {
        $ean = Ean::tryFrom($message->ean);

        if ($ean === null) {
            return;
        }

        if ($this->findPuzzlesByScannedEan->byEan($ean->digits)->puzzles !== []) {
            return;
        }

        $now = $this->clock->now();

        if ($this->eanScanMissRepository->existsSince($message->playerId, $ean->normalized(), $now->modify(self::SAME_MISS_WITHIN))) {
            return;
        }

        $this->eanScanMissRepository->save(new EanScanMiss(
            id: Uuid::uuid7(),
            ean: $ean->normalized(),
            player: $this->playerRepository->get($message->playerId),
            surface: $message->surface,
            platform: $message->platform,
            input: $message->input,
            scannedAt: $now,
        ));
    }
}
