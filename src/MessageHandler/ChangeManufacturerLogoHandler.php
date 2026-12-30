<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use League\Flysystem\Filesystem;
use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Exceptions\ManufacturerNotFound;
use SpeedPuzzling\Web\Exceptions\PlayerNotFound;
use SpeedPuzzling\Web\Message\ChangeManufacturerLogo;
use SpeedPuzzling\Web\Repository\ManufacturerRepository;
use SpeedPuzzling\Web\Repository\PlayerRepository;
use SpeedPuzzling\Web\Services\CatalogueStatsProvider;
use SpeedPuzzling\Web\Services\ImageOptimizer;
use SpeedPuzzling\Web\Services\PuzzleModerationDecisionRecorder;
use SpeedPuzzling\Web\Value\PuzzleModerationAction;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * Every logo gets a path of its own (`brand-logo/<slug>-<time>.<ext>`): thumbnails are cached by path, so a replaced
 * logo shows at once. The previous file stays, its path is in the decision's `details`.
 */
#[AsMessageHandler]
readonly final class ChangeManufacturerLogoHandler
{
    public function __construct(
        private ManufacturerRepository $manufacturerRepository,
        private PlayerRepository $playerRepository,
        private Filesystem $filesystem,
        private ImageOptimizer $imageOptimizer,
        private ClockInterface $clock,
        private PuzzleModerationDecisionRecorder $puzzleModerationDecisionRecorder,
        private CatalogueStatsProvider $catalogueStatsProvider,
    ) {
    }

    /**
     * @throws ManufacturerNotFound
     * @throws PlayerNotFound
     */
    public function __invoke(ChangeManufacturerLogo $message): void
    {
        $reviewer = $this->playerRepository->get($message->reviewerId);
        $manufacturer = $this->manufacturerRepository->get($message->manufacturerId);

        $logoPath = sprintf(
            'brand-logo/%s-%d.%s',
            $manufacturer->slug ?? $manufacturer->id->toString(),
            $this->clock->now()->getTimestamp(),
            $message->logo->guessExtension(),
        );

        $this->imageOptimizer->optimize($message->logo->getPathname());

        $stream = fopen($message->logo->getPathname(), 'rb');
        $this->filesystem->writeStream($logoPath, $stream);

        if (is_resource($stream)) {
            fclose($stream);
        }

        $previousLogo = $manufacturer->logo;
        $manufacturer->logo = $logoPath;

        $this->puzzleModerationDecisionRecorder->record(
            action: PuzzleModerationAction::BrandLogoChanged,
            decidedBy: $reviewer,
            source: $message->decisionSource,
            manufacturerId: $manufacturer->id,
            note: $message->decisionNote,
            details: [
                'manufacturerName' => $manufacturer->name,
                'logo' => $logoPath,
                'previousLogo' => $previousLogo,
            ],
        );

        if ($manufacturer->slug !== null) {
            $this->catalogueStatsProvider->forgetBrands([$manufacturer->slug]);
        }
    }
}
