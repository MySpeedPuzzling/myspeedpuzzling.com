<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use SpeedPuzzling\Web\Message\PruneResultImages;
use SpeedPuzzling\Web\Services\Card\CardCache;
use SpeedPuzzling\Web\Services\ResultImageCache;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * Result share images older than ResultImageCache::KEEP_HOURS, and the preview cards of galleries and event photos older
 * than CardCache::KEEP_HOURS (docs/features/galleries.md §5.3) - whoever opens one later gets it redrawn.
 */
#[AsMessageHandler]
readonly final class PruneResultImagesHandler
{
    public function __construct(
        private ResultImageCache $resultImageCache,
        private CardCache $cardCache,
    ) {
    }

    public function __invoke(PruneResultImages $message): int
    {
        return $this->resultImageCache->prune() + $this->cardCache->prune();
    }
}
