<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

/**
 * The one notice above Home's feed (DESIGN.md "The One Notice Rule"), the most important first: the order of the cases
 * is the order they are asked in (Services\HomeFeed\WhatStandsAboveHomeFeed). The next one comes when this one is done.
 */
enum HomeNotice
{
    case EmailUndeliverable;
    case ResultsToCheck;
    /** Before the first puzzle: what to do here at all */
    case GettingStarted;
    case EmailNotConfirmed;
    case AchievementsToReveal;
    /** The first puzzle is added, the card is one line - or everything is ticked and it says so once. Never with a season's card */
    case GettingStartedFolded;
    /** Extra copies we removed: nothing to answer, the same words stand on the own profile for 30 days. Never with a season's card */
    case CopiesRemoved;

    /**
     * "Confirm your e-mail", the banner of every page (base.html.twig), gives way to it
     */
    public function goesBeforeConfirmingTheEmail(): bool
    {
        return $this === self::ResultsToCheck || $this === self::GettingStarted;
    }
}
