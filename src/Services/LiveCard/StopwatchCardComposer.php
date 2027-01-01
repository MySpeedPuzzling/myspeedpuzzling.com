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
        $total = LiveCardText::time(intdiv($totalMs, 1000));

        $line = $words->running;
        if ($isRunning === false) {
            $line = str_replace('%time%', $total, $words->stoppedLine);
        } elseif ($best !== null) {
            $line = str_replace('%time%', LiveCardText::time($best), $words->bestLine);
        }

        return new LiveCard(
            id: StopwatchCardId::of($stopwatchId),
            kind: LiveCard::STOPWATCH,
            rev: LiveCardRevision::ofStopwatch($laps, $isRunning),
            title: LiveCardText::shortened($facts->name ?? $facts->title),
            left: $isRunning ? LiveCardSide::countingUp($words->running, $from) : LiveCardSide::text($words->stopped, $total),
            right: $best !== null ? LiveCardSide::text($words->best, LiveCardText::time($best)) : null,
            progressFromMs: $isRunning && $best !== null ? $from : null,
            progressToMs: $isRunning && $best !== null ? $from + $best * 1000 : null,
            button: $isRunning ? $words->open : $words->continue,
            action: $isRunning ? 'open' : 'continue',
            path: $path,
            lineTitle: LiveCardText::shortened($facts->name ?? $facts->shortTitle),
            lineText: $line,
            goneAtMs: $isRunning || $stoppedAtMs === null ? null : $stoppedAtMs + self::STOPPED_SHOWN_MS,
        );
    }
}
