<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

use Normalizer;

/**
 * Who a pair/team consists of, independent of the order people were entered in. The key is the team's
 * identity (puzzling_team.composition_key) - this class is its only implementation, the historical
 * backfill goes through it as well.
 */
readonly final class TeamComposition
{
    private const string GUEST_PREFIX = 'g:';
    public const string ANONYMOUS_PREFIX = 'a:';

    /**
     * Characters of a guest's name. The member's key is a column of 255: the prefix, the name and "#2" of a second guest of
     * that name have to fit. What is typed longer is refused (PuzzlersGrouping::hasTooLongName()); a name from elsewhere - an
     * organiser's list, a profile - is cut here, the result itself keeps it whole
     */
    public const int LONGEST_GUEST_NAME = 250;

    /**
     * @param non-empty-list<TeamCompositionMember> $members Sorted by member key
     */
    private function __construct(
        public string $key,
        public array $members,
    ) {
    }

    public static function fromGroup(PuzzlersGroup $group): self
    {
        $members = [];
        $position = 0;

        foreach ($group->puzzlers as $puzzler) {
            // Unique per imported team, so two anonymous teams of the same size never become one team
            if ($puzzler->anonymousSlot !== null) {
                $members[$puzzler->anonymousSlot] = new TeamCompositionMember($puzzler->anonymousSlot, null, null, $position++);
                continue;
            }

            if ($puzzler->playerId !== null) {
                $memberKey = strtolower($puzzler->playerId);

                // The same account listed twice is one person
                if (isset($members[$memberKey])) {
                    continue;
                }

                $members[$memberKey] = new TeamCompositionMember($memberKey, $puzzler->playerId, null, $position++);
                continue;
            }

            $guestName = self::cleanGuestName($puzzler->playerName ?? '');
            $baseKey = self::GUEST_PREFIX . self::normaliseGuestName($guestName);
            $memberKey = $baseKey;

            // Two guests may share a name ("Jana" and "Jana") - they are still two people
            for ($i = 2; isset($members[$memberKey]); $i++) {
                $memberKey = $baseKey . '#' . $i;
            }

            $members[$memberKey] = new TeamCompositionMember($memberKey, null, $guestName, $position++);
        }

        ksort($members, SORT_STRING);

        /** @var non-empty-list<TeamCompositionMember> $sortedMembers */
        $sortedMembers = array_values($members);

        return new self(
            key: sha1(implode('|', array_keys($members))),
            members: $sortedMembers,
        );
    }

    public function size(): int
    {
        return count($this->members);
    }

    public static function guestMemberKey(string $guestName): string
    {
        return self::GUEST_PREFIX . self::normaliseGuestName($guestName);
    }

    /**
     * @param list<string> $memberKeys
     */
    public static function keyFromMemberKeys(array $memberKeys): string
    {
        sort($memberKeys, SORT_STRING);

        return sha1(implode('|', $memberKeys));
    }

    private static function cleanGuestName(string $name): string
    {
        return trim(mb_substr(trim((string) preg_replace('/\s+/u', ' ', $name)), 0, self::LONGEST_GUEST_NAME));
    }

    /**
     * "Žofie ", "zofie" and "ŽOFIE" are one guest.
     */
    private static function normaliseGuestName(string $name): string
    {
        $name = self::cleanGuestName($name);
        $decomposed = Normalizer::normalize($name, Normalizer::FORM_KD);

        if ($decomposed !== false) {
            $name = (string) preg_replace('/\p{Mn}+/u', '', $decomposed);
        }

        // A decomposed name can be longer than the one typed
        return mb_substr(mb_strtolower($name), 0, self::LONGEST_GUEST_NAME);
    }
}
