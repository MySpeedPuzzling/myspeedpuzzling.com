<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

use DateInterval;
use DateTimeImmutable;

/**
 * The free trial of membership (docs/features/free-trial/README.md): full membership for a few days,
 * once per player, without Stripe. A trial is nothing but a `membership.granted_until` grant, so every
 * membership gate already understands it - only its length lives here.
 */
final class FreeTrial
{
    public const int DAYS = 10;

    /**
     * How old an account must be before the trial can be started - and before the one-time offer modal
     * may open. Above 0 it keeps out accounts made only to collect a trial (the players still waiting are
     * told the date: membership/_free_trial_unlock_sentence.html.twig). No activity condition on purpose:
     * players who never log a time do become paying members, so they must get to try it too.
     *
     * Jan 2026-12-02: no waiting period; watch for abuse - docs/TODO.md ("Free trial without a waiting period").
     * It was 7 until then.
     */
    public const int MINIMUM_ACCOUNT_AGE_DAYS = 0;

    /**
     * The moment an account registered at `$registeredAt` is old enough.
     */
    public static function unlocksAt(DateTimeImmutable $registeredAt): DateTimeImmutable
    {
        return $registeredAt->add(new DateInterval('P' . self::MINIMUM_ACCOUNT_AGE_DAYS . 'D'));
    }

    public static function endsAt(DateTimeImmutable $startedAt): DateTimeImmutable
    {
        return $startedAt->add(new DateInterval('P' . self::DAYS . 'D'));
    }
}
