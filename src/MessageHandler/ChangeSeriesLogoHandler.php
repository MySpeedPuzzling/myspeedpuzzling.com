<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use League\Flysystem\Filesystem;
use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Message\ChangeSeriesLogo;
use SpeedPuzzling\Web\Repository\CompetitionSeriesRepository;
use SpeedPuzzling\Web\Services\ImageOptimizer;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * Stores the file like the series edit form (EditCompetitionSeriesHandler: `competitions/<series>-<time>.<ext>`,
 * optimized first). Removing clears the column only - the stored-files clean-up decides about the file.
 */
#[AsMessageHandler]
readonly final class ChangeSeriesLogoHandler
{
    public function __construct(
        private CompetitionSeriesRepository $seriesRepository,
        private Filesystem $filesystem,
        private ClockInterface $clock,
        private ImageOptimizer $imageOptimizer,
    ) {
    }

    public function __invoke(ChangeSeriesLogo $message): void
    {
        $series = $this->seriesRepository->get($message->seriesId);

        if ($message->logo === null) {
            if ($message->remove) {
                $series->changeLogo(null);
            }

            return;
        }

        $extension = $message->logo->guessExtension();
        $logoPath = "competitions/{$message->seriesId}-{$this->clock->now()->getTimestamp()}.{$extension}";

        $this->imageOptimizer->optimize($message->logo->getPathname());

        $stream = fopen($message->logo->getPathname(), 'rb');
        $this->filesystem->writeStream($logoPath, $stream);

        if (is_resource($stream)) {
            fclose($stream);
        }

        $series->changeLogo($logoPath);
    }
}
