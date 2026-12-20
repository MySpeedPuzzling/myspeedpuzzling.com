<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\OnlineVenue;

use SpeedPuzzling\Web\Value\OnlineJoinMember;
use SpeedPuzzling\Web\Value\OnlineJoinPartnerSlots;
use SpeedPuzzling\Web\Value\RoundCategory;
use SpeedPuzzling\Web\Value\VenueTeam;

/**
 * Whether the partners somebody typed at check-in are a question to a host, and which one (docs/features/online-competitions/
 * venue-parts.md §9) - the check-in, the attendance view and the person's own page ask the same rule:
 * - they play with everybody they typed: none;
 * - **MOVE**: a guest's form put them into their pair/team (VenueFormPlacements) and they name nobody of it - their own word
 *   stands above what somebody else typed, and a yes takes them out of it. Only until the round begins;
 * - **JOIN**: their pair/team has a free place, or they have none;
 * - a full pair/team the organiser made, or one of them named by them: none - it stays.
 */
final class VenuePartnerQuestion
{
    public const string JOIN = 'join';
    public const string MOVE = 'move';

    /**
     * @param list<string> $mates the names of those the person plays with in the round
     * @param bool $byAForm a guest's form put them together, no organiser
     * @param bool $mayMove the round has not begun
     *
     * @return null|self::JOIN|self::MOVE
     */
    public static function of(VenueTeam $team, array $mates, RoundCategory $category, null|int $teamSize, bool $byAForm, bool $mayMove): null|string
    {
        if (self::isAboutNobodyNew($team, $mates)) {
            return null;
        }

        if ($mates !== [] && $byAForm && self::namesNobodyOf($team, $mates)) {
            return $mayMove ? self::MOVE : null;
        }

        return count($mates) < OnlineJoinPartnerSlots::ofCategory($category, $teamSize)->count ? self::JOIN : null;
    }

    /**
     * @param list<string> $mates
     */
    public static function isAboutNobodyNew(VenueTeam $team, array $mates): bool
    {
        return array_all($team->members, static fn (OnlineJoinMember $member): bool => $member->name === '' || self::isAmong($member->name, $mates));
    }

    /**
     * @param list<string> $mates
     */
    public static function namesNobodyOf(VenueTeam $team, array $mates): bool
    {
        return array_all($team->members, static fn (OnlineJoinMember $member): bool => self::isAmong($member->name, $mates) === false);
    }

    /**
     * @param list<string> $mates
     */
    public static function isAmong(string $name, array $mates): bool
    {
        return array_any($mates, static fn (string $mate): bool => VenueNameMatcher::areSame($name, $mate));
    }
}
