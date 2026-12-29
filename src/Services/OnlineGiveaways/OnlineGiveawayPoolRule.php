<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\OnlineGiveaways;

use SpeedPuzzling\Web\Results\OnlineGiveawayPoolPerson;
use SpeedPuzzling\Web\Value\OnlineGiveawayPool;

/**
 * Who a giveaway may draw now (docs/features/online-competitions/venue-parts.md §6 "Steps" 2, "Rules") - the one rule,
 * for the hosts' count on the page and for the draw under the lock (which reads the people again, never posted ids):
 *
 * - the people of GetOnlineGiveawayPool (going, no hosts, nobody banned from the venue, each person once);
 * - in the giveaway's pool: `listed` everybody, `came` who came (a finished person came), `finished` who finished,
 *   `unofficial` who finished or has an accepted unofficial result;
 * - unless the giveaway asks for them too (`includeOffline`): nobody who only solved offline (`offlineOnly` - one round
 *   taken part in live is enough to be in), whatever the pool;
 * - not taken out by a host (`excluded` participant ids);
 * - not drawn in this giveaway before (also a replaced one - "not here" is not drawn again);
 * - unless the giveaway allows it: not a winner of another giveaway of the event (not replaced, giveaway not removed);
 * - a person is a participant row or, when linked, the player (a player is never drawn twice through two rows).
 *
 * Sorted by participant id - the order the draw stores.
 */
final readonly class OnlineGiveawayPoolRule
{
    /**
     * @param list<OnlineGiveawayPoolPerson> $people
     * @param list<string> $excluded participant ids a host took out
     * @param list<array{participantId: string, playerId: null|string}> $drawnHere every draw of this giveaway
     * @param list<array{participantId: string, playerId: null|string}> $wonElsewhere winners of the event's other giveaways
     * @return list<string> participant ids
     */
    public static function eligible(array $people, OnlineGiveawayPool $pool, array $excluded, array $drawnHere, array $wonElsewhere, bool $repeatWinners, bool $includeOffline = false): array
    {
        $out = array_fill_keys(array_map(strtolower(...), $excluded), true);

        foreach ([...$drawnHere, ...($repeatWinners ? [] : $wonElsewhere)] as $winner) {
            $out[strtolower($winner['participantId'])] = true;

            if ($winner['playerId'] !== null) {
                $out['player:' . strtolower($winner['playerId'])] = true;
            }
        }

        $ids = [];

        foreach ($people as $person) {
            if (!self::inPool($person, $pool, $includeOffline) || isset($out[$person->participantId]) || ($person->playerId !== null && isset($out['player:' . $person->playerId]))) {
                continue;
            }

            $ids[] = $person->participantId;
        }

        sort($ids, SORT_STRING);

        return $ids;
    }

    public static function inPool(OnlineGiveawayPoolPerson $person, OnlineGiveawayPool $pool, bool $includeOffline = false): bool
    {
        if ($person->offlineOnly && $includeOffline === false) {
            return false;
        }

        return match ($pool) {
            OnlineGiveawayPool::Listed => true,
            OnlineGiveawayPool::Came => $person->came || $person->finished,
            OnlineGiveawayPool::Finished => $person->finished,
            OnlineGiveawayPool::Unofficial => $person->finished || $person->unofficial,
        };
    }

    /**
     * How many people each pool holds (hosts, the banned and doubles already out) - the form's "N people"
     *
     * @param list<OnlineGiveawayPoolPerson> $people
     * @return array<string, int> pool value => count
     */
    public static function counts(array $people, bool $includeOffline = false): array
    {
        $counts = [];

        foreach (OnlineGiveawayPool::cases() as $pool) {
            $counts[$pool->value] = count(array_filter($people, static fn (OnlineGiveawayPoolPerson $person): bool => self::inPool($person, $pool, $includeOffline)));
        }

        return $counts;
    }
}
