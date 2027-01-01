<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services;

use SpeedPuzzling\Web\Controller\Compete\PairPageController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;

/**
 * Against somebody who tries codes without end. Only a code that opened nothing counts, and many of them are allowed: a whole club
 * sits behind one address, and all of them may scan a code that just ran out before the next one
 */
readonly final class StopwatchJoinAttempts
{
    public function __construct(
        private RateLimiterFactoryInterface $stopwatchJoinIpLimiter,
    ) {
    }

    public function areUsedUp(Request $request): bool
    {
        // consume(0) asks without counting and is always accepted: what is left says it
        return $this->stopwatchJoinIpLimiter->create(PairPageController::network($request->getClientIp()))->consume(0)->getRemainingTokens() <= 0;
    }

    public function countOne(Request $request): void
    {
        $this->stopwatchJoinIpLimiter->create(PairPageController::network($request->getClientIp()))->consume();
    }
}
