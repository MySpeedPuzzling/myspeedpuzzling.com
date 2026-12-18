<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\MessageHandler\Leagues;

use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Exceptions\InvalidLeagueRules;
use SpeedPuzzling\Web\Exceptions\LeagueAccessDenied;
use SpeedPuzzling\Web\Exceptions\LeagueCategoryLocked;
use SpeedPuzzling\Web\Exceptions\LeagueHomeInvalid;
use SpeedPuzzling\Web\Exceptions\LeagueInputRefused;
use SpeedPuzzling\Web\Exceptions\LeagueNotFound;
use SpeedPuzzling\Web\Exceptions\LeagueSlugTaken;
use SpeedPuzzling\Web\Message\CreateLeague;
use SpeedPuzzling\Web\Message\DeleteLeague;
use SpeedPuzzling\Web\Message\EditLeague;
use SpeedPuzzling\Web\Message\MoveLeagueHome;
use SpeedPuzzling\Web\Message\PublishLeague;
use SpeedPuzzling\Web\Message\UnpublishLeague;
use SpeedPuzzling\Web\Tests\DataFixtures\LeagueFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\OrganizationFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Value\League\LeagueRules;
use SpeedPuzzling\Web\Value\League\LeagueRuleChoice;
use SpeedPuzzling\Web\Value\RoundCategory;

/**
 * CreateLeague, EditLeague, MoveLeagueHome, PublishLeague / UnpublishLeague, DeleteLeague (docs/features/leagues/README.md
 * "Write model").
 */
final class LeagueSettingsHandlersTest extends LeagueHandlerTestCase
{
    public function testTheHomesTeamCreatesAnUnpublishedLeagueWithASlugFromItsName(): void
    {
        $id = Uuid::uuid7();
        $this->messageBus->dispatch(new CreateLeague($id, '  Riverbend Pairs League ', RoundCategory::Duo, null, OrganizationFixture::ORGANIZATION_RIVERBEND, PlayerFixture::PLAYER_WITH_FAVORITES, description: "Every Tuesday.\r\n"));

        $row = $this->connection->fetchAssociative('SELECT * FROM league WHERE id = :id', ['id' => $id->toString()]);
        self::assertIsArray($row);
        self::assertSame('Riverbend Pairs League', $row['name']);
        self::assertSame('riverbend-pairs-league', $row['slug']);
        self::assertSame(OrganizationFixture::ORGANIZATION_RIVERBEND, $row['organization_id']);
        self::assertNull($row['series_id']);
        self::assertNull($row['published_at']);
        self::assertSame('duo', $row['category']);
        self::assertSame('Every Tuesday.', $row['description']);
        self::assertSame(PlayerFixture::PLAYER_WITH_FAVORITES, $row['created_by_player_id']);
        // Stored as the strategies normalise them (defaults filled)
        self::assertIsString($row['rules']);
        $stored = json_decode($row['rules'], true);
        self::assertIsArray($stored);
        self::assertIsArray($stored['count']);
        self::assertIsArray($stored['sides']);
        // jsonb orders the keys itself
        self::assertEquals(['n' => null, 'dropTiming' => 'at_end', 'minWeeks' => 0, 'substituteNights' => 'counts'], $stored['count']['params']);
        self::assertSame(['k' => null], $stored['sides']['params']);

        // The same name again - numbered
        $second = Uuid::uuid7();
        $this->messageBus->dispatch(new CreateLeague($second, 'Riverbend Pairs League', RoundCategory::Duo, OrganizationFixture::SERIES_LANTERN_NIGHTS, null, null));
        self::assertSame('riverbend-pairs-league-2', $this->connection->fetchOne('SELECT slug FROM league WHERE id = :id', ['id' => $second->toString()]));
    }

    public function testNobodyElseCreatesOneThere(): void
    {
        $this->expectException(LeagueAccessDenied::class);

        $this->messageBus->dispatch(new CreateLeague(Uuid::uuid7(), 'Not mine', RoundCategory::Solo, LeagueFixture::SERIES_BROOKFIELD, null, PlayerFixture::PLAYER_REGULAR));
    }

    public function testAnAdminCreatesOneAnywhere(): void
    {
        $id = Uuid::uuid7();
        $this->messageBus->dispatch(new CreateLeague($id, 'Admin league', RoundCategory::Solo, LeagueFixture::SERIES_BROOKFIELD, null, PlayerFixture::PLAYER_ADMIN));

        self::assertSame(1, $this->rows('SELECT COUNT(*) FROM league WHERE id = :id', ['id' => $id->toString()]));
    }

    public function testExactlyOneExistingHome(): void
    {
        foreach ([[null, null], [LeagueFixture::SERIES_BROOKFIELD, OrganizationFixture::ORGANIZATION_RIVERBEND], ['018d0060-0000-0000-0000-00000000ffff', null], ['not-a-uuid', null]] as [$series, $organization]) {
            try {
                $this->messageBus->dispatch(new CreateLeague(Uuid::uuid7(), 'Homeless', RoundCategory::Solo, $series, $organization, null));
                self::fail('LeagueHomeInvalid expected');
            } catch (LeagueHomeInvalid) {
            }
        }

        self::assertSame(3, $this->rows('SELECT COUNT(*) FROM league'), 'the fixtures\' three only');
    }

    public function testAGivenSlugMustBeValidAndFree(): void
    {
        try {
            $this->messageBus->dispatch(new CreateLeague(Uuid::uuid7(), 'Taken', RoundCategory::Duo, LeagueFixture::SERIES_BROOKFIELD, null, null, slug: LeagueFixture::LEAGUE_PAIRS_SLUG));
            self::fail('LeagueSlugTaken expected');
        } catch (LeagueSlugTaken $exception) {
            self::assertSame(LeagueFixture::LEAGUE_PAIRS_SLUG, $exception->slug);
        }

        try {
            $this->messageBus->dispatch(new CreateLeague(Uuid::uuid7(), 'Invalid', RoundCategory::Duo, LeagueFixture::SERIES_BROOKFIELD, null, null, slug: 'Not A Slug'));
            self::fail('LeagueInputRefused expected');
        } catch (LeagueInputRefused $exception) {
            self::assertSame(LeagueInputRefused::INVALID_SLUG, $exception->reason);
        }
    }

    public function testEditKeepsTheSlugUnlessGivenAndLocksTheCategoryOnceItHasRounds(): void
    {
        $rules = new LeagueRules(count: new LeagueRuleChoice('best_n', ['n' => 3, 'dropTiming' => 'every_week', 'minWeeks' => 0, 'substituteNights' => 'not_counted']), sides: new LeagueRuleChoice('sum_top_equal', ['k' => 2]));
        $this->messageBus->dispatch(new EditLeague(LeagueFixture::LEAGUE_PAIRS, 'Brookfield Pairs', 'New text', RoundCategory::Duo, $rules));

        $row = $this->connection->fetchAssociative('SELECT name, slug, description, rules FROM league WHERE id = :id', ['id' => LeagueFixture::LEAGUE_PAIRS]);
        self::assertIsArray($row);
        self::assertSame('Brookfield Pairs', $row['name']);
        self::assertSame(LeagueFixture::LEAGUE_PAIRS_SLUG, $row['slug']);
        self::assertSame('New text', $row['description']);
        self::assertIsString($row['rules']);
        self::assertEquals($rules->toArray(), json_decode($row['rules'], true));

        // Its own slug is free for it; another league's is not
        $this->messageBus->dispatch(new EditLeague(LeagueFixture::LEAGUE_PAIRS, 'Brookfield Pairs', null, RoundCategory::Duo, $rules, slug: LeagueFixture::LEAGUE_PAIRS_SLUG));
        $this->messageBus->dispatch(new EditLeague(LeagueFixture::LEAGUE_PAIRS, 'Brookfield Pairs', null, RoundCategory::Duo, $rules, slug: 'brookfield-pairs'));
        self::assertSame('brookfield-pairs', $this->connection->fetchOne('SELECT slug FROM league WHERE id = :id', ['id' => LeagueFixture::LEAGUE_PAIRS]));

        try {
            $this->messageBus->dispatch(new EditLeague(LeagueFixture::LEAGUE_PAIRS, 'Brookfield Pairs', null, RoundCategory::Duo, $rules, slug: LeagueFixture::LEAGUE_RIVERBEND_SLUG));
            self::fail('LeagueSlugTaken expected');
        } catch (LeagueSlugTaken) {
        }

        try {
            $this->messageBus->dispatch(new EditLeague(LeagueFixture::LEAGUE_PAIRS, 'Brookfield Pairs', null, RoundCategory::Team, $rules));
            self::fail('LeagueCategoryLocked expected');
        } catch (LeagueCategoryLocked) {
        }

        // A rule no strategy takes is refused - nothing changes
        try {
            $this->messageBus->dispatch(new EditLeague(LeagueFixture::LEAGUE_PAIRS, 'Changed', null, RoundCategory::Duo, new LeagueRules(scoring: new LeagueRuleChoice('no_such_mode'))));
            self::fail('InvalidLeagueRules expected');
        } catch (InvalidLeagueRules $exception) {
            self::assertSame('scoring', $exception->field);
        }

        self::assertSame('Brookfield Pairs', $this->connection->fetchOne('SELECT name FROM league WHERE id = :id', ['id' => LeagueFixture::LEAGUE_PAIRS]));

        // Without rounds the category is free
        $this->messageBus->dispatch(new EditLeague(LeagueFixture::LEAGUE_RIVERBEND, 'Riverbend Pairs League', null, RoundCategory::Duo, new LeagueRules()));
        self::assertSame('duo', $this->connection->fetchOne('SELECT category FROM league WHERE id = :id', ['id' => LeagueFixture::LEAGUE_RIVERBEND]));
    }

    public function testMovingHomeNeedsTheNewHomesRights(): void
    {
        try {
            $this->messageBus->dispatch(new MoveLeagueHome(LeagueFixture::LEAGUE_RIVERBEND, LeagueFixture::SERIES_BROOKFIELD, null, PlayerFixture::PLAYER_WITH_FAVORITES));
            self::fail('LeagueAccessDenied expected');
        } catch (LeagueAccessDenied) {
        }

        $this->messageBus->dispatch(new MoveLeagueHome(LeagueFixture::LEAGUE_RIVERBEND, LeagueFixture::SERIES_BROOKFIELD, null, PlayerFixture::PLAYER_WITH_STRIPE));

        $row = $this->connection->fetchAssociative('SELECT series_id, organization_id FROM league WHERE id = :id', ['id' => LeagueFixture::LEAGUE_RIVERBEND]);
        self::assertSame(['series_id' => LeagueFixture::SERIES_BROOKFIELD, 'organization_id' => null], $row);

        $this->expectException(LeagueHomeInvalid::class);
        $this->messageBus->dispatch(new MoveLeagueHome(LeagueFixture::LEAGUE_RIVERBEND, null, null, null));
    }

    public function testPublishKeepsTheFirstMomentAndUnpublishTakesItOff(): void
    {
        $first = $this->connection->fetchOne('SELECT published_at FROM league WHERE id = :id', ['id' => LeagueFixture::LEAGUE_PAIRS]);
        $this->messageBus->dispatch(new PublishLeague(LeagueFixture::LEAGUE_PAIRS));
        self::assertSame($first, $this->connection->fetchOne('SELECT published_at FROM league WHERE id = :id', ['id' => LeagueFixture::LEAGUE_PAIRS]));

        $this->messageBus->dispatch(new UnpublishLeague(LeagueFixture::LEAGUE_PAIRS));
        self::assertNull($this->connection->fetchOne('SELECT published_at FROM league WHERE id = :id', ['id' => LeagueFixture::LEAGUE_PAIRS]));

        $this->messageBus->dispatch(new PublishLeague(LeagueFixture::LEAGUE_RIVERBEND));
        self::assertNotNull($this->connection->fetchOne('SELECT published_at FROM league WHERE id = :id', ['id' => LeagueFixture::LEAGUE_RIVERBEND]));
    }

    public function testDeleteTakesEverythingOfTheLeagueAndNothingOfTheEvents(): void
    {
        $entries = $this->rows('SELECT COUNT(*) FROM competition_participant_round');
        $this->messageBus->dispatch(new DeleteLeague(LeagueFixture::LEAGUE_PAIRS));

        foreach (['league', 'league_division', 'league_group', 'league_week', 'league_entrant'] as $table) {
            $column = $table === 'league' ? 'id' : 'league_id';
            self::assertSame(0, $this->rows("SELECT COUNT(*) FROM {$table} WHERE {$column} = :id", ['id' => LeagueFixture::LEAGUE_PAIRS]), $table);
        }

        self::assertSame(0, $this->rows('SELECT COUNT(*) FROM league_entrant_link WHERE league_id = :id', ['id' => LeagueFixture::LEAGUE_PAIRS]));
        self::assertSame(0, $this->rows('SELECT COUNT(*) FROM league_week_round'));
        self::assertSame($entries, $this->rows('SELECT COUNT(*) FROM competition_participant_round'));
        self::assertSame(21, $this->rows('SELECT COUNT(*) FROM competition_round WHERE competition_id IN (:a, :b)', ['a' => LeagueFixture::VENUE_A, 'b' => LeagueFixture::VENUE_B]));

        $this->expectException(LeagueNotFound::class);
        $this->messageBus->dispatch(new PublishLeague(LeagueFixture::LEAGUE_PAIRS));
    }
}
