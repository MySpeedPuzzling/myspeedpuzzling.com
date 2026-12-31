<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\LiveCard;

use SpeedPuzzling\Web\Results\StopwatchCardFacts;
use SpeedPuzzling\Web\Results\StopwatchCardWords;
use SpeedPuzzling\Web\Value\LiveCard;
use SpeedPuzzling\Web\Value\LiveCardRevision;
use SpeedPuzzling\Web\Value\LiveCardSide;
use SpeedPuzzling\Web\Value\StopwatchCardId;

/**
 * The card of a running or stopped stopwatch for our pushes: composeStopwatchCard() of assets/live_card.js in PHP. The page
 * composes its own (it works offline and has the tap's moment), the two are held together by
 * tests/fixtures/live-card-cases.json.
 */
final readonly class StopwatchCardComposer
{
    // "Stopped" stays this long, then the card goes
    public const int STOPPED_SHOWN_MS = 2 * 3_600_000;

    private const int MAX_TITLE = 120;

    /**
     * @param int $totalMs the finished laps
     * @param null|int $lastStartAtMs of the running lap, null when it is stopped
     */
    public static function compose(
        string $stopwatchId,
        int $laps,
        int $totalMs,
        null|int $lastStartAtMs,
        null|int $stoppedAtMs,
        StopwatchCardFacts $facts,
        StopwatchCardWords $words,
        string $path,
    ): LiveCard {
        $isRunning = $lastStartAtMs !== null;
        $best = $facts->bestSeconds !== null && $facts->bestSeconds > 0 ? $facts->bestSeconds : null;
        // Breaks taken out: the moment it would have started without them
        $from = $isRunning ? $lastStartAtMs - $totalMs : 0;
        $total = self::time(intdiv($totalMs, 1000));

        $line = $words->running;
        if ($isRunning === false) {
            $line = str_replace('%time%', $total, $words->stoppedLine);
        } elseif ($best !== null) {
            $line = str_replace('%time%', self::time($best), $words->bestLine);
        }

        return new LiveCard(
            id: StopwatchCardId::of($stopwatchId),
            kind: LiveCard::STOPWATCH,
            rev: LiveCardRevision::ofStopwatch($laps, $isRunning),
            title: self::shortened($facts->name ?? $facts->title),
            left: $isRunning ? LiveCardSide::countingUp($words->running, $from) : LiveCardSide::text($words->stopped, $total),
            right: $best !== null ? LiveCardSide::text($words->best, self::time($best)) : null,
            progressFromMs: $isRunning && $best !== null ? $from : null,
            progressToMs: $isRunning && $best !== null ? $from + $best * 1000 : null,
            button: $isRunning ? $words->open : $words->continue,
            action: $isRunning ? 'open' : 'continue',
            path: $path,
            lineTitle: self::shortened($facts->name ?? $facts->shortTitle),
            lineText: $line,
            goneAtMs: $isRunning || $stoppedAtMs === null ? null : $stoppedAtMs + self::STOPPED_SHOWN_MS,
        );
    }

    // 45:12, 1:21:05
    private static function time(int $seconds): string
    {
        $hours = intdiv($seconds, 3600);
        $minutes = intdiv($seconds % 3600, 60);

        return $hours > 0 ? sprintf('%d:%02d:%02d', $hours, $minutes, $seconds % 60) : sprintf('%d:%02d', $minutes, $seconds % 60);
    }

    private static function shortened(string $text): string
    {
        return mb_strlen($text) > self::MAX_TITLE ? mb_substr($text, 0, self::MAX_TITLE - 1) . '…' : $text;
    }
}
