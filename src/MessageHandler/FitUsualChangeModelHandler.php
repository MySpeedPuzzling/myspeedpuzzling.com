<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Message\FitUsualChangeModel;
use SpeedPuzzling\Web\Services\PuzzleIntelligence\UsualChangeRecalculator;
use SpeedPuzzling\Web\Value\UsualChangeModel;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler]
readonly final class FitUsualChangeModelHandler
{
    public function __construct(
        private UsualChangeRecalculator $recalculator,
        private ClockInterface $clock,
    ) {
    }

    /**
     * @return null|UsualChangeModel null = too few stored predictions, the stored fit stays
     */
    public function __invoke(FitUsualChangeModel $message): null|UsualChangeModel
    {
        return $this->recalculator->fit($this->clock->now());
    }
}
