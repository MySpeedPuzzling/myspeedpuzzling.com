<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Value;

use DateTimeImmutable;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use SpeedPuzzling\Web\Results\PlayerProfile;
use SpeedPuzzling\Web\Results\SkillShareBefore;
use SpeedPuzzling\Web\Value\SkillTier;
use SpeedPuzzling\Web\Value\SkillTierStanding;
use SpeedPuzzling\Web\Value\SkillTierState;

/**
 * Who sees what of a player's skill tier: one decision for the line on the profile and the card behind it
 */
final class SkillTierStandingTest extends TestCase
{
    /**
     * @param array<string, mixed> $player
     */
    #[DataProvider('provideWhoSeesWhat')]
    public function testWhoSeesWhat(array $player, null|bool $viewerIsMember, null|SkillTierState $state, bool $share, bool $details, bool $own = false, bool $beside = true): void
    {
        $viewer = $viewerIsMember === null ? null : self::profile(['playerId' => $own ? 'player' : 'viewer', 'activeMembership' => $viewerIsMember]);
        $standing = SkillTierStanding::of(self::profile($player), $viewer, $beside);

        self::assertSame($state, $standing?->state);
        self::assertSame($share, $standing?->percentile !== null);
        self::assertSame($details, $standing !== null && $standing->hasDetails());
    }

    /**
     * @return iterable<string, array{0: array<string, mixed>, 1: null|bool, 2: null|SkillTierState, 3: bool, 4: bool, 5?: bool, 6?: bool}>
     */
    public static function provideWhoSeesWhat(): iterable
    {
        $rated = ['skillTier' => SkillTier::Expert, 'skillPercentile' => 87.6];

        yield 'a guest: nothing, no lock' => [$rated, null, null, false, false];
        yield 'a member' => [$rated, true, SkillTierState::Tier, true, true];
        yield 'without a membership: a lock' => [$rated, false, SkillTierState::Locked, false, false];
        yield 'the lock never stands alone' => [$rated, false, null, false, false, false, false];
        yield 'one\'s own without a membership: a lock too' => [$rated, false, SkillTierState::Locked, false, false, true];
        yield 'a member, no tier yet' => [[], true, SkillTierState::NotYet, false, true];
        yield 'out of the rankings' => [$rated + ['rankingOptedOut' => true], true, null, false, false];
        yield 'out of the rankings, oneself' => [$rated + ['rankingOptedOut' => true], true, null, false, false, true];
        yield 'private, a stranger' => [$rated + ['isPrivate' => true, 'isPrivateProfile' => true], true, null, false, false];
        yield 'private, somebody allowed: the name alone' => [$rated + ['isPrivateProfile' => true], true, SkillTierState::Tier, false, false];
        yield 'private, oneself: the name alone' => [$rated + ['isPrivate' => true, 'isPrivateProfile' => true], true, SkillTierState::Tier, false, false, true];
        yield 'private without a tier: no "yet"' => [['isPrivateProfile' => true], true, null, false, false, true];
        yield 'private, without a membership: no lock' => [$rated + ['isPrivateProfile' => true], false, null, false, false];
    }

    #[DataProvider('provideTheWay')]
    public function testTheWayToTheNextTier(SkillTier $tier, float $percentile, null|SkillTier $next, null|float $way, null|float $gap): void
    {
        $standing = SkillTierStanding::of(
            self::profile(['skillTier' => $tier, 'skillPercentile' => $percentile]),
            self::profile(['playerId' => 'viewer', 'activeMembership' => true]),
            true,
        );

        self::assertNotNull($standing);
        self::assertSame($next, $standing->nextTier());
        self::assertSame($gap, $standing->gapToNextTier());

        if ($way === null) {
            self::assertNull($standing->wayToNextTier());
        } else {
            self::assertEqualsWithDelta($way, $standing->wayToNextTier(), 0.1);
        }
    }

    /**
     * @return iterable<string, array{SkillTier, float, null|SkillTier, null|float, null|float}>
     */
    public static function provideTheWay(): iterable
    {
        $from = (float) SkillTier::Master->minimumPercentile();
        $to = (float) SkillTier::Legend->minimumPercentile();

        yield 'in the middle' => [SkillTier::Master, ($from + $to) / 2, SkillTier::Legend, 50.0, round(($to - $from) / 2, 1)];
        yield 'just reached: begun, not empty' => [SkillTier::Master, $from, SkillTier::Legend, 2.0, round($to - $from, 1)];
        yield 'rounded up to the next one: not full, not "0.0% to go"' => [SkillTier::Master, $to, SkillTier::Legend, 98.0, 0.1];
        yield 'nothing above' => [SkillTier::Legend, 99.7, null, null, null];
    }

    #[DataProvider('provideShares')]
    public function testTheChangeIsTheDifferenceOfWhatIsWritten(float $before, float $now, float $gained): void
    {
        self::assertSame($gained, new SkillShareBefore(new DateTimeImmutable('2026-06-14'), $before)->gainedTo($now));
    }

    /**
     * @return iterable<string, array{float, float, float}>
     */
    public static function provideShares(): iterable
    {
        yield 'a smaller share is a gain' => [95.3, 95.9, 0.6];
        yield 'a larger one is a loss' => [95.9, 95.3, -0.6];
        yield 'reads the same' => [95.91, 95.94, 0.0];
        yield 'both ends of the very first' => [99.97, 100.0, 0.0];
    }

    /**
     * @param array<string, mixed> $values
     */
    private static function profile(array $values): PlayerProfile
    {
        $class = new \ReflectionClass(PlayerProfile::class);
        $profile = $class->newInstanceWithoutConstructor();
        $values += ['playerId' => 'player', 'activeMembership' => false, 'rankingOptedOut' => false, 'isPrivate' => false, 'isPrivateProfile' => false, 'skillTier' => null, 'skillPercentile' => null];

        foreach ($values as $name => $value) {
            $class->getProperty($name)->setValue($profile, $value);
        }

        return $profile;
    }
}
