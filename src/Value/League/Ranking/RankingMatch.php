<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value\League\Ranking;

/**
 * Why a line of points is this person's (RankingWhoIsWho) - the organiser's pages say it.
 */
enum RankingMatch: string
{
    // The first line of its name: it made the person
    case First = 'first';
    // The same MySpeedPuzzling account (or its code in a file)
    case Account = 'account';
    // The same participant of the same event, in another of its rounds
    case SameEntry = 'same_entry';
    // The same name and the same e-mail or ticket in the organiser's own lists
    case Contact = 'contact';
    // The same full name and nothing against it - the one kind that can be wrong
    case Name = 'name';
    case Organiser = 'organiser';
}
