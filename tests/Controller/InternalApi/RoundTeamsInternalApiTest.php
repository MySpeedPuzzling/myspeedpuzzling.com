<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller\InternalApi;

use Doctrine\DBAL\Connection;
use SpeedPuzzling\Web\Tests\DataFixtures\CompetitionFixture;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * Pairs and teams of a round through the internal API (docs/features/internal-api.md "Pairs and teams of a round"):
 * POST /internal-api/rounds/{id}/teams creates them through the participants sheet's write message, once - and an
 * official result then goes on a pair/team by its entry, also on one without any named people (a past event backfilled).
 * The rounds are made on WJPC 2024 by the API. Made-up names only.
 */
final class RoundTeamsInternalApiTest extends WebTestCase
{
    use InternalApiRequests;

    private const string COMPETITION = CompetitionFixture::COMPETITION_WJPC_2024;
    private const string UNKNOWN_ROUND = '018d0004-0000-0000-0000-00000000fffe';

    public function testTeamsAreCreatedOnceAndAnEmptyTeamGetsItsResult(): void
    {
        $browser = self::createClient();
        $roundId = self::createRound($browser, 'Teams Backfill', 'team');

        $body = ['teams' => [
            ['name' => 'Puzzle  Pals', 'members' => [['name' => 'Robin Example', 'country' => 'US'], ['name' => 'Sam Sample']]],
            ['name' => 'Corner Crew', 'members' => []],
            // The same team again (case and spaces do not matter) - one team, the members of both
            ['name' => 'puzzle pals', 'members' => [['name' => 'Kim Placeholder'], ['name' => 'robin example']]],
        ]];
        $answer = self::callInternalApi($browser, 'POST', self::teamsUrl($roundId), $body);

        self::assertResponseStatusCodeSame(201, (string) json_encode($answer));
        self::assertSame($roundId, $answer['roundId']);
        $teams = self::list($answer['teams']);
        self::assertCount(2, $teams);
        $pals = self::map($teams[0]);
        $crew = self::map($teams[1]);
        self::assertSame(['Puzzle Pals', true], [$pals['name'], $pals['created']]);
        self::assertSame(['Corner Crew', true, []], [$crew['name'], $crew['created'], $crew['members']]);
        $members = array_map(self::map(...), self::list($pals['members']));
        self::assertSame(['Robin Example', 'Sam Sample', 'Kim Placeholder'], array_column($members, 'name'));
        self::assertSame([true, true, true], array_column($members, 'created'));

        $palsId = self::str($pals['teamId']);
        $crewId = self::str($crew['teamId']);
        self::assertSame(['Corner Crew' => 0, 'Puzzle Pals' => 3], self::teamSizes($roundId));
        self::assertSame('us', self::connection()->fetchOne('SELECT country FROM competition_participant WHERE id = :id', ['id' => $members[0]['participantId']]));

        // Again, plus a missing member - nothing created twice, Alex joins the existing team
        $body['teams'][] = ['name' => 'CORNER CREW', 'members' => [['name' => 'Alex Dummy']]];
        $again = self::callInternalApi($browser, 'POST', self::teamsUrl($roundId), $body);
        self::assertResponseStatusCodeSame(201, (string) json_encode($again));
        $againTeams = array_map(self::map(...), self::list($again['teams']));
        self::assertSame([$palsId, $crewId], array_column($againTeams, 'teamId'));
        self::assertSame([false, false], array_column($againTeams, 'created'));
        self::assertSame([false, false, false], array_column(array_map(self::map(...), self::list($againTeams[0]['members'])), 'created'));
        self::assertSame(['Corner Crew' => 1, 'Puzzle Pals' => 3], self::teamSizes($roundId));
        self::assertSame(1, self::number(self::connection()->fetchOne("SELECT COUNT(*) FROM competition_participant WHERE competition_id = :c AND name = 'Robin Example'", ['c' => self::COMPETITION])));

        // The same body once more: nothing to do - the same teams and people, nobody created
        $third = self::callInternalApi($browser, 'POST', self::teamsUrl($roundId), $body);
        self::assertResponseStatusCodeSame(201, (string) json_encode($third));
        $thirdTeams = array_map(self::map(...), self::list($third['teams']));
        self::assertSame(array_column($againTeams, 'teamId'), array_column($thirdTeams, 'teamId'));
        $alex = self::map(self::list($thirdTeams[1]['members'])[0]);
        self::assertSame(['Alex Dummy', false], [$alex['name'], $alex['created']]);
        self::assertSame(self::map(self::list($againTeams[1]['members'])[0])['participantId'], $alex['participantId']);
        self::assertSame(['Corner Crew' => 1, 'Puzzle Pals' => 3], self::teamSizes($roundId));

        // An empty team stays a team (named = made in advance) and its result is recorded by its entry
        $empty = self::callInternalApi($browser, 'POST', self::teamsUrl($roundId), ['teams' => [['name' => 'Silent Solvers', 'members' => []]]]);
        self::assertResponseStatusCodeSame(201);
        $silentId = self::str(self::map(self::list($empty['teams'])[0])['teamId']);

        $results = self::callInternalApi($browser, 'PUT', '/internal-api/rounds/' . $roundId . '/results', ['results' => [
            ['entry' => 'team:' . $silentId, 'finished' => true, 'seconds' => 4321],
            ['entry' => 'team:' . $palsId, 'finished' => true, 'seconds' => 3999],
        ]]);
        self::assertResponseIsSuccessful((string) json_encode($results));
        $entries = [];
        foreach (self::list(self::map($results['round'])['entries']) as $entry) {
            $entry = self::map($entry);
            $entries[self::str($entry['entry'])] = $entry;
        }
        self::assertSame(['finished', 4321, []], [$entries['team:' . $silentId]['status'], $entries['team:' . $silentId]['seconds'], $entries['team:' . $silentId]['participantIds']]);
        self::assertSame(3999, $entries['team:' . $palsId]['seconds']);
        self::assertSame(4321, self::number(self::connection()->fetchOne('SELECT result_seconds FROM competition_team WHERE id = :id', ['id' => $silentId])));

        // A team that did not finish a round without a time limit: its pieces placed are recorded, ranked after the times
        $unfinished = self::callInternalApi($browser, 'PUT', '/internal-api/rounds/' . $roundId . '/results', ['results' => [
            ['entry' => 'team:' . $crewId, 'finished' => false, 'piecesPlaced' => 480],
        ]]);
        self::assertResponseIsSuccessful((string) json_encode($unfinished));
        $crewEntry = [];
        foreach (self::list(self::map($unfinished['round'])['entries']) as $entry) {
            $entry = self::map($entry);
            if ($entry['entry'] === 'team:' . $crewId) {
                $crewEntry = $entry;
            }
        }
        self::assertSame(['unfinished', 480, 3], [$crewEntry['status'] ?? null, $crewEntry['piecesPlaced'] ?? null, $crewEntry['rank'] ?? null]);

        // Published, the round's public page ranks the team without named people too
        self::callInternalApi($browser, 'POST', '/internal-api/rounds/' . $roundId . '/publish-results');
        self::assertResponseIsSuccessful();
        $slug = self::str(self::connection()->fetchOne('SELECT slug FROM competition_round WHERE id = :id', ['id' => $roundId]));
        $page = $browser->request('GET', '/en/events/wjpc-2024/results/' . $slug);
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('Silent Solvers', $page->text());
        self::assertStringContainsString('Puzzle Pals', $page->text());
    }

    public function testRefusalsWriteNothing(): void
    {
        $browser = self::createClient();
        $pairs = self::createRound($browser, 'Pairs Backfill', 'duo');
        $solo = self::createRound($browser, 'Solo Backfill', 'solo');

        self::callInternalApi($browser, 'POST', self::teamsUrl($pairs), ['teams' => [
            ['name' => 'Two Of Us', 'members' => [['name' => 'Robin Example'], ['name' => 'Sam Sample']]],
        ]]);
        self::assertResponseStatusCodeSame(201);
        $participantsBefore = self::participantCount();

        $refused = static function (array $body, int $status, string $code, string $roundId) use ($browser): string {
            $answer = self::callInternalApi($browser, 'POST', self::teamsUrl($roundId), $body);
            self::assertResponseStatusCodeSame($status, (string) json_encode($answer));
            self::assertSame($code, $answer['code'] ?? null, (string) json_encode($answer));

            return self::str($answer['error']);
        };

        // A pair holds at most 2 people - the members it has count
        $refused(['teams' => [['name' => 'two of us', 'members' => [['name' => 'Kim Placeholder']]]]], 422, 'pair_too_big', $pairs);
        $refused(['teams' => [['name' => 'Crowd', 'members' => [['name' => 'A Person'], ['name' => 'B Person'], ['name' => 'C Person']]]]], 422, 'pair_too_big', $pairs);

        // Somebody in another pair is never moved - the message names them and both pairs
        $error = $refused(['teams' => [['name' => 'New Pair', 'members' => [['name' => 'Sam Sample']]]]], 422, 'in_another_team', $pairs);
        self::assertStringContainsString('Sam Sample is in "Two Of Us", not in "New Pair"', $error);
        // ... nor named for two pairs in one body
        $refused(['teams' => [
            ['name' => 'First Pair', 'members' => [['name' => 'Kim Placeholder']]],
            ['name' => 'Second Pair', 'members' => [['name' => 'Kim Placeholder']]],
        ]], 422, 'in_another_team', $pairs);

        $refused(['teams' => [['name' => 'Solo Team', 'members' => []]]], 422, 'not_a_team_round', $solo);

        self::assertSame(['Two Of Us' => 2], self::teamSizes($pairs));
        self::assertSame([], self::teamSizes($solo));
        self::assertSame($participantsBefore, self::participantCount());

        self::callInternalApi($browser, 'POST', self::teamsUrl(self::UNKNOWN_ROUND), ['teams' => [['name' => 'Lost']]]);
        self::assertResponseStatusCodeSame(404);

        $invalid = self::callInternalApi($browser, 'POST', self::teamsUrl($pairs), ['teams' => [['name' => ' ', 'members' => [['country' => 'cz']]], ['name' => 'X', 'size' => 2]]]);
        self::assertResponseStatusCodeSame(400);
        self::assertSame(['teams[0].name', 'teams[0].members[0].name', 'teams[1].size'], array_keys(self::map($invalid['errors'])));
    }

    private static function createRound(KernelBrowser $browser, string $name, string $category): string
    {
        $round = self::callInternalApi($browser, 'POST', '/internal-api/competitions/' . self::COMPETITION . '/rounds', [
            'name' => $name,
            'category' => $category,
            'startsAt' => '2025-06-01T10:00:00Z',
            'minutesLimit' => null,
        ]);
        self::assertResponseStatusCodeSame(201, (string) json_encode($round));

        return self::str($round['roundId']);
    }

    private static function teamsUrl(string $roundId): string
    {
        return '/internal-api/rounds/' . $roundId . '/teams';
    }

    /**
     * @return array<string, int> team name => members, by name
     */
    private static function teamSizes(string $roundId): array
    {
        /** @var array<string, int> $sizes */
        $sizes = self::connection()->fetchAllKeyValue(
            'SELECT ct.name, COUNT(cpr.id) FROM competition_team ct LEFT JOIN competition_participant_round cpr ON cpr.team_id = ct.id WHERE ct.round_id = :round GROUP BY ct.id, ct.name ORDER BY ct.name',
            ['round' => $roundId],
        );

        return $sizes;
    }

    private static function participantCount(): int
    {
        return self::number(self::connection()->fetchOne('SELECT COUNT(*) FROM competition_participant WHERE competition_id = :c', ['c' => self::COMPETITION]));
    }

    private static function number(mixed $value): int
    {
        self::assertIsNumeric($value);

        return (int) $value;
    }

    private static function connection(): Connection
    {
        return self::getContainer()->get(Connection::class);
    }

    /**
     * @return array<string, mixed>
     */
    private static function map(mixed $value): array
    {
        self::assertIsArray($value);

        /** @var array<string, mixed> $value */
        return $value;
    }

    private static function str(mixed $value): string
    {
        self::assertIsString($value);

        return $value;
    }

    /**
     * @return list<mixed>
     */
    private static function list(mixed $value): array
    {
        self::assertIsArray($value);

        return array_values($value);
    }
}
