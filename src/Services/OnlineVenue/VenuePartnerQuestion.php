<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\OnlineVenue;

use SpeedPuzzling\Web\Value\OnlineJoinMember;
use SpeedPuzzling\Web\Value\OnlineJoinPartnerSlots;
use SpeedPuzzling\Web\Value\RoundCategory;
use SpeedPuzzling\Web\Value\VenueTeam;

/**
 * Whether "who is it?" about the partners somebody typed at check-in still needs a host (docs/features/online-competitions/
 * venue-parts.md §9) - the attendance view and the person's own page ask the same rule. It answers itself once everybody
 * they typed plays with them, or no place is left: the partner named them too, or the organiser put the pair together on
 * the participants sheet.
 */
final class VenuePartnerQuestion
{
    /**
     * @param list<string> $mates the names of those the person plays with in the round
     */
    public static function isOpen(VenueTeam $team, array $mates, RoundCategory $category, null|int $teamSize): bool
    {
        return count($mates) < OnlineJoinPartnerSlots::ofCategory($category, $teamSize)->count
            && array_any($team->members, static fn (OnlineJoinMember $member): bool => $member->name !== '' && self::isAmong($member->name, $mates) === false);
    }

    /**
     * @param list<string> $mates
     */
    public static function isAmong(string $name, array $mates): bool
    {
        return array_any($mates, static fn (string $mate): bool => VenueNameMatcher::areSame($name, $mate));
    }
}
