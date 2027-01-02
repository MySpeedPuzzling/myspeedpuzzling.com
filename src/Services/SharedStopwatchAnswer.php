<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services;

use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Results\SharedStopwatchState;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Response;

/**
 * One clock on several phones, as its two addresses answer
 */
readonly final class SharedStopwatchAnswer
{
    public function __construct(
        private ClockInterface $clock,
    ) {
    }

    /**
     * @return array<string, null|bool|int|string>
     */
    public function clock(SharedStopwatchState $state): array
    {
        return [
            'stopwatchId' => $state->stopwatchId,
            'status' => $state->status->value,
            'laps' => $state->laps,
            'totalMs' => $state->totalMs,
            'lastStartAtMs' => $state->lastStartAtMs,
            'keepsGoing' => $state->keepsGoing,
            'tapId' => $state->tapId,
            'tappedBy' => $state->tappedBy,
            'tappedAtMs' => $state->tappedAtMs,
            'tapLateMs' => $state->tapLateMs,
            'savedBy' => $state->savedBy,
            'mark' => $state->mark,
            'serverNowMs' => (int) $this->clock->now()->format('Uv'),
        ];
    }

    /**
     * @return array<string, bool|int|string>
     */
    public function stillOfOnePhone(string $stopwatchId): array
    {
        return ['stopwatchId' => strtolower($stopwatchId), 'isShared' => false, 'serverNowMs' => (int) $this->clock->now()->format('Uv')];
    }

    /**
     * Not in it, left, taken out, blocked, deleted, of one phone, never there: all the same
     */
    public function notThere(): JsonResponse
    {
        return $this->privately(['ok' => false], Response::HTTP_NOT_FOUND);
    }

    /**
     * @param array<string, mixed> $data
     */
    public function privately(array $data, int $status = Response::HTTP_OK): JsonResponse
    {
        $response = new JsonResponse($data, $status);
        $response->headers->set('Cache-Control', 'private, no-store');

        return $response;
    }
}
