<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\OnlineGiveaways;

use PHPUnit\Framework\TestCase;
use SpeedPuzzling\Web\Results\OnlineGiveawayPoolPerson;
use SpeedPuzzling\Web\Services\OnlineGiveaways\OnlineGiveawayPoolRule;
use SpeedPuzzling\Web\Value\OnlineGiveawayPool;

/**
 * Who a giveaway may draw (OnlineGiveawayPoolRule, venue-parts.md §6 "Steps" 2, "Rules"): each pool, names taken out,
 * nobody drawn twice in one giveaway (also a replaced one), a winner of another giveaway only with the tick - by row
 * and by player - and the order the draw stores.
 */
final class OnlineGiveawayPoolRuleTest extends TestCase
{
    private const string CAME = 'c0000000-0000-7000-8000-000000000001';
    private const string FINISHED = 'b0000000-0000-7000-8000-000000000002';
    private const string UNOFFICIAL = 'a0000000-0000-7000-8000-000000000003';
    private const string LISTED = 'd0000000-0000-7000-8000-000000000004';

    /**
     * @return list<OnlineGiveawayPoolPerson>
     */
    private static function people(): array
    {
        return [
            new OnlineGiveawayPoolPerson(self::CAME, 'player-came', 'Came', came: true, finished: false),
            new OnlineGiveawayPoolPerson(self::FINISHED, null, 'Finished', came: false, finished: true),
            new OnlineGiveawayPoolPerson(self::UNOFFICIAL, null, 'Unofficial', came: false, finished: false, unofficial: true),
            new OnlineGiveawayPoolPerson(self::LISTED, 'player-listed', 'Listed', came: false, finished: false),
        ];
    }

    public function testEachPoolHoldsWhoItSaysSortedAsTheDrawStoresThem(): void
    {
        $expected = [
            'came' => [self::FINISHED, self::CAME],
            'finished' => [self::FINISHED],
            'unofficial' => [self::UNOFFICIAL, self::FINISHED],
            'listed' => [self::UNOFFICIAL, self::FINISHED, self::CAME, self::LISTED],
        ];

        foreach (OnlineGiveawayPool::cases() as $pool) {
            self::assertSame($expected[$pool->value], OnlineGiveawayPoolRule::eligible(self::people(), $pool, [], [], [], false), $pool->value);
        }

        self::assertSame(['came' => 2, 'finished' => 1, 'unofficial' => 2, 'listed' => 4], OnlineGiveawayPoolRule::counts(self::people()));
    }

    /**
     * Whoever only solved offline is in no pool until the giveaway asks for them - the count and the draw alike
     */
    public function testOfflineOnlyPeopleAreInNoPoolUnlessAskedFor(): void
    {
        $offline = 'c0000000-0000-7000-8000-000000000005';
        $people = [...self::people(), new OnlineGiveawayPoolPerson($offline, null, 'Offline', came: true, finished: true, unofficial: true, offlineOnly: true)];

        foreach (OnlineGiveawayPool::cases() as $pool) {
            self::assertNotContains($offline, OnlineGiveawayPoolRule::eligible($people, $pool, [], [], [], false), $pool->value);
            self::assertContains($offline, OnlineGiveawayPoolRule::eligible($people, $pool, [], [], [], false, includeOffline: true), $pool->value);
        }

        self::assertSame(OnlineGiveawayPoolRule::counts(self::people()), OnlineGiveawayPoolRule::counts($people));
        self::assertSame(['came' => 3, 'finished' => 2, 'unofficial' => 3, 'listed' => 5], OnlineGiveawayPoolRule::counts($people, includeOffline: true));
    }

    public function testTakenOutDrawnHereAndWinnersElsewhereAreLeftOut(): void
    {
        $listed = OnlineGiveawayPool::Listed;

        self::assertSame([self::UNOFFICIAL, self::FINISHED, self::LISTED], OnlineGiveawayPoolRule::eligible(self::people(), $listed, [strtoupper(self::CAME)], [], [], false), 'a name a host took out');
        self::assertSame([self::UNOFFICIAL, self::FINISHED, self::CAME], OnlineGiveawayPoolRule::eligible(self::people(), $listed, [], [['participantId' => self::LISTED, 'playerId' => null]], [], true), 'drawn here (also replaced) - never twice, even with the tick');

        $elsewhere = [['participantId' => 'e0000000-0000-7000-8000-000000000009', 'playerId' => 'player-came']];
        self::assertSame([self::UNOFFICIAL, self::FINISHED, self::LISTED], OnlineGiveawayPoolRule::eligible(self::people(), $listed, [], [], $elsewhere, false), 'a player who won another giveaway through another row');
        self::assertSame([self::UNOFFICIAL, self::FINISHED, self::CAME, self::LISTED], OnlineGiveawayPoolRule::eligible(self::people(), $listed, [], [], $elsewhere, true), 'with the tick they may win again');
    }
}
