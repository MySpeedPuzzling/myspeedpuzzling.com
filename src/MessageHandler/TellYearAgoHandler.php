<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Message\TellPortionOfYearAgo;
use SpeedPuzzling\Web\Message\TellYearAgo;
use SpeedPuzzling\Web\Query\GetYearAgoToTell;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\HandledStamp;

/**
 * docs/features/quiet-notices.md "A year ago today". Only reads: a run that stops midway keeps what its portions committed.
 */
#[AsMessageHandler]
readonly final class TellYearAgoHandler
{
    public function __construct(
        private GetYearAgoToTell $getYearAgoToTell,
        private MessageBusInterface $messageBus,
        private ClockInterface $clock,
    ) {
    }

    /**
     * @return int how many were told
     */
    public function __invoke(TellYearAgo $message): int
    {
        $told = 0;

        foreach ($this->getYearAgoToTell->inPortions($this->clock->now()) as $readers) {
            $result = $this->messageBus->dispatch(new TellPortionOfYearAgo($readers))->last(HandledStamp::class)?->getResult();
            $told += is_int($result) ? $result : 0;
        }

        return $told;
    }
}
