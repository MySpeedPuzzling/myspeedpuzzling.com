<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller\InternalApi;

use Doctrine\DBAL\Connection;
use League\Flysystem\Filesystem;
use Monolog\Handler\TestHandler;
use Monolog\LogRecord;
use SpeedPuzzling\Web\Tests\DataFixtures\LeagueFixture;
use SpeedPuzzling\Web\Tests\QueryCountAssertions;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\File\UploadedFile;

/**
 * Leagues through the internal API (docs/features/internal-api.md "Leagues") - everything the organiser pages do, by
 * the league messages: settings and rules (J20 codes), divisions, sides, weeks, teams, links, overrides, roster import,
 * publish, the organiser view. Made-up names only.
 */
final class LeaguesInternalApiTest extends WebTestCase
{
    use InternalApiRequests;
    use QueryCountAssertions;

    private const string ROSTER_FIXTURES = __DIR__ . '/../../Services/ParticipantImport/Roster/fixtures/';

    protected function tearDown(): void
    {
        if (self::$booted) {
            self::getContainer()->get(Filesystem::class)->deleteDirectory('tmp-imports/league-' . LeagueFixture::LEAGUE_PAIRS);
        }

        parent::tearDown();
    }

    public function testNoTokenNoLeagueAndAnUnknownLeague(): void
    {
        $browser = self::createClient();

        self::callInternalApi($browser, 'GET', '/internal-api/leagues', token: null);
        self::assertResponseStatusCodeSame(401);
        self::callInternalApi($browser, 'POST', '/internal-api/leagues', ['name' => 'Nope', 'category' => 'duo'], token: 'wrong');
        self::assertResponseStatusCodeSame(401);

        self::callInternalApi($browser, 'GET', '/internal-api/leagues/018d0060-0000-0000-0000-000000009999');
        self::assertResponseStatusCodeSame(404);
        self::callInternalApi($browser, 'PATCH', '/internal-api/leagues/018d0060-0000-0000-0000-000000009999', ['name' => 'X']);
        self::assertResponseStatusCodeSame(404);
    }

    public function testListsLeaguesByHome(): void
    {
        $browser = self::createClient();

        $all = self::callInternalApi($browser, 'GET', '/internal-api/leagues');
        self::assertResponseIsSuccessful();
        $ids = array_column(self::list($all['leagues']), 'id');
        self::assertContains(LeagueFixture::LEAGUE_PAIRS, $ids);
        self::assertContains(LeagueFixture::LEAGUE_RIVERBEND, $ids, 'unpublished ones too - admin tooling');
        self::assertContains(LeagueFixture::LEAGUE_QUIET_PINES, $ids);

        $bySeries = self::callInternalApi($browser, 'GET', '/internal-api/leagues?series=' . LeagueFixture::SERIES_BROOKFIELD);
        self::assertSame([LeagueFixture::LEAGUE_PAIRS], array_column(self::list($bySeries['leagues']), 'id'));
    }

    public function testListsEveryRuleFamilyWithItsStrategiesAndTheirParams(): void
    {
        $browser = self::createClient();

        $answer = self::callInternalApi($browser, 'GET', '/internal-api/league-rules');
        self::assertResponseIsSuccessful();
        $families = array_column(self::list($answer['families']), null, 'family');

        // `overall` (moving-divisions.md Part 3) and `everybody` (side-tables.md) joined the single families
        self::assertSame(['scoring', 'count', 'missedWeek', 'sides', 'overall', 'everybody', 'tieBreaks', 'awards'], array_keys($families));
        self::assertSame('none', self::at($families, 'everybody.default.key'));
        self::assertSame('none', self::at($families, 'overall.default.key'));
        self::assertTrue($families['tieBreaks']['list']);
        self::assertFalse($families['scoring']['list']);
        // The defaults are what a new league starts with; params always an object
        self::assertSame('total_time', self::at($families, 'scoring.default.key'));
        self::assertIsList($families['tieBreaks']['default']);
        self::assertStringContainsString('"default":{"key":"total_time","params":{}}', (string) $browser->getResponse()->getContent());
        $scoring = array_column(self::list($families['scoring']['strategies']), null, 'key');
        self::assertArrayHasKey('points_table', $scoring);
        $table = array_column(self::list($scoring['points_table']['params']), null, 'name')['table'];
        self::assertSame('int_list', $table['type']);
        self::assertTrue($table['nonIncreasing']);
        self::assertIsString($scoring['points_table']['name']);
        self::assertStringNotContainsString('league_', $scoring['points_table']['name'], 'translated');
        $bestN = array_column(self::list(array_column(self::list($families['count']['strategies']), null, 'key')['best_n']['params']), null, 'name');
        self::assertSame(['at_end', 'every_week'], $bestN['dropTiming']['choices']);
    }

    public function testRulesAreValidatedThroughTheRegistries(): void
    {
        $browser = self::createClient();
        $create = static fn (array $rules): array => self::callInternalApi($browser, 'POST', '/internal-api/leagues', [
            'name' => 'Lantern Rules League',
            'category' => 'duo',
            'seriesId' => LeagueFixture::SERIES_BROOKFIELD,
            'rules' => $rules,
        ]);

        $answer = $create(['scoring' => ['key' => 'fastest_fingers', 'params' => []]]);
        self::assertResponseStatusCodeSame(422);
        self::assertSame('unknown_rule', $answer['code']);
        self::assertSame('scoring', $answer['family']);
        self::assertSame('fastest_fingers', $answer['key']);

        $answer = $create(['tieBreaks' => [['key' => 'best_week', 'params' => []], ['key' => 'coin_toss', 'params' => []]]]);
        self::assertResponseStatusCodeSame(422);
        self::assertSame('unknown_rule', $answer['code']);
        self::assertSame('coin_toss', $answer['key']);

        $answer = $create(['count' => ['key' => 'best_n', 'params' => ['n' => 4, 'bonus' => 2]]]);
        self::assertResponseStatusCodeSame(422);
        self::assertSame('unknown_rule_param', $answer['code']);
        self::assertSame('bonus', $answer['param']);

        $answer = $create(['luck' => true]);
        self::assertResponseStatusCodeSame(422);
        self::assertSame('unknown_rule_field', $answer['code']);

        $answer = $create(['count' => ['key' => 'best_n', 'params' => ['n' => -3]]]);
        self::assertResponseStatusCodeSame(422);
        self::assertSame('invalid_rule', $answer['code']);

        $answer = $create(['scoring' => ['key' => 'points_table', 'params' => ['table' => [10, 12]]]]);
        self::assertResponseStatusCodeSame(422);
        self::assertSame('invalid_rule', $answer['code']);

        // Nothing was created
        $list = self::callInternalApi($browser, 'GET', '/internal-api/leagues');
        self::assertNotContains('Lantern Rules League', array_column(self::list($list['leagues']), 'name'));
    }

    /**
     * A winter league set up from nothing, as the orchestrator will on production: league → divisions → sides →
     * rounds into weeks → teams → links → publish → the organiser view.
     */
    public function testAWinterLeagueIsSetUpEndToEnd(): void
    {
        $browser = self::createClient();
        $browser->disableReboot();
        $logs = $this->captureLogs();

        $league = self::callInternalApi($browser, 'POST', '/internal-api/leagues', [
            'name' => 'Lantern Winter Pairs League',
            'category' => 'duo',
            'seriesId' => LeagueFixture::SERIES_BROOKFIELD,
            'description' => 'Monday nights, best 3 of 5.',
            'rules' => ['count' => ['key' => 'best_n', 'params' => ['n' => 3]]],
        ]);
        self::assertResponseStatusCodeSame(201);
        $leagueId = $league['id'];
        self::assertIsString($leagueId);
        self::assertFalse($league['published']);
        self::assertSame('series', self::at($league, 'home.kind'));
        self::assertSame(3, self::at($league, 'rules.count.params.n'));
        $base = '/internal-api/leagues/' . $leagueId;

        // The same slug again
        $taken = self::callInternalApi($browser, 'POST', '/internal-api/leagues', ['name' => 'Again', 'category' => 'duo', 'seriesId' => LeagueFixture::SERIES_BROOKFIELD, 'slug' => $league['slug']]);
        self::assertResponseStatusCodeSame(409);
        self::assertSame('slug_taken', $taken['code']);

        // PATCH keeps what it is not sent, and a rule family left out of `rules`
        $patched = self::callInternalApi($browser, 'PATCH', $base, ['rules' => ['scoring' => ['key' => 'points_table', 'params' => []]]]);
        self::assertResponseIsSuccessful();
        self::assertSame('points_table', self::at($patched, 'rules.scoring.key'));
        self::assertSame(3, self::at($patched, 'rules.count.params.n'));
        self::assertSame('Monday nights, best 3 of 5.', $patched['description']);

        $divisions = self::callInternalApi($browser, 'PUT', $base . '/divisions', ['divisions' => [['name' => '500 pieces'], ['name' => '300 pieces']]]);
        self::assertResponseIsSuccessful();
        $divisionIds = array_column(self::list($divisions['divisions']), 'id');
        self::assertCount(2, $divisionIds);

        $sides = self::callInternalApi($browser, 'PUT', $base . '/groups', ['groups' => [['name' => 'East'], ['name' => 'West']]]);
        self::assertResponseIsSuccessful();
        $sideIds = array_column(self::list($sides['groups']), 'id');

        $tooLong = self::callInternalApi($browser, 'PUT', $base . '/groups', ['groups' => [['name' => str_repeat('x', 300)]]]);
        self::assertSame(422, $browser->getResponse()->getStatusCode(), (string) json_encode($tooLong));
        self::assertSame('too_long', $tooLong['code']);

        // Rounds of week 1 and 2 at venue A, one per division
        $rounds = [];
        foreach ([1, 2] as $week) {
            $rounds[] = ['roundId' => LeagueFixture::round('a', 'competitive', $week), 'divisionId' => $divisionIds[0]];
            $rounds[] = ['roundId' => LeagueFixture::round('a', 'relaxed', $week), 'divisionId' => $divisionIds[1]];
        }
        // A night may say where it is played and which side plays there (one event holding several places)
        $rounds[0] += ['place' => 'Taproom Front', 'sideId' => $sideIds[0]];
        $weeks = self::callInternalApi($browser, 'POST', $base . '/rounds', ['rounds' => $rounds]);
        self::assertResponseIsSuccessful();
        self::assertCount(2, self::list($weeks['weeks']));

        $unknownRound = self::callInternalApi($browser, 'POST', $base . '/rounds', ['rounds' => [['roundId' => '018d0060-0000-0000-0000-000000009998']]]);
        self::assertResponseStatusCodeSame(422);
        self::assertSame('round_unknown', $unknownRound['code']);

        // Weeks are replaced whole against their version
        $current = self::callInternalApi($browser, 'GET', $base . '/weeks');
        $named = self::list($current['weeks']);
        $named[0]['name'] = 'Opening night';
        $stale = self::callInternalApi($browser, 'PUT', $base . '/weeks', ['weeks' => $named, 'expectedVersion' => 'stale']);
        self::assertResponseStatusCodeSame(409);
        self::assertSame('weeks_changed', $stale['code']);
        self::assertSame($current['weeksVersion'], $stale['currentVersion']);
        $renamed = self::callInternalApi($browser, 'PUT', $base . '/weeks', ['weeks' => $named, 'expectedVersion' => $current['weeksVersion']]);
        self::assertResponseIsSuccessful();
        self::assertSame('Opening night', self::at($renamed, 'weeks.0.name'));
        self::assertSame([['Taproom Front', $sideIds[0]]], self::placedNights($renamed));

        // A client that does not know place / sideId leaves them as they are; null clears
        $withoutPlaces = [];

        foreach (self::list($renamed['weeks']) as $week) {
            $week['rounds'] = array_map(static fn (array $round): array => array_diff_key($round, ['place' => true, 'sideId' => true]), self::list($week['rounds']));
            $withoutPlaces[] = $week;
        }

        $kept = self::callInternalApi($browser, 'PUT', $base . '/weeks', ['weeks' => $withoutPlaces, 'expectedVersion' => $renamed['weeksVersion']]);
        self::assertResponseIsSuccessful();
        self::assertSame([['Taproom Front', $sideIds[0]]], self::placedNights($kept));

        // Refused, nothing changed: a place with `|` or a line break, a side of another league (422), over 80 characters (400, the input's shape)
        $refusedNight = static function (string $key, string $value, int $status, string $code) use ($browser, $base, $withoutPlaces, $kept): void {
            $bad = $withoutPlaces;
            $rounds = self::list($bad[0]['rounds']);
            $rounds[0][$key] = $value;
            $bad[0]['rounds'] = $rounds;
            $refused = self::callInternalApi($browser, 'PUT', $base . '/weeks', ['weeks' => $bad, 'expectedVersion' => $kept['weeksVersion']]);
            self::assertSame($status, $browser->getResponse()->getStatusCode(), (string) json_encode($refused));

            if ($code !== '') {
                self::assertSame([$code, $key], [$refused['code'] ?? null, $refused['field'] ?? null]);
            }
        };
        $refusedNight('place', "Taproom\nFront", 422, 'invalid_characters');
        $refusedNight('place', 'Taproom|Front', 422, 'invalid_characters');
        $refusedNight('place', str_repeat('t', 81), 400, '');
        $refusedNight('sideId', LeagueFixture::LEAGUE_GROUP_NORTH, 422, 'unknown');

        self::assertSame([['Taproom Front', $sideIds[0]]], self::placedNights(self::callInternalApi($browser, 'GET', $base . '/weeks')));

        // Teams by ticket - idempotent
        $upsert = ['entrants' => [
            ['tickets' => [LeagueFixture::TICKET_CORNER_CREW], 'name' => 'Corner Crew', 'divisionId' => $divisionIds[0], 'groupId' => $sideIds[0]],
            ['tickets' => [LeagueFixture::TICKET_SKY_PIECES], 'name' => 'Sky Pieces', 'divisionId' => $divisionIds[0], 'groupId' => $sideIds[1]],
        ]];
        $upserted = self::callInternalApi($browser, 'PUT', $base . '/entrants', $upsert);
        self::assertResponseIsSuccessful();
        self::assertSame(2, $upserted['created']);
        $again = self::callInternalApi($browser, 'PUT', $base . '/entrants', $upsert);
        self::assertSame(0, $again['created']);
        $teams = array_column(self::list($again['entrants']), null, 'name');
        self::assertCount(2, $teams);
        $cornerId = $teams['Corner Crew']['id'];
        self::assertIsString($cornerId);

        $noDivision = self::callInternalApi($browser, 'POST', $base . '/entrants', ['name' => 'Puzzle Pals']);
        self::assertResponseStatusCodeSame(422);
        self::assertSame('division_required', $noDivision['code']);

        $added = self::callInternalApi($browser, 'POST', $base . '/entrants', ['name' => 'Puzzle Pals', 'divisionId' => $divisionIds[1], 'tickets' => ['W-1']]);
        self::assertResponseStatusCodeSame(201);
        $palsId = $added['id'];
        self::assertIsString($palsId);
        self::assertSame(['w-1'], array_map(strtolower(...), self::strings($added['tickets'])));

        $ticketTaken = self::callInternalApi($browser, 'POST', $base . '/entrants', ['name' => 'Copy Cats', 'divisionId' => $divisionIds[1], 'tickets' => ['W-1']]);
        self::assertResponseStatusCodeSame(409);
        self::assertSame('ticket_taken', $ticketTaken['code']);

        $edited = self::callInternalApi($browser, 'PATCH', $base . '/entrants/' . $palsId, ['name' => 'Puzzle Pals Two']);
        self::assertResponseIsSuccessful();
        self::assertSame('Puzzle Pals Two', $edited['name']);
        self::assertSame($divisionIds[1], $edited['divisionId'], 'kept');

        // Removed with a ticket = kept as removed, restored; then merged into Corner Crew
        $removed = self::callInternalApi($browser, 'DELETE', $base . '/entrants/' . $palsId);
        self::assertTrue($removed['removed']);
        $restored = self::callInternalApi($browser, 'POST', $base . '/entrants/' . $palsId . '/restore');
        self::assertFalse($restored['removed']);
        self::callInternalApi($browser, 'PATCH', $base . '/entrants/' . $palsId, ['divisionId' => $divisionIds[0]]);
        $merged = self::callInternalApi($browser, 'POST', $base . '/entrants/merge', ['fromEntrantId' => $palsId, 'intoEntrantId' => $cornerId]);
        self::assertResponseIsSuccessful();
        self::assertSame('Corner Crew', $merged['name']);
        self::assertContains('w-1', array_map(strtolower(...), self::strings($merged['tickets'])));

        // A participant link
        $links = self::callInternalApi($browser, 'POST', $base . '/links', ['participantId' => LeagueFixture::PARTICIPANT_A_SKY_2, 'entrantId' => $cornerId, 'substitute' => true]);
        self::assertResponseIsSuccessful();
        self::assertSame([LeagueFixture::PARTICIPANT_A_SKY_2], array_column(self::list($links['links']), 'participantId'));
        self::assertSame('api', self::at($links, 'links.0.via'));

        $published = self::callInternalApi($browser, 'POST', $base . '/publish');
        self::assertTrue($published['published']);

        $view = self::callInternalApi($browser, 'GET', $base . '/standings');
        self::assertResponseIsSuccessful();
        self::assertSame('Lantern Winter Pairs League', self::at($view, 'league.name'));
        self::assertCount(2, self::list($view['tables']));
        self::assertSame('points', self::at($view, 'tables.0.format'));
        self::assertNotEmpty(self::list($view['teams']));

        $unpublished = self::callInternalApi($browser, 'POST', $base . '/unpublish');
        self::assertFalse($unpublished['published']);

        self::callInternalApi($browser, 'DELETE', $base);
        self::assertResponseStatusCodeSame(204);
        self::callInternalApi($browser, 'GET', $base);
        self::assertResponseStatusCodeSame(404);

        // Every write is in the audit log, the create with its id
        $writes = array_filter($logs->getRecords(), static fn (LogRecord $record): bool => str_starts_with($record->message, 'Internal API write')
            && is_string($record->context['path'] ?? null) && str_contains($record->context['path'], '/internal-api/leagues'));
        self::assertGreaterThanOrEqual(20, count($writes));
        self::assertNotEmpty(array_filter($writes, static fn (LogRecord $record): bool => ($record->context['createdId'] ?? null) === $leagueId));
    }

    public function testTheOrganiserViewHasTicketsWarningsAndEntriesNotInTheLeague(): void
    {
        $browser = self::createClient();

        $view = self::callInternalApi($browser, 'GET', '/internal-api/leagues/' . LeagueFixture::LEAGUE_PAIRS . '/standings');
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('no-store', self::cacheControl($browser));
        self::assertStringContainsString('private', self::cacheControl($browser));

        $teams = array_column(self::list($view['teams']), null, 'id');
        self::assertSame([LeagueFixture::TICKET_CORNER_CREW], array_map(strtoupper(...), self::strings($teams[LeagueFixture::ENTRANT_CORNER_CREW]['tickets'])));
        self::assertTrue($teams[LeagueFixture::ENTRANT_PAPER_MOONS]['removed'] ?? true);
        self::assertContains('team:' . LeagueFixture::TEAM_A_WALK_IN_1, array_column(self::list($view['unlinked']), 'entry'));

        foreach (self::list($view['tables']) as $table) {
            foreach (self::list($table['rows']) as $row) {
                foreach (self::list($row['cells']) as $cell) {
                    if ($cell['value'] !== null) {
                        self::assertIsString($cell['valueText']);
                    }
                }
            }
        }
    }

    public function testEntriesBecomeTeamsAndOverridesAreSetAndCleared(): void
    {
        $browser = self::createClient();
        $base = '/internal-api/leagues/' . LeagueFixture::LEAGUE_PAIRS;

        $bad = self::callInternalApi($browser, 'POST', $base . '/entrants/from-entries', ['teams' => [['entry' => 'walk-in', 'name' => 'Walkers']]]);
        self::assertResponseStatusCodeSame(400);
        self::assertArrayHasKey('teams[0].entry', self::list([$bad['errors']])[0]);

        $created = self::callInternalApi($browser, 'POST', $base . '/entrants/from-entries', ['teams' => [[
            'entry' => 'team:' . LeagueFixture::TEAM_A_WALK_IN_1,
            'name' => 'The Walkers',
            'divisionId' => LeagueFixture::LEAGUE_DIVISION_RELAXED,
        ]]]);
        self::assertResponseStatusCodeSame(201);
        self::assertCount(1, self::list($created['entrantIds']));

        $entryLinks = self::callInternalApi($browser, 'PUT', $base . '/entry-links', ['entry' => 'team:' . LeagueFixture::TEAM_B_OWLS_KIM_4, 'entrantId' => null]);
        self::assertResponseIsSuccessful();
        $owls = array_values(array_filter(self::list($entryLinks['entryLinks']), static fn (array $link): bool => $link['entry'] === 'team:' . LeagueFixture::TEAM_B_OWLS_KIM_4));
        self::assertCount(1, $owls);
        self::assertTrue($owls[0]['notInLeague']);

        $missing = self::callInternalApi($browser, 'PUT', $base . '/entry-links', ['entry' => 'team:' . LeagueFixture::TEAM_B_OWLS_KIM_4]);
        self::assertResponseStatusCodeSame(400);
        self::assertArrayHasKey('entrantId', self::list([$missing['errors']])[0]);

        $cleared = self::callInternalApi($browser, 'DELETE', $base . '/entry-links', ['entry' => 'team:' . LeagueFixture::TEAM_B_OWLS_KIM_4]);
        self::assertResponseIsSuccessful();
        self::assertNotContains('team:' . LeagueFixture::TEAM_B_OWLS_KIM_4, array_column(self::list($cleared['entryLinks']), 'entry'));

        // "Not this team" ends in a refused link
        $unlinked = self::callInternalApi($browser, 'DELETE', $base . '/links', ['participantId' => LeagueFixture::PARTICIPANT_A_SUB_SAM, 'entrantId' => LeagueFixture::ENTRANT_SKY_PIECES]);
        self::assertResponseIsSuccessful();
        $sam = array_values(array_filter(self::list($unlinked['links']), static fn (array $link): bool => $link['participantId'] === LeagueFixture::PARTICIPANT_A_SUB_SAM && $link['entrantId'] === LeagueFixture::ENTRANT_SKY_PIECES));
        self::assertSame('refused', $sam[0]['kind']);

        $notInLeague = self::callInternalApi($browser, 'POST', $base . '/links', ['participantId' => LeagueFixture::PARTICIPANT_A_SUB_SAM, 'entrantId' => '018d0060-0000-0000-0000-000000009997']);
        self::assertSame(404, $browser->getResponse()->getStatusCode(), (string) json_encode($notInLeague));
    }

    public function testEveryListAHomeMoveAndTheConflictsOfALeagueInUse(): void
    {
        $browser = self::createClient();
        $base = '/internal-api/leagues/' . LeagueFixture::LEAGUE_PAIRS;

        foreach (['divisions' => 'divisions', 'groups' => 'groups', 'weeks' => 'weeks', 'entrants' => 'entrants', 'links' => 'links', 'entry-links' => 'entryLinks'] as $part => $key) {
            $answer = self::callInternalApi($browser, 'GET', $base . '/' . $part);
            self::assertResponseIsSuccessful();
            self::assertNotEmpty(self::list($answer[$key]), $part);
        }

        // The category is locked once the league has rounds
        $locked = self::callInternalApi($browser, 'PATCH', $base, ['category' => 'solo']);
        self::assertResponseStatusCodeSame(409);
        self::assertSame('category_locked', $locked['code']);

        // A division with teams and rounds cannot just go
        $divisions = [['id' => LeagueFixture::LEAGUE_DIVISION_COMPETITIVE, 'name' => 'Competitive']];
        $inUse = self::callInternalApi($browser, 'PUT', $base . '/divisions', ['divisions' => $divisions]);
        self::assertResponseStatusCodeSame(409);
        self::assertSame('divisions_in_use', $inUse['code']);
        self::assertSame(['Relaxed'], $inUse['divisionNames']);

        // The home: both or neither is refused; a move to a series
        $riverbend = '/internal-api/leagues/' . LeagueFixture::LEAGUE_RIVERBEND;
        $both = self::callInternalApi($browser, 'PUT', $riverbend . '/home', ['seriesId' => LeagueFixture::SERIES_BROOKFIELD, 'organizationId' => LeagueFixture::SERIES_BROOKFIELD]);
        self::assertResponseStatusCodeSame(422);
        self::assertSame('home_invalid', $both['code']);
        $moved = self::callInternalApi($browser, 'PUT', $riverbend . '/home', ['seriesId' => LeagueFixture::SERIES_BROOKFIELD]);
        self::assertResponseIsSuccessful();
        self::assertSame(['kind' => 'series', 'id' => LeagueFixture::SERIES_BROOKFIELD, 'name' => LeagueFixture::SERIES_BROOKFIELD_NAME], $moved['home']);
    }

    /**
     * Every refusal code the league endpoints document, through the API mapping (LeagueApiRefusal): status + code +
     * the field naming what was refused.
     */
    public function testEveryRefusalCodeIsAnsweredWithItsStatus(): void
    {
        $browser = self::createClient();
        $pairs = '/internal-api/leagues/' . LeagueFixture::LEAGUE_PAIRS;
        $riverbend = '/internal-api/leagues/' . LeagueFixture::LEAGUE_RIVERBEND;
        $refused = static function (int $status, string $code, array $answer) use ($browser): void {
            self::assertSame($status, $browser->getResponse()->getStatusCode(), (string) json_encode($answer));
            self::assertSame($code, $answer['code'] ?? null, (string) json_encode($answer));
        };

        // LeagueInputRefused reasons (422 + field)
        $answer = self::callInternalApi($browser, 'PUT', $pairs . '/entrants', ['entrants' => [['tickets' => ['   '], 'name' => 'Blank Ticket']]]);
        self::assertResponseStatusCodeSame(400);
        self::assertArrayHasKey('entrants[0].tickets', self::list([$answer['errors']])[0]);
        $refused(422, 'duplicate', self::callInternalApi($browser, 'PUT', $pairs . '/groups', ['groups' => [['name' => 'East'], ['name' => 'east']]]));
        $refused(422, 'too_many', self::callInternalApi($browser, 'PUT', $pairs . '/groups', ['groups' => array_map(static fn (int $i): array => ['name' => 'Side ' . $i], range(1, 13))]));
        $refused(422, 'unknown', self::callInternalApi($browser, 'PUT', $pairs . '/groups', ['groups' => [['id' => '018d0060-0000-0000-0000-000000009996', 'name' => 'Ghost']]]));
        $refused(422, 'invalid_slug', self::callInternalApi($browser, 'PATCH', $pairs, ['slug' => 'Not A Slug!']));
        // The handler's `empty` is never reached: a blank is the body check's 400 first
        self::callInternalApi($browser, 'PATCH', $pairs, ['name' => '   ']);
        self::assertResponseStatusCodeSame(400);
        $refused(422, 'division_not_allowed', self::callInternalApi($browser, 'POST', $riverbend . '/entrants', ['name' => 'Solo Star', 'divisionId' => LeagueFixture::LEAGUE_DIVISION_COMPETITIVE]));

        // Rounds (422 + roundId)
        $answer = self::callInternalApi($browser, 'POST', $pairs . '/rounds', ['rounds' => [['roundId' => LeagueFixture::round('a', 'competitive', 1), 'divisionId' => LeagueFixture::LEAGUE_DIVISION_COMPETITIVE]]]);
        $refused(422, 'round_duplicate', $answer);
        self::assertSame(LeagueFixture::round('a', 'competitive', 1), $answer['roundId']);
        $refused(422, 'round_category', self::callInternalApi($browser, 'POST', $riverbend . '/rounds', ['rounds' => [['roundId' => LeagueFixture::round('a', 'competitive', 1)]]]));

        // Links: a removed team (422), a participant of an event the league does not use (422), one person in two
        // teams of one division (409 + participantIds)
        $refused(422, 'team_removed', self::callInternalApi($browser, 'POST', $pairs . '/links', ['participantId' => LeagueFixture::PARTICIPANT_A_SUB_SAM, 'entrantId' => LeagueFixture::ENTRANT_PAPER_MOONS]));
        $solo = self::callInternalApi($browser, 'POST', $riverbend . '/entrants', ['name' => 'Solo Star']);
        self::assertResponseStatusCodeSame(201);
        $answer = self::callInternalApi($browser, 'POST', $riverbend . '/links', ['participantId' => LeagueFixture::PARTICIPANT_A_CORNER_1, 'entrantId' => $solo['id']]);
        $refused(422, 'not_in_league', $answer);
        // Sam is linked to Sky Pieces (Competitive) and Tea & Tiles (Relaxed): Tea & Tiles into Competitive
        $answer = self::callInternalApi($browser, 'PATCH', $pairs . '/entrants/' . LeagueFixture::ENTRANT_TEA_AND_TILES, ['divisionId' => LeagueFixture::LEAGUE_DIVISION_COMPETITIVE]);
        $refused(409, 'two_teams_in_division', $answer);
        self::assertSame([LeagueFixture::PARTICIPANT_A_SUB_SAM], $answer['participantIds']);

        // The first division of a league whose weeks hold rounds without one (409, nothing changed)
        $league = self::callInternalApi($browser, 'POST', '/internal-api/leagues', ['name' => 'Lantern Late Pairs', 'category' => 'duo', 'seriesId' => LeagueFixture::SERIES_BROOKFIELD]);
        self::assertResponseStatusCodeSame(201);
        self::assertIsString($league['id']);
        $late = '/internal-api/leagues/' . $league['id'];
        self::callInternalApi($browser, 'POST', $late . '/rounds', ['rounds' => [['roundId' => LeagueFixture::round('b', 'relaxed', 2)]]]);
        self::assertResponseIsSuccessful();
        $answer = self::callInternalApi($browser, 'PUT', $late . '/divisions', ['divisions' => [['name' => 'Open']]]);
        $refused(409, 'divisions_unmapped_rounds', $answer);
        self::assertSame(1, $answer['weekRoundCount']);
        self::callInternalApi($browser, 'PUT', $late . '/divisions', ['divisions' => [['name' => 'Open']], 'confirmClearing' => true]);
        self::assertResponseIsSuccessful();

        // Field errors of a list item are named by their place
        $answer = self::callInternalApi($browser, 'POST', $pairs . '/entrants/from-entries', ['teams' => [
            ['entry' => 'team:' . LeagueFixture::TEAM_A_WALK_IN_1, 'name' => 'Fine'],
            ['entry' => 'team:' . LeagueFixture::TEAM_A_WALK_IN_1],
        ]]);
        self::assertResponseStatusCodeSame(400);
        self::assertArrayHasKey('teams[1].name', self::list([$answer['errors']])[0]);
    }

    /**
     * The internal reads cost the same whatever the number of teams and links (no statement per row).
     */
    public function testTheReadsCostTheSameWhateverTheTeamsAndLinks(): void
    {
        $browser = self::createClient();
        $browser->disableReboot();
        $base = '/internal-api/leagues/' . LeagueFixture::LEAGUE_PAIRS;
        $reads = ['', '/entrants', '/links', '/entry-links', '/standings'];
        $count = function () use ($browser, $base, $reads): array {
            $counts = [];

            foreach ($reads as $read) {
                $this->startCountingQueries($browser);
                self::callInternalApi($browser, 'GET', $base . $read);
                self::assertResponseIsSuccessful();
                $counts[$read] = $this->queryCount($browser);
            }

            return $counts;
        };

        $before = $count();
        self::callInternalApi($browser, 'PUT', $base . '/entrants', ['entrants' => [
            ['tickets' => ['X-9001'], 'name' => 'Edge Hunters', 'divisionId' => LeagueFixture::LEAGUE_DIVISION_RELAXED],
            ['tickets' => ['X-9002'], 'name' => 'Sorted Pieces', 'divisionId' => LeagueFixture::LEAGUE_DIVISION_RELAXED],
        ]]);
        self::callInternalApi($browser, 'POST', $base . '/entrants/from-entries', ['teams' => [['entry' => 'team:' . LeagueFixture::TEAM_A_WALK_IN_1, 'name' => 'The Walkers', 'divisionId' => LeagueFixture::LEAGUE_DIVISION_RELAXED]]]);
        self::assertResponseStatusCodeSame(201);
        foreach ([LeagueFixture::PARTICIPANT_A_CORNER_2, LeagueFixture::PARTICIPANT_A_SKY_1, LeagueFixture::PARTICIPANT_B_BLUE_1] as $participant) {
            self::callInternalApi($browser, 'POST', $base . '/links', ['participantId' => $participant, 'entrantId' => LeagueFixture::ENTRANT_PIECE_KEEPERS, 'substitute' => true]);
            self::assertResponseIsSuccessful();
        }

        self::assertSame($before, $count(), 'More teams and links cost no statement more.');
        self::assertSame(['' => 6, '/entrants' => 3, '/links' => 2, '/entry-links' => 2, '/standings' => 3], $before);
    }

    public function testARosterIsUploadedPreviewedChosenAndImported(): void
    {
        $browser = self::createClient();
        $browser->disableReboot();
        $base = '/internal-api/leagues/' . LeagueFixture::LEAGUE_PAIRS . '/roster';
        // Mid-season: these late sign-ups join weeks 4 and 5, the nights still to come
        LeagueFixture::reopenWeeks(self::getContainer()->get(Connection::class), 4, 5);

        $browser->request('POST', $base, [], ['files' => [self::copy('tickets-export.csv'), self::copy('questionnaire.csv')]], ['HTTP_AUTHORIZATION' => 'Bearer ' . self::INTERNAL_API_TOKEN]);
        self::assertResponseStatusCodeSame(201);
        $preview = self::json($browser);
        $token = $preview['token'];
        self::assertIsString($token);
        $teams = self::list($preview['teams']);
        self::assertCount(7, $teams);
        self::assertStringNotContainsString('555-01', (string) $browser->getResponse()->getContent(), 'no phone');

        // Nothing chosen yet: no team can be imported
        $notApplicable = self::callInternalApi($browser, 'POST', $base . '/' . $token . '/confirm', ['fingerprint' => $preview['fingerprint']]);
        self::assertSame(422, $browser->getResponse()->getStatusCode(), (string) json_encode($notApplicable));
        self::assertSame('roster_not_applicable', $notApplicable['code']);
        self::assertFalse($preview['canBeImported']);

        // Every team: Competitive at venue A
        $choices = [];
        foreach ($teams as $team) {
            self::assertIsString($team['ticket']);
            $choices[$team['ticket']] = ['division' => LeagueFixture::LEAGUE_DIVISION_COMPETITIVE, 'event' => LeagueFixture::VENUE_A];
        }
        $unknown = self::callInternalApi($browser, 'PUT', $base . '/' . $token . '/choices', ['teams' => ['NOPE-1' => ['division' => LeagueFixture::LEAGUE_DIVISION_COMPETITIVE]]]);
        self::assertResponseStatusCodeSame(400);
        self::assertArrayHasKey('teams.NOPE-1', self::list([$unknown['errors']])[0]);

        $chosen = self::callInternalApi($browser, 'PUT', $base . '/' . $token . '/choices', ['teams' => $choices]);
        self::assertResponseIsSuccessful();
        self::assertSame(7, self::at($chosen, 'counts.new'));
        self::assertSame(4, self::list($chosen['teams'])[0]['joinsFromWeek'] ?? null);
        self::assertFalse(self::list($chosen['teams'])[0]['joinsNoNight'] ?? null);
        self::assertSame($chosen, self::callInternalApi($browser, 'GET', $base . '/' . $token));

        $stale = self::callInternalApi($browser, 'POST', $base . '/' . $token . '/confirm', ['fingerprint' => $preview['fingerprint']]);
        self::assertResponseStatusCodeSame(409);
        self::assertSame('roster_stale', $stale['code']);

        $imported = self::callInternalApi($browser, 'POST', $base . '/' . $token . '/confirm', ['fingerprint' => $chosen['fingerprint']]);
        self::assertResponseIsSuccessful();
        self::assertSame(7, $imported['created']);

        $database = self::getContainer()->get(Connection::class);
        self::assertSame(LeagueFixture::LEAGUE_DIVISION_COMPETITIVE, $database->fetchOne("SELECT e.division_id FROM league_entrant e INNER JOIN league_entrant_ticket t ON t.entrant_id = e.id WHERE t.league_id = ? AND t.external_id = '1004-2'", [LeagueFixture::LEAGUE_PAIRS]));

        // Used: gone
        $gone = self::callInternalApi($browser, 'GET', $base . '/' . $token);
        self::assertResponseStatusCodeSame(404);
        self::assertSame('roster_gone', $gone['code']);
    }

    public function testARosterNobodyRecognisesAndADiscardedOne(): void
    {
        $browser = self::createClient();
        $browser->disableReboot();
        $base = '/internal-api/leagues/' . LeagueFixture::LEAGUE_PAIRS . '/roster';
        $notes = (string) tempnam(sys_get_temp_dir(), 'roster-api-');
        file_put_contents($notes, "Name,Country\nAvery Example,CZ\n");

        $browser->request('POST', $base, [], ['files' => [new UploadedFile($notes, 'notes.csv', 'text/csv', null, true)]], ['HTTP_AUTHORIZATION' => 'Bearer ' . self::INTERNAL_API_TOKEN]);
        self::assertResponseStatusCodeSame(422);
        self::assertSame('roster_not_usable', self::json($browser)['code']);

        $browser->request('POST', $base, [], [], ['HTTP_AUTHORIZATION' => 'Bearer ' . self::INTERNAL_API_TOKEN]);
        self::assertResponseStatusCodeSame(400);

        // The page form's checks (ExcelImportFormData): an empty file, one over 5 MB, more than three files
        $empty = (string) tempnam(sys_get_temp_dir(), 'roster-api-');
        $big = (string) tempnam(sys_get_temp_dir(), 'roster-api-');
        file_put_contents($big, "Name,Country\n" . str_repeat("Avery Example,CZ\n", 400_000));
        foreach (
            [
            'empty' => [new UploadedFile($empty, 'empty.csv', 'text/csv', null, true)],
            'too big' => [new UploadedFile($big, 'big.csv', 'text/csv', null, true)],
            'four files' => [self::copy('tickets-export.csv'), self::copy('questionnaire.csv'), self::copy('tickets-export.csv'), self::copy('questionnaire.csv')],
            ] as $case => $files
        ) {
            $browser->request('POST', $base, [], ['files' => $files], ['HTTP_AUTHORIZATION' => 'Bearer ' . self::INTERNAL_API_TOKEN]);
            self::assertResponseStatusCodeSame(422, $case);
            $refusal = self::json($browser);
            self::assertSame('roster_not_usable', $refusal['code'], $case);
            self::assertNotSame([], self::strings($refusal['errors']), $case);
            self::assertDoesNotMatchRegularExpression('/^[a-z_]+(\.[a-z_]+)+$/', self::strings($refusal['errors'])[0], $case . ': a translated text, not a key');
        }

        $browser->request('POST', $base, [], ['files' => [self::copy('tickets-export.csv'), self::copy('questionnaire.csv')]], ['HTTP_AUTHORIZATION' => 'Bearer ' . self::INTERNAL_API_TOKEN]);
        $token = self::json($browser)['token'];
        self::assertIsString($token);
        self::callInternalApi($browser, 'DELETE', $base . '/' . $token);
        self::assertResponseStatusCodeSame(204);
        self::callInternalApi($browser, 'GET', $base . '/' . $token);
        self::assertResponseStatusCodeSame(404);
    }

    private static function copy(string $fixture): UploadedFile
    {
        $path = (string) tempnam(sys_get_temp_dir(), 'roster-api-');
        copy(self::ROSTER_FIXTURES . $fixture, $path);

        return new UploadedFile($path, $fixture, 'text/csv', null, true);
    }

    /**
     * @return array<string, mixed>
     */
    private static function json(KernelBrowser $browser): array
    {
        $decoded = json_decode((string) $browser->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($decoded);

        /** @var array<string, mixed> $decoded */
        return $decoded;
    }

    private static function cacheControl(KernelBrowser $browser): string
    {
        return (string) $browser->getResponse()->headers->get('Cache-Control');
    }

    /**
     * @param array<string, mixed> $answer
     *
     * @return list<array{mixed, mixed}>
     */
    private static function placedNights(array $answer): array
    {
        $placed = [];

        foreach (self::list($answer['weeks']) as $week) {
            foreach (self::list($week['rounds']) as $round) {
                if (($round['place'] ?? null) !== null) {
                    $placed[] = [$round['place'], $round['sideId'] ?? null];
                }
            }
        }

        return $placed;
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

    /**
     * @return list<string>
     */
    private static function strings(mixed $value): array
    {
        self::assertIsArray($value);
        $strings = array_values(array_filter($value, is_string(...)));
        self::assertCount(count($value), $strings);

        return $strings;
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

    private function captureLogs(): TestHandler
    {
        $handler = new TestHandler();
        self::getContainer()->get('monolog.logger.internal_api_audit')->pushHandler($handler);

        return $handler;
    }
}
