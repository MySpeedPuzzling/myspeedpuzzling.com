<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Entity;

use DateTimeImmutable;
use LogicException;
use PHPUnit\Framework\TestCase;
use Ramsey\Uuid\Uuid;
use ReflectionClass;
use SpeedPuzzling\Web\Entity\CompetitionParticipantRound;
use SpeedPuzzling\Web\Entity\CompetitionSeries;
use SpeedPuzzling\Web\Entity\CompetitionTeam;
use SpeedPuzzling\Web\Entity\League;
use SpeedPuzzling\Web\Entity\LeagueEntrant;
use SpeedPuzzling\Web\Entity\LeagueEntryLink;
use SpeedPuzzling\Web\Entity\Organization;
use SpeedPuzzling\Web\Exceptions\LeagueHomeInvalid;
use SpeedPuzzling\Web\Exceptions\LeagueInputRefused;
use SpeedPuzzling\Web\Value\League\LeagueEntrantSource;
use SpeedPuzzling\Web\Value\League\LeagueRuleChoice;
use SpeedPuzzling\Web\Value\League\LeagueRules;
use SpeedPuzzling\Web\Value\RoundCategory;

/**
 * A league has exactly one home (docs/features/leagues/README.md "Home") - the database has no CHECK for it.
 */
final class LeagueTest extends TestCase
{
    public function testExactlyOneHome(): void
    {
        $series = $this->series();
        $organization = $this->organization();

        self::assertSame($series, $this->league($series, null)->series);
        self::assertSame($organization, $this->league(null, $organization)->organization);

        foreach ([[null, null], [$series, $organization]] as [$s, $o]) {
            try {
                $this->league($s, $o);
                self::fail('LeagueHomeInvalid expected');
            } catch (LeagueHomeInvalid) {
            }
        }
    }

    public function testMovingHomeKeepsExactlyOne(): void
    {
        $league = $this->league($this->series(), null);
        $organization = $this->organization();

        $league->moveHome(null, $organization);
        self::assertNull($league->series);
        self::assertSame($organization, $league->organization);

        try {
            $league->moveHome(null, null);
            self::fail('LeagueHomeInvalid expected');
        } catch (LeagueHomeInvalid) {
            self::assertSame($organization, $league->organization, 'nothing changed');
        }
    }

    public function testPublishingKeepsTheFirstMomentAndRulesReadWhole(): void
    {
        $league = $this->league($this->series(), null);
        self::assertFalse($league->isPublished());

        $league->publish(new DateTimeImmutable('2027-01-10 10:00'));
        $league->publish(new DateTimeImmutable('2027-01-11 10:00'));
        self::assertEquals(new DateTimeImmutable('2027-01-10 10:00'), $league->publishedAt);

        $league->unpublish();
        self::assertFalse($league->isPublished());

        $league->edit('Renamed', null, RoundCategory::Duo, new LeagueRules(count: new LeagueRuleChoice('best_n', ['n' => 4])));
        self::assertSame(['n' => 4], $league->rules()->count->params);
        self::assertSame('winter-league', $league->slug, 'a rename keeps the address');
    }

    public function testAnEntryLinkNamesExactlyOneEntryAndASubstituteNeedsATeam(): void
    {
        $league = $this->league($this->series(), null);
        $team = new ReflectionClass(CompetitionTeam::class)->newInstanceWithoutConstructor();
        $participantRound = new ReflectionClass(CompetitionParticipantRound::class)->newInstanceWithoutConstructor();
        $at = new DateTimeImmutable('2027-01-10');

        self::assertFalse(new LeagueEntryLink(Uuid::uuid7(), $league, null, $team, null, $at, substitute: true)->substitute, '"not in this league" is never a substitute');

        $entrant = new LeagueEntrant(Uuid::uuid7(), $league, 'Corner Crew', LeagueEntrantSource::Manual, $at);
        self::assertTrue(new LeagueEntryLink(Uuid::uuid7(), $league, $participantRound, null, $entrant, $at, substitute: true)->substitute);

        foreach ([[null, null], [$participantRound, $team]] as [$pr, $t]) {
            try {
                new LeagueEntryLink(Uuid::uuid7(), $league, $pr, $t, $entrant, $at);
                self::fail('LogicException expected');
            } catch (LogicException) {
            }
        }
    }

    public function testATombstoneKeepsItsFirstMomentAndIsRestored(): void
    {
        $at = new DateTimeImmutable('2027-01-10');
        $entrant = new LeagueEntrant(Uuid::uuid7(), $this->league($this->series(), null), 'Corner Crew', LeagueEntrantSource::Manual, $at);

        $entrant->remove($at);
        $entrant->remove($at->modify('+1 day'));
        self::assertEquals($at, $entrant->removedAt);
        self::assertTrue($entrant->isRemoved());

        $entrant->restore();
        self::assertFalse($entrant->isRemoved());
        self::assertSame('t-1001', LeagueEntrant::externalIdKey(' T-1001 '));
    }

    public function testNames(): void
    {
        self::assertSame('Winter League', League::cleanName("  Winter\tLeague "));
        self::assertNull(League::cleanDescription("  \n "));

        foreach (['', '   ', str_repeat('x', 81)] as $name) {
            try {
                League::cleanName($name);
                self::fail('LeagueInputRefused expected');
            } catch (LeagueInputRefused $exception) {
                self::assertSame('name', $exception->field);
            }
        }
    }

    private function league(null|CompetitionSeries $series, null|Organization $organization): League
    {
        return new League(Uuid::uuid7(), 'Winter League', 'winter-league', $series, $organization, RoundCategory::Duo, new LeagueRules(), new DateTimeImmutable('2027-01-01'));
    }

    private function series(): CompetitionSeries
    {
        return new CompetitionSeries(Uuid::uuid7(), 'Pub Nights', 'pub-nights', null, null, null);
    }

    private function organization(): Organization
    {
        return new Organization(Uuid::uuid7(), 'Puzzle Club', 'puzzle-club', new DateTimeImmutable('2026-01-01'));
    }
}
