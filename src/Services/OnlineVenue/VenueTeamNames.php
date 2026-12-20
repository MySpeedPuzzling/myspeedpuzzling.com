<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\OnlineVenue;

use SpeedPuzzling\Web\Entity\CompetitionTeam;
use SpeedPuzzling\Web\Entity\OnlineCheckInRequest;
use SpeedPuzzling\Web\Exceptions\VenueCheckInRefused;
use SpeedPuzzling\Web\Value\CanonicalUuid;
use SpeedPuzzling\Web\Value\OnlineJoinMember;
use SpeedPuzzling\Web\Value\OnlineJoinPartnerSlots;
use SpeedPuzzling\Web\Value\VenueCheckInRefusal;
use SpeedPuzzling\Web\Value\VenueTeam;

/**
 * The partners somebody typed at check-in (docs/features/online-competitions/venue-parts.md §9), before anything of the
 * event is looked at: the empty fields go, and what can not be right in itself is refused - their own name, one name
 * twice, a name too long. It compares the typed names with each other only, so a refusal says nothing about the event's list.
 */
final class VenueTeamNames
{
    /**
     * @param list<VenueTeam> $teams
     * @param array<string, string> $offered the co-puzzlers they may pick (OnlineJoinCoPuzzlers) - a pick carries the name
     *                                       they saw; one that is not offered (any more) stays the name that was sent with it
     *
     * @return list<VenueTeam> the rounds with somebody named, or with "I don't know yet"
     *
     * @throws VenueCheckInRefused
     */
    public static function checked(array $teams, string $ownName, array $offered = []): array
    {
        $checked = [];

        foreach ($teams as $team) {
            $members = [];

            foreach ($team->members as $index => $member) {
                // Kept with the check-in: only what a pick can be, never any text a hand-made request sends
                $pick = $member->pickedPlayerId !== null && CanonicalUuid::isValid($member->pickedPlayerId) ? strtolower($member->pickedPlayerId) : null;
                $name = $pick !== null && isset($offered[$pick]) ? $offered[$pick] : VenueCheckInRepeat::normalized($member->name);

                if ($name === '') {
                    continue;
                }

                if (mb_strlen($name) > OnlineCheckInRequest::NAME_MAX_LENGTH) {
                    throw new VenueCheckInRefused(VenueCheckInRefusal::PartnerNameTooLong, $team->roundId, $index);
                }

                if (VenueNameMatcher::areSame($ownName, $name)) {
                    throw new VenueCheckInRefused(VenueCheckInRefusal::PartnerIsYou, $team->roundId, $index);
                }

                foreach ($members as $other) {
                    if (VenueNameMatcher::areSame($other->name, $name)) {
                        throw new VenueCheckInRefused(VenueCheckInRefusal::PartnerTwice, $team->roundId, $index);
                    }
                }

                // More than the largest team has: nobody typed that into the form
                if (count($members) < OnlineJoinPartnerSlots::MAX) {
                    $members[] = new OnlineJoinMember($name, $pick);
                }
            }

            $teamName = VenueCheckInRepeat::normalized($team->teamName);

            if (mb_strlen($teamName) > CompetitionTeam::NAME_MAX_LENGTH) {
                throw new VenueCheckInRefused(VenueCheckInRefusal::TeamNameTooLong, $team->roundId);
            }

            if ($members !== []) {
                $checked[] = new VenueTeam($team->roundId, $members, $teamName !== '' ? $teamName : null);
            } elseif ($team->later) {
                $checked[] = new VenueTeam($team->roundId, [], later: true);
            }
        }

        return $checked;
    }

    /**
     * The same partners in the same rounds - what tells a second request of one form from a changed one
     *
     * @param list<VenueTeam> $a
     * @param list<VenueTeam> $b
     */
    public static function areSame(array $a, array $b): bool
    {
        return self::fingerprint($a) === self::fingerprint($b);
    }

    /**
     * @param list<VenueTeam> $teams
     *
     * @return array<string, list<string>>
     */
    private static function fingerprint(array $teams): array
    {
        $rounds = [];

        foreach ($teams as $team) {
            $names = [];

            foreach ($team->members as $member) {
                $name = $member->pickedPlayerId !== null && $member->pickedPlayerId !== '' ? strtolower($member->pickedPlayerId) : VenueCheckInRepeat::normalized($member->name);

                if ($name !== '') {
                    $names[] = $name;
                }
            }

            if ($names !== []) {
                $rounds[$team->roundId] = [VenueCheckInRepeat::normalized($team->teamName), ...$names];
            }
        }

        ksort($rounds);

        return $rounds;
    }
}
