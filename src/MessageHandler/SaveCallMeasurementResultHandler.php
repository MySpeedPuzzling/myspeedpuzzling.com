<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use Psr\Clock\ClockInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\CallMeasurementResult;
use SpeedPuzzling\Web\Message\SaveCallMeasurementResult;
use SpeedPuzzling\Web\Repository\CallMeasurementResultRepository;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler]
readonly final class SaveCallMeasurementResultHandler
{
    public function __construct(
        private CallMeasurementResultRepository $callMeasurementResultRepository,
        private ClockInterface $clock,
    ) {
    }

    public function __invoke(SaveCallMeasurementResult $message): void
    {
        $result = $this->callMeasurementResultRepository->findByRun($message->runId);

        if ($result === null) {
            $this->callMeasurementResultRepository->save(new CallMeasurementResult(
                id: Uuid::uuid7(),
                runId: $message->runId,
                mode: $message->mode,
                codec: $message->codec,
                detection: $message->detection,
                startedAt: $message->startedAt,
                durationSeconds: $message->durationSeconds,
                text: $message->text,
                savedAt: $this->clock->now(),
                phoneName: $message->phoneName,
                batteryBefore: $message->batteryBefore,
                batteryAfter: $message->batteryAfter,
                warmth: $message->warmth,
            ));

            return;
        }

        $result->durationSeconds = $message->durationSeconds;
        $result->text = $message->text;
        $result->savedAt = $this->clock->now();
        $result->phoneName = $message->phoneName ?? $result->phoneName;
        $result->batteryBefore = $message->batteryBefore ?? $result->batteryBefore;
        $result->batteryAfter = $message->batteryAfter ?? $result->batteryAfter;
        $result->warmth = $message->warmth ?? $result->warmth;
    }
}
