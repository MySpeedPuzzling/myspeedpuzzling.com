<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\PuzzleIntelligence;

use DateTimeImmutable;
use DateTimeZone;
use SpeedPuzzling\Web\Value\PastRepeat;

/**
 * What v13 reads about a repeat (README "Candidate v13") - one definition for the daily fit, the live readers and the
 * reconstruction. Pure: UsualChangeHistory brings the player's earlier repeats, the fit the usual change of everybody.
 *
 * A change = ln(this time ÷ the player's last time on the puzzle). The usual one depends on the kind of repeat: the days
 * since the last solve (under 30, 30 - 59, 60+) and whether it is the second try, a later one or one after MANY_SOLVES and
 * more: who solved a puzzle that often hardly gets faster any more.
 */
final class UsualChange
{
    public const int KINDS = 9;
    /** The groups with coefficients of their own */
    public const array GROUPS = ['under_30', 'days_30_59', 'later_60', 'second_60'];
    /** The last known repeats that are read, of the same length of gap (under / from LONG_GAP_DAYS) */
    public const int REPEATS = 60;
    public const int LONG_GAP_DAYS = 60;
    public const int MANY_SOLVES = 10;

    private const float HALF_LIFE = 15.0;
    private const float KAPPA = 5.0;
    private const float SLOPE_KAPPA = 0.1;
    private const float CHANGE_MIN = -0.6;
    private const float CHANGE_MAX = 0.4;
    private const float MISS_CLIP = 0.4;
    private const float MODELS_CLIP = 0.15;

    /**
     * @param int $solves how many solves of the puzzle the player had before
     */
    public static function kind(float $gapDays, int $solves): int
    {
        return 3 * match (true) {
            $gapDays < 30.0 => 0,
            $gapDays < self::LONG_GAP_DAYS => 1,
            default => 2,
        } + match (true) {
            $solves === 1 => 1,
            $solves >= self::MANY_SOLVES => 2,
            default => 0,
        };
    }

    public static function isLong(int $kind): bool
    {
        return $kind >= 6;
    }

    /**
     * @return value-of<self::GROUPS>
     */
    public static function group(int $kind): string
    {
        return match (true) {
            $kind < 3 => 'under_30',
            $kind < 6 => 'days_30_59',
            $kind === 7 => 'second_60',
            default => 'later_60',
        };
    }

    public static function change(int $seconds, int $lastSeconds): float
    {
        return self::clippedChange(log($seconds / $lastSeconds));
    }

    public static function clippedChange(float $change): float
    {
        return max(self::CHANGE_MIN, min(self::CHANGE_MAX, $change));
    }

    public static function clippedMiss(float $miss): float
    {
        return max(-self::MISS_CLIP, min(self::MISS_CLIP, $miss));
    }

    /**
     * The wall time to the second as the database reads it (EXTRACT(EPOCH ...) of a timestamp without time zone), whatever
     * PHP's time zone
     */
    public static function epoch(DateTimeImmutable $moment): float
    {
        return (float) (new DateTimeImmutable($moment->format('Y-m-d H:i:s'), new DateTimeZone('UTC')))->getTimestamp();
    }

    /**
     * The terms of one repeat, UsualChangeModel::TERMS' order:
     *
     * - the deviation = the player's usual change (everybody's of the kind + the player's own difference from it, newest
     *   first, shrunk by KAPPA) - the change v12 expects; split into the part that does not rest on the player's own repeats
     *   (unknown) and the part that does, toward a faster and toward a slower time
     * - the player's own slope: how v12's earlier misses went with how far it had moved away from the usual change, times
     *   how far it does now - a player who is never as slow as v12 says when it expects little improvement gets less of it
     * - how far v8 - v12 together moved the prediction away from v7's, which starts from the last time alone
     *
     * @param list<PastRepeat> $known newest first, at most REPEATS
     * @param list<float> $usual per kind
     * @return list<float>
     */
    public static function terms(array $known, int $kind, float $expected, float $againstV7, array $usual): array
    {
        [$weights, $own, $cross, $square] = [0.0, 0.0, 0.0, 0.0];

        foreach ($known as $index => $repeat) {
            $weight = 0.5 ** ($index / self::HALF_LIFE);
            $expectedFromUsual = $repeat->expected - ($usual[$repeat->kind] ?? 0.0);
            $weights += $weight;
            $own += $weight * ($repeat->change - ($usual[$repeat->kind] ?? 0.0));
            $cross += $weight * $expectedFromUsual * $repeat->miss;
            $square += $weight * $expectedFromUsual ** 2;
        }

        $usualChange = $usual[$kind] ?? 0.0;
        $deviation = max(-0.4, min(0.4, $own / ($weights + self::KAPPA) + $usualChange - $expected));
        $reliability = $weights / ($weights + self::KAPPA);

        return [
            1.0,
            $deviation * (1.0 - $reliability),
            min($deviation, 0.0) * $reliability,
            max($deviation, 0.0) * $reliability,
            $cross / ($square + self::SLOPE_KAPPA) * (self::clippedChange($expected) - $usualChange),
            max(-self::MODELS_CLIP, min(self::MODELS_CLIP, $againstV7)),
        ];
    }
}
