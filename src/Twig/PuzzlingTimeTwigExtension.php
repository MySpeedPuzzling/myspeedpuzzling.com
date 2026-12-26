<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Twig;

use SpeedPuzzling\Web\Services\PuzzlingTimeFormatter;
use SpeedPuzzling\Web\Value\SolvingTime;
use SpeedPuzzling\Web\Value\UnfinishedFinishEstimate;
use Twig\Extension\AbstractExtension;
use Twig\TwigFilter;
use Twig\TwigFunction;

final class PuzzlingTimeTwigExtension extends AbstractExtension
{
    public function __construct(
        readonly private PuzzlingTimeFormatter $timeFormatter,
    ) {
    }

    /**
     * @return array<TwigFilter>
     */
    public function getFilters(): array
    {
        return [
            new TwigFilter('puzzlingTime', [$this->timeFormatter, 'formatTime']),
            new TwigFilter('compactTime', [$this->timeFormatter, 'compactTime']),
            new TwigFilter('gapTime', [$this->timeFormatter, 'gapTime']),
            new TwigFilter('shortTime', [$this->timeFormatter, 'shortTime']),
            new TwigFilter('plainTime', [$this->timeFormatter, 'plainTime']),
            new TwigFilter('roundedTime', [$this->timeFormatter, 'roundedTime']),
            new TwigFilter('timeLimit', [$this->timeFormatter, 'timeLimit']),
            new TwigFilter('hoursMinutes', [$this->timeFormatter, 'hoursMinutes']),
            new TwigFilter('daysElapsed', [$this->timeFormatter, 'daysElapsed']),
            new TwigFilter('hoursElapsed', [$this->timeFormatter, 'hoursElapsed']),
            new TwigFilter('minutesElapsed', [$this->timeFormatter, 'minutesElapsed']),
            new TwigFilter('secondsElapsed', [$this->timeFormatter, 'secondsElapsed']),
        ];
    }

    /**
     * @return array<TwigFunction>
     */
    public function getFunctions(): array
    {
        return [
            new TwigFunction('ppm', [$this, 'calculatePpm']),
            new TwigFunction('unfinished_finish_estimate', [UnfinishedFinishEstimate::class, 'forResult']),
        ];
    }

    public function calculatePpm(int $timeInSeconds, int $pieces, int $puzzlersCount = 1): float
    {
        return (new SolvingTime($timeInSeconds))->calculatePpm($pieces, $puzzlersCount);
    }
}
