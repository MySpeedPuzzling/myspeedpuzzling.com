<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Message\FitOwnRecordModel;
use SpeedPuzzling\Web\Services\PuzzleIntelligence\OwnRecordRecalculator;
use SpeedPuzzling\Web\Value\OwnRecordModel;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler]
readonly final class FitOwnRecordModelHandler
{
    public function __construct(
        private OwnRecordRecalculator $recalculator,
        private ClockInterface $clock,
    ) {
    }

    /**
     * @return null|OwnRecordModel null = too few stored predictions, the stored fit stays
     */
    public function __invoke(FitOwnRecordModel $message): null|OwnRecordModel
    {
        return $this->recalculator->fit($this->clock->now());
    }
}
