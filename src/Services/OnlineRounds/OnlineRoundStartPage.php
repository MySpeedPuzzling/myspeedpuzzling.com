<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\OnlineRounds;

use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

/**
 * Where "Start timer" of a round with online timing leads - decided here for every place that offers it (the Online timing
 * page, the organisers' line on the event pages, the waiting screen of an organiser who competes too): the control room,
 * the one page with the start, the cameras and everybody's messages. Opening it starts nothing. Not here: a round in a
 * hall, and the test run's tip, which needs the Round Stopwatch's Reset too.
 */
readonly final class OnlineRoundStartPage
{
    public const string ROUTE = 'online_control_room';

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
