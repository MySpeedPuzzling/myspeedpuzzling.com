<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\OnlineRounds;

use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

/**
 * Where "Start timer" of a round with online timing leads - decided here for every place that offers it (the Online timing
 * page, the organiser's line on the event pages, the "Get ready" tip). Not here: the participant's page
 * (CompetePageController), and the test run's tip, which needs the Round Stopwatch for its Reset too.
 */
readonly final class OnlineRoundStartPage
{
    public const string ROUTE = 'manage_round_stopwatch';

    public function __construct(
        private UrlGeneratorInterface $urlGenerator,
    ) {
    }

    /**
     * @param array<string, string> $query
     */
    public function of(string $roundId, array $query = []): string
    {
        return $this->urlGenerator->generate(self::ROUTE, ['roundId' => $roundId] + $query);
    }
}
