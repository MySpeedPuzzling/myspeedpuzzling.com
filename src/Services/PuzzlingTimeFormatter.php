<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services;

readonly final class PuzzlingTimeFormatter
{
    public const TIME_FORMAT = '/^(([0-9]{1,2})+:)?([0-5]?[0-9]):([0-5]?[0-9])$/';

    public function formatTime(int $interval): string
    {
        return sprintf(
            '%s:%s:%s',
            $this->hoursElapsed($interval),
            $this->minutesElapsed($interval),
            $this->secondsElapsed($interval)
        );
    }

    /**
     * A solve time without the empty hours, like gapTime() without the sign: "38:12", "02:14:55" (the apps' guest Home)
     */
    public function shortTime(int $interval): string
    {
        $interval = abs($interval);

        if ($interval < 3600) {
            return sprintf('%s:%s', $this->minutesElapsed($interval), $this->secondsElapsed($interval));
        }

        return $this->formatTime($interval);
    }

    /**
     * shortTime() the way people say it, without a leading zero: "8:12", "2:14:55" - inside sentences and large type,
     * never in a column of times
     */
    public function plainTime(int $interval): string
    {
        return (string) preg_replace('/^0(?=\d)/', '', $this->shortTime($interval));
    }

    /**
     * Gap behind a faster time, in the leaderboard's own format without the empty hours: "+00:07", "+12:05", "+01:02:05"
     */
    public function gapTime(int $interval): string
    {
        $interval = abs($interval);

        if ($interval < 3600) {
            return sprintf('+%s:%s', $this->minutesElapsed($interval), $this->secondsElapsed($interval));
        }

        return '+' . $this->formatTime($interval);
    }

    /**
     * A time rounded to the minute, as "02:04" (hours:minutes) - an estimate, never a measured time
     */
    public function hoursMinutes(int $interval): string
    {
        return sprintf('%s:%s', $this->hoursElapsed($interval), $this->minutesElapsed($interval));
    }

    public function compactTime(int $interval): string
    {
        $interval = abs($interval);
        $hours = intdiv($interval, 3600);
        $minutes = intdiv($interval % 3600, 60);
        $seconds = $interval % 60;

        if ($hours > 0) {
            return $minutes > 0 ? "{$hours}h {$minutes}min" : "{$hours}h";
        }

        if ($minutes > 0) {
            return $seconds > 0 ? "{$minutes}min {$seconds}s" : "{$minutes}min";
        }

        return "{$seconds}s";
    }

    /**
     * A usual or typical time the way people say it, rounded to the minute: "55 min", "1 h 13", "2 h" (the puzzle lists) -
     * never a measured time. The spaces do not break.
     */
    public function roundedTime(int $interval): string
    {
        $minutes = max(1, (int) round(abs($interval) / 60));
        $hours = intdiv($minutes, 60);
        $minutes %= 60;

        if ($hours === 0) {
            return "{$minutes}\u{00A0}min";
        }

        return $minutes > 0 ? "{$hours}\u{00A0}h\u{00A0}{$minutes}" : "{$hours}\u{00A0}h";
    }

    /**
     * The time limit of a round, short: "90 min", from two whole hours on "2 h". The space does not break.
     */
    public function timeLimit(int $interval): string
    {
        $minutes = (int) round(abs($interval) / 60);

        return $minutes >= 120 && $minutes % 60 === 0
            ? intdiv($minutes, 60) . "\u{00A0}h"
            : "{$minutes}\u{00A0}min";
    }

    public function daysElapsed(null|int $interval): int
    {
        $interval = (int) abs($interval ?? 0);

        return (int) floor($interval / (3600 * 24));
    }

    public function hoursElapsed(null|int $interval, bool $overlap = true): string
    {
        $interval = (int) abs($interval ?? 0);
        $hours = floor($interval / 3600);

        if ($overlap === false) {
            $hours %= 24;
        }

        return str_pad((string) $hours, 2, '0', STR_PAD_LEFT);
    }

    public function minutesElapsed(null|int $interval): string
    {
        $interval = (int) abs($interval ?? 0);
        return str_pad((string) floor(((int) ($interval / 60)) % 60), 2, '0', STR_PAD_LEFT);
    }

    public function secondsElapsed(null|int $interval): string
    {
        $interval = (int) abs($interval ?? 0);
        return str_pad((string) ($interval % 60), 2, '0', STR_PAD_LEFT);
    }
}
