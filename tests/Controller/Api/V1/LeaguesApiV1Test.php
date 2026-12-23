<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller\Api\V1;

use Doctrine\DBAL\Connection;
use SpeedPuzzling\Web\Tests\Controller\InternalApi\InternalApiRequests;
use SpeedPuzzling\Web\Tests\DataFixtures\LeagueFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\OAuth2ClientFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\OAuth2TestHelper;
use SpeedPuzzling\Web\Tests\OpenApiAssertions;
use SpeedPuzzling\Web\Tests\PatTestHelper;
use SpeedPuzzling\Web\Tests\QueryCountAssertions;
use SpeedPuzzling\Web\Tests\Services\Leagues\LeagueReaderPartsTest;
use SpeedPuzzling\Web\Tests\TestDouble\InMemoryApiUsageCounter;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\Response;

/**
 * GET /api/v1/leagues and /api/v1/leagues/{id} (docs/features/api/README.md "Leagues"): published leagues of publicly
 * visible homes only, the public view as a guest sees it - private profiles masked, no ids but the league's and its
 * home's, no tickets, no puzzles.
 */
final class LeaguesApiV1Test extends WebTestCase
{
    use InternalApiRequests;
    use OpenApiAssertions;
    use QueryCountAssertions;

    public function testListsPublishedLeaguesOfPublicHomesOnly(): void
    {
        $browser = self::createClient();
        $this->authenticatePat($browser);

        $leagues = $this->fetch($browser, '/api/v1/leagues');
        self::assertIsInt($leagues['count']);
        self::assertCount($leagues['count'], self::list($leagues['leagues']));
        $ids = array_column(self::list($leagues['leagues']), 'id');

        self::assertContains(LeagueFixture::LEAGUE_PAIRS, $ids);
        self::assertNotContains(LeagueFixture::LEAGUE_RIVERBEND, $ids, 'unpublished');
        self::assertNotContains(LeagueFixture::LEAGUE_QUIET_PINES, $ids, 'draft home');

        $pairs = array_column(self::list($leagues['leagues']), null, 'id')[LeagueFixture::LEAGUE_PAIRS];
        self::assertSame(LeagueFixture::LEAGUE_PAIRS_NAME, $pairs['name']);
        self::assertSame('duo', $pairs['category']);
        self::assertSame(['kind' => 'series', 'id' => LeagueFixture::SERIES_BROOKFIELD, 'name' => LeagueFixture::SERIES_BROOKFIELD_NAME, 'slug' => LeagueFixture::SERIES_BROOKFIELD_SLUG, 'organization_name' => null], $pairs['home']);

        $bySeries = $this->fetch($browser, '/api/v1/leagues?series=' . LeagueFixture::SERIES_BROOKFIELD);
        self::assertSame([LeagueFixture::LEAGUE_PAIRS], array_column(self::list($bySeries['leagues']), 'id'));
        $byOtherSeries = $this->fetch($browser, '/api/v1/leagues?organization=' . LeagueFixture::SERIES_BROOKFIELD);
        self::assertSame(0, $byOtherSeries['count']);

        $browser->request('GET', '/api/v1/leagues?series=nope');
        self::assertResponseStatusCodeSame(Response::HTTP_BAD_REQUEST);
    }

    public function testTheDetailIsThePublicView(): void
    {
        $browser = self::createClient();
        $this->authenticatePat($browser);

        $league = $this->fetch($browser, '/api/v1/leagues/' . LeagueFixture::LEAGUE_PAIRS);
        self::assertSame(LeagueFixture::LEAGUE_PAIRS, $league['id']);
        $keys = array_keys($league);
        sort($keys);
        self::assertSame(['awards', 'category', 'description', 'home', 'id', 'name', 'rules', 'side_tables', 'slug', 'tables', 'weeks'], $keys);

        // Rule params: the strategy's names in snake_case, always an object - `{}` without params
        $raw = (string) $browser->getResponse()->getContent();
        self::assertSame(substr_count($raw, '"params":'), substr_count($raw, '"params":{'), 'every params is a JSON object');
        self::assertStringContainsString('"params":{}', $raw, 'No canary: a strategy without params');
        self::assertSame(4, self::at($league, 'rules.count.params.n'));
        self::assertDoesNotMatchRegularExpression('/"params":\{[^}]*"[a-z0-9_]*[A-Z]/', $raw, 'a camelCase param key');
        self::assertCount(5, self::list($league['weeks']));

        $tables = array_column(self::list($league['tables']), null, 'division');
        self::assertSame([LeagueFixture::DIVISION_COMPETITIVE_NAME, LeagueFixture::DIVISION_RELAXED_NAME], array_keys($tables));
        $rows = array_column(self::list($tables[LeagueFixture::DIVISION_COMPETITIVE_NAME]['rows']), null, 'name');
        self::assertArrayHasKey('Corner Crew', $rows);
        self::assertArrayNotHasKey('Paper Moons', $rows, 'removed');
        self::assertSame(LeagueFixture::LEAGUE_GROUP_NORTH_NAME, $rows['Corner Crew']['side']);

        // Raw value + text in the table's format
        $format = $tables[LeagueFixture::DIVISION_COMPETITIVE_NAME]['format'];
        self::assertIsString($format);
        foreach (self::list($rows['Corner Crew']['cells']) as $cell) {
            self::assertSame($cell['value'] === null, $cell['value_text'] === null);
            self::assertArrayNotHasKey('puzzle_id', $cell);
            self::assertArrayNotHasKey('round_id', $cell);
        }

        // The private member of Tea & Tiles: her name, no profile
        $tea = array_column(self::list($tables[LeagueFixture::DIVISION_RELAXED_NAME]['rows']), null, 'name')['Tea & Tiles'];
        $ivy = array_column(self::list($tea['people']), null, 'name')['Ivy Brook'];
        self::assertNull($ivy['player_code']);

        // No foreign id, ticket or puzzle anywhere in the body
        $body = (string) $browser->getResponse()->getContent();
        foreach ([LeagueFixture::ENTRANT_CORNER_CREW, LeagueFixture::LEAGUE_DIVISION_COMPETITIVE, LeagueFixture::LEAGUE_GROUP_NORTH, LeagueFixture::VENUE_A, LeagueFixture::PARTICIPANT_A_CORNER_1, LeagueFixture::TICKET_CORNER_CREW, 'T-1001', 'player2', PlayerFixture::PLAYER_PRIVATE] as $secret) {
            self::assertStringNotContainsStringIgnoringCase($secret, $body);
        }
        self::assertStringNotContainsString('018d0060-0000-0000-0000-0000000001', $body, 'no round id');
    }

    /**
     * Like the rest of v1, the token's player is the viewer: PLAYER_REGULAR blocks Tea & Tiles' first member - the team
     * is ranked, then its row dropped, so the others keep their places; a client_credentials token has no viewer.
     */
    public function testTheTokenOwnersBlocksApply(): void
    {
        $browser = self::createClient();
        $uri = '/api/v1/leagues/' . LeagueFixture::LEAGUE_PAIRS;
        $relaxed = static fn (array $league): array => array_column(self::list(array_column(self::list($league['tables']), null, 'division')[LeagueFixture::DIVISION_RELAXED_NAME]['rows']), 'rank', 'name');

        OAuth2TestHelper::addBearerToken($browser, OAuth2TestHelper::createAccessToken($browser, OAuth2ClientFixture::CONFIDENTIAL_CLIENT_ID, OAuth2ClientFixture::CONFIDENTIAL_CLIENT_ID));
        $everybody = $relaxed($this->fetch($browser, $uri));
        self::assertArrayHasKey('Tea & Tiles', $everybody, 'No canary');

        $browser->restart();
        $this->authenticatePat($browser, PlayerFixture::PLAYER_REGULAR);
        $forTheBlocker = $relaxed($this->fetch($browser, $uri));
        self::assertArrayNotHasKey('Tea & Tiles', $forTheBlocker);
        self::assertStringNotContainsString('Ivy Brook', (string) $browser->getResponse()->getContent());
        unset($everybody['Tea & Tiles']);
        self::assertSame($everybody, $forTheBlocker, 'the others keep their places');
    }

    /**
     * A league shown in parts (leagues/side-tables.md): the part asked for, one week of everybody - and the token owner's
     * blocks in each of them. A league without parts has none of the keys (testTheDetailIsThePublicView()).
     */
    public function testALeagueShownInParts(): void
    {
        $browser = self::createClient();
        LeagueReaderPartsTest::sidesByVenue(self::getContainer()->get(Connection::class));
        $uri = '/api/v1/leagues/' . LeagueFixture::LEAGUE_PAIRS;
        $this->authenticatePat($browser);

        $league = $this->fetch($browser, $uri);
        self::assertSame('everybody', $league['part']);
        self::assertSame(['everybody', 'north', 'south'], array_column(self::list($league['parts']), 'key'));
        self::assertArrayNotHasKey('round_ranking', $league);
        self::assertIsArray($league['rules']);
        self::assertSame('own', $league['rules']['side_tables'] ?? null);

        $ranking = $this->fetch($browser, $uri . '?table=everybody&round=1')['round_ranking'] ?? null;
        self::assertIsArray($ranking);
        self::assertSame([1, 'points'], [$ranking['week'], $ranking['format']]);
        $names = array_column(self::list($ranking['rows']), 'rank', 'name');
        self::assertCount(8, $names);
        self::assertArrayHasKey('Tea & Tiles', $names, 'No canary');
        self::assertCount(2, self::list($this->fetch($browser, $uri . '?table=north')['tables']));

        $browser->restart();
        $this->authenticatePat($browser, PlayerFixture::PLAYER_REGULAR);
        $forTheBlocker = $this->fetch($browser, $uri . '?table=everybody&round=1')['round_ranking'] ?? null;
        self::assertIsArray($forTheBlocker);
        unset($names['Tea & Tiles']);
        self::assertSame($names, array_column(self::list($forTheBlocker['rows']), 'rank', 'name'), 'the others keep their places');
        self::assertStringNotContainsString('Ivy Brook', (string) $browser->getResponse()->getContent());

        // The organiser's answer: the whole league without `?table=`, a part with it
        $standings = '/internal-api/leagues/' . LeagueFixture::LEAGUE_PAIRS . '/standings';
        $whole = self::callInternalApi($browser, 'GET', $standings);
        self::assertArrayHasKey('part', $whole);
        self::assertNull($whole['part']);
        self::assertSame(['everybody', 'north', 'south'], array_column(self::list($whole['parts'] ?? null), 'key'));
        self::assertSame('south', self::callInternalApi($browser, 'GET', $standings . '?table=south')['part'] ?? null);
    }

    public function testAnUnpublishedLeagueOrAHiddenHomeIsNotFound(): void
    {
        $browser = self::createClient();
        $this->authenticatePat($browser);

        foreach ([LeagueFixture::LEAGUE_RIVERBEND, LeagueFixture::LEAGUE_QUIET_PINES, '018d0060-0000-0000-0000-000000009999', 'not-an-id'] as $id) {
            $browser->request('GET', '/api/v1/leagues/' . $id);
            self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND, $id);
        }
    }

    public function testAnyTokenMayReadAndNoTokenMayNot(): void
    {
        $browser = self::createClient();

        $browser->request('GET', '/api/v1/leagues');
        self::assertResponseStatusCodeSame(Response::HTTP_UNAUTHORIZED);
        $browser->request('GET', '/api/v1/leagues/' . LeagueFixture::LEAGUE_PAIRS);
        self::assertResponseStatusCodeSame(Response::HTTP_UNAUTHORIZED);

        OAuth2TestHelper::addBearerToken($browser, OAuth2TestHelper::createAccessToken($browser, OAuth2ClientFixture::CONFIDENTIAL_CLIENT_ID, OAuth2ClientFixture::CONFIDENTIAL_CLIENT_ID));
        $browser->request('GET', '/api/v1/leagues');
        self::assertResponseIsSuccessful();
        $browser->request('GET', '/api/v1/leagues/' . LeagueFixture::LEAGUE_PAIRS);
        self::assertResponseIsSuccessful();
    }

    public function testUsageIsCountedByUriTemplate(): void
    {
        $browser = self::createClient();
        $browser->disableReboot();
        $this->authenticatePat($browser);

        $this->fetch($browser, '/api/v1/leagues');
        $this->fetch($browser, '/api/v1/leagues/' . LeagueFixture::LEAGUE_PAIRS);

        // Test-only service (config/services_test.php)
        $counter = $browser->getContainer()->get(InMemoryApiUsageCounter::class); // @phpstan-ignore symfonyContainer.serviceNotFound
        self::assertInstanceOf(InMemoryApiUsageCounter::class, $counter);
        $operations = array_map(static fn ($record): string => $record->operation, $counter->records());
        self::assertContains('GET /api/v1/leagues', $operations);
        self::assertContains('GET /api/v1/leagues/{id}', $operations);
    }

    public function testTheListIsOneStatement(): void
    {
        $browser = self::createClient();
        $this->authenticatePat($browser);

        $this->startCountingQueries($browser);
        $this->fetch($browser, '/api/v1/leagues');
        self::assertSame(2, $this->queryCount($browser), 'The PAT lookup and the list.');
    }

    public function testTheDetailCostsTheSameWhateverItsTeams(): void
    {
        $browser = self::createClient();
        $browser->disableReboot();
        $this->authenticatePat($browser);
        $uri = '/api/v1/leagues/' . LeagueFixture::LEAGUE_PAIRS;

        $this->startCountingQueries($browser);
        $before = $this->fetch($browser, $uri);
        $statements = $this->queryCount($browser);

        // Three more teams, one of them with people (the walk-in pair), through the internal API
        $internal = ['HTTP_AUTHORIZATION' => 'Bearer test-internal-api-token', 'CONTENT_TYPE' => 'application/json'];
        $browser->request('PUT', '/internal-api/leagues/' . LeagueFixture::LEAGUE_PAIRS . '/entrants', server: $internal, content: (string) json_encode(['entrants' => [
            ['tickets' => ['X-9001'], 'name' => 'Edge Hunters', 'divisionId' => LeagueFixture::LEAGUE_DIVISION_RELAXED],
            ['tickets' => ['X-9002'], 'name' => 'Sorted Pieces', 'divisionId' => LeagueFixture::LEAGUE_DIVISION_RELAXED],
        ]]));
        self::assertResponseIsSuccessful();
        $browser->request('POST', '/internal-api/leagues/' . LeagueFixture::LEAGUE_PAIRS . '/entrants/from-entries', server: $internal, content: (string) json_encode(['teams' => [
            ['entry' => 'team:' . LeagueFixture::TEAM_A_WALK_IN_1, 'name' => 'The Walkers', 'divisionId' => LeagueFixture::LEAGUE_DIVISION_RELAXED],
        ]]));
        self::assertResponseStatusCodeSame(201);

        $this->startCountingQueries($browser);
        $after = $this->fetch($browser, $uri);
        $rows = static fn (array $league): int => array_sum(array_map(static fn (array $table): int => count(self::list($table['rows'])), self::list($league['tables'])));
        self::assertSame($rows($before) + 3, $rows($after));
        self::assertSame($statements, $this->queryCount($browser), 'More teams and people cost no statement more.');
        self::assertSame(5, $statements, 'The PAT lookup, the token owner\'s blocks and allow list (ApiViewerRelations) and LeagueReader\'s fixed statements.');
    }

    public function testOpenApiDocumentsTheEndpoints(): void
    {
        $browser = self::createClient();

        $document = $this->openApiDocument($browser);

        /** @var array<string, array{get: array{tags: list<string>}}> $paths */
        $paths = $document['paths'];
        self::assertSame(['Competitions'], $paths['/api/v1/leagues']['get']['tags']);
        self::assertSame(['Competitions'], $paths['/api/v1/leagues/{id}']['get']['tags']);
        $this->assertOpenApiHasParameters($browser, '/api/v1/leagues', ['series', 'organization']);

        /** @var array{schemas: array<string, array{properties: array<string, mixed>}>} $components */
        $components = $document['components'];
        $schemas = $components['schemas'];
        self::assertSame(['leagues', 'count'], array_keys($schemas['LeagueList']['properties']));
        self::assertSame(['weeks', 'tables', 'side_tables', 'awards', 'id', 'name', 'slug', 'category', 'description', 'home', 'rules', 'overall'], array_values(array_diff(array_keys($schemas['LeagueDetail']['properties']), ['part', 'parts', 'round_ranking'])), 'overall (moving-divisions.md P3) added last');
        self::assertSame([], array_diff(['part', 'parts', 'round_ranking'], array_keys($schemas['LeagueDetail']['properties'])), 'the parts (side-tables.md)');
        $this->assertOpenApiHasParameters($browser, '/api/v1/leagues/{id}', ['table', 'round']);
    }

    private function authenticatePat(KernelBrowser $browser, string $player = PlayerFixture::PLAYER_WITH_STRIPE): void
    {
        // Blocks nobody of the league and is not on the private member's allow list
        PatTestHelper::addBearerToken($browser, PatTestHelper::createToken($browser, $player));
    }

    /**
     * @return array<string, mixed>
     */
    private function fetch(KernelBrowser $browser, string $uri): array
    {
        $browser->request('GET', $uri);
        self::assertResponseIsSuccessful();

        /** @var array<string, mixed> $response */
        $response = json_decode((string) $browser->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR);

        return $response;
    }

    private static function at(mixed $value, string $path): mixed
    {
        foreach (explode('.', $path) as $part) {
            self::assertIsArray($value, $path);
            self::assertArrayHasKey($part, $value, $path);
            $value = $value[$part];
        }

        return $value;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private static function list(mixed $value): array
    {
        self::assertIsArray($value);
        $list = array_values($value);

        /** @var list<array<string, mixed>> $list */
        return $list;
    }
}
