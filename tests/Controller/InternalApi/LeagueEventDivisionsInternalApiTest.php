<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller\InternalApi;

use SpeedPuzzling\Web\Tests\DataFixtures\LeagueFixture;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * Divisions from the event over the internal API (docs/features/leagues/moving-divisions.md Part 1): the settings as plain
 * fields of `rules`, the mapping read and written on its own, a division's short mark - all additive.
 */
final class LeagueEventDivisionsInternalApiTest extends WebTestCase
{
    use InternalApiRequests;

    public function testSettingsMappingAndShortMarks(): void
    {
        $browser = self::createClient();
        $base = '/internal-api/leagues/' . LeagueFixture::LEAGUE_PAIRS;

        $league = self::callInternalApi($browser, 'GET', $base);
        self::assertResponseIsSuccessful();
        self::assertIsArray($league['rules']);
        self::assertSame('team', $league['rules']['divisionsFrom'], 'the defaults are always told');
        self::assertSame('played_here', $league['rules']['divisionTables']);

        // Sam is linked to teams of two divisions: switching is refused, naming them
        $refused = self::callInternalApi($browser, 'PATCH', $base, ['rules' => ['divisionsFrom' => 'event']]);
        self::assertResponseStatusCodeSame(409);
        self::assertSame('teams_in_several_divisions', $refused['code']);
        self::assertSame([LeagueFixture::PARTICIPANT_A_SUB_SAM], $refused['participantIds']);

        $invalid = self::callInternalApi($browser, 'PATCH', $base, ['rules' => ['divisionTables' => 'everyone_everywhere']]);
        self::assertResponseStatusCodeSame(422);
        self::assertSame('divisionTables', $invalid['field'] ?? $invalid['family'] ?? null);

        $tables = self::callInternalApi($browser, 'PATCH', $base, ['rules' => ['divisionTables' => 'now_all']]);
        self::assertResponseIsSuccessful();
        self::assertIsArray($tables['rules']);
        self::assertSame('now_all', $tables['rules']['divisionTables']);

        // The mapping: none of the league's events has divisions
        $mapping = self::callInternalApi($browser, 'GET', $base . '/event-divisions');
        self::assertResponseIsSuccessful();
        self::assertSame(['leagueId' => LeagueFixture::LEAGUE_PAIRS, 'eventDivisions' => []], $mapping);

        $unknown = self::callInternalApi($browser, 'PUT', $base . '/event-divisions', ['divisions' => ['018d0060-0000-0000-0000-000000009999' => LeagueFixture::LEAGUE_DIVISION_RELAXED]]);
        self::assertResponseStatusCodeSame(422);
        self::assertSame('unknown', $unknown['code']);

        // A short mark: set, kept when left out, cleared with null
        $divisions = self::callInternalApi($browser, 'PUT', $base . '/divisions', ['divisions' => [
            ['id' => LeagueFixture::LEAGUE_DIVISION_COMPETITIVE, 'name' => 'Competitive', 'shortName' => 'Comp'],
            ['id' => LeagueFixture::LEAGUE_DIVISION_RELAXED, 'name' => 'Relaxed'],
        ]]);
        self::assertResponseIsSuccessful();
        self::assertIsArray($divisions['divisions']);
        self::assertSame(['Comp', null], array_column($divisions['divisions'], 'shortName'));

        $kept = self::callInternalApi($browser, 'PUT', $base . '/divisions', ['divisions' => [
            ['id' => LeagueFixture::LEAGUE_DIVISION_COMPETITIVE, 'name' => 'Competitive'],
            ['id' => LeagueFixture::LEAGUE_DIVISION_RELAXED, 'name' => 'Relaxed', 'shortName' => 'Rel'],
        ]]);
        self::assertIsArray($kept['divisions']);
        self::assertSame(['Comp', 'Rel'], array_column($kept['divisions'], 'shortName'));

        $cleared = self::callInternalApi($browser, 'PUT', $base . '/divisions', ['divisions' => [
            ['id' => LeagueFixture::LEAGUE_DIVISION_COMPETITIVE, 'name' => 'Competitive', 'shortName' => null],
            ['id' => LeagueFixture::LEAGUE_DIVISION_RELAXED, 'name' => 'Relaxed'],
        ]]);
        self::assertIsArray($cleared['divisions']);
        self::assertSame([null, 'Rel'], array_column($cleared['divisions'], 'shortName'));
    }
}
