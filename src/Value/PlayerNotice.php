<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

/**
 * The one notice above the content of Home and of the own profile (DESIGN.md "The One Notice Rule"), the most important
 * first: the order of the cases is the order they are asked in (Services\WhatStandsAboveTheContent). The next one comes
 * when this one is done.
 */
enum PlayerNotice
{
    case EmailUndeliverable;
    /** The confirmation e-mail was refused, the inbox is full or we are blocked: with the reason, also for a newcomer */
    case EmailNotAccepted;
    case ResultsToCheck;
    /** Before the first puzzle: what to do here at all */
    case GettingStarted;
    case EmailNotConfirmed;
    /** Home only: on the own profile it is a part of the achievements */
    case AchievementsToReveal;
    /** Own profile only: getting started asks for it too, so never while that is left */
    case AddCountry;
    /** Own profile only, after the country */
    case AddTimeZone;
    /** The first puzzle is added, some steps are left - or everything is ticked and Home says so once. Never with a season's card */
    case GettingStartedRest;
    /** Extra copies we removed in the last 30 days: nothing to answer. On Home never with a season's card */
    case CopiesRemoved;

    /**
     * "Confirm your e-mail", the banner of every page (base.html.twig), gives way to it
     */
    public function goesBeforeConfirmingTheEmail(): bool
    {
        return $this === self::ResultsToCheck || $this === self::GettingStarted;
    }
}
