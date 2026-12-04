<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller\InternalApi;

use Monolog\Handler\TestHandler;
use Monolog\LogRecord;
use Ramsey\Uuid\Uuid;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * Standings through the internal API (docs/features/internal-api.md "Standings"): list, create, update, delete,
 * publish / unpublish - the standings form's messages and refusals. Sets up what a weekly league run as event
 * standings needs: 2 divisions × 5 weekly rounds and one published standing per division, best 4 of 5.
 */
final class StandingsInternalApiTest extends WebTestCase
{
    use InternalApiRequests;

    public function testAnEventWithTwoDivisionsOfFiveWeeklyRoundsGetsTwoPublishedStandings(): void
    {
        $browser = self::createClient();
        $browser->disableReboot();
        $logs = $this->captureLogs();

        $competition = self::callInternalApi($browser, 'POST', '/internal-api/competitions', [
            'name' => 'Holiday Puzzle League 2026',
            'location' => 'Brno',
            'locationCountryCode' => 'CZ',
            'dateFrom' => '2026-12-01',
            'dateTo' => '2027-01-05',
            'approve' => true,
        ]);
        self::assertResponseStatusCodeSame(201);
        $competitionId = $competition['competitionId'];
        self::assertIsString($competitionId);

        $rounds = [];
        foreach (range(1, 5) as $week) {
            $round = self::callInternalApi($browser, 'POST', '/internal-api/competitions/' . $competitionId . '/rounds', [
                'name' => 'Week ' . $week,
                'category' => 'duo',
                'startsAt' => sprintf('2026-12-%02dT19:00:00', $week * 5),
                'minutesLimit' => 90,
            ]);
            self::assertResponseStatusCodeSame(201);
            self::assertIsString($round['roundId']);
            $rounds[] = $round['roundId'];
        }

        $divisions = self::callInternalApi($browser, 'PUT', '/internal-api/competitions/' . $competitionId . '/divisions', ['divisions' => [
            ['name' => '500 pieces', 'roundIds' => $rounds],
            ['name' => '300 pieces', 'roundIds' => $rounds],
        ]]);
        self::assertResponseIsSuccessful();
        /** @var list<array{id: string}> $divisionList */
        $divisionList = $divisions['divisions'];

        $standingIds = [];
        foreach ($divisionList as $index => $division) {
            $standing = self::callInternalApi($browser, 'POST', '/internal-api/competitions/' . $competitionId . '/standings', [
                'name' => 'League - ' . ($index === 0 ? '500' : '300'),
                'category' => 'duo',
                'roundIds' => $rounds,
                'divisionId' => $division['id'],
                'rules' => ['countBest' => 4, 'dropTiming' => 'every_week'],
            ]);
            self::assertResponseStatusCodeSame(201);
            self::assertSame(4, self::at($standing, 'rules.countBest'));
            self::assertSame('every_week', self::at($standing, 'rules.dropTiming'));
            self::assertSame($division['id'], self::at($standing, 'division.id'));
            self::assertSame(array_map(strtolower(...), $rounds), $standing['roundIds']);
            self::assertFalse($standing['published']);
            self::assertIsString($standing['id']);
            $standingIds[] = $standing['id'];
        }

        foreach ($standingIds as $standingId) {
            $published = self::callInternalApi($browser, 'POST', '/internal-api/standings/' . $standingId . '/publish');
            self::assertResponseIsSuccessful();
            self::assertTrue($published['published']);
        }

        $list = self::callInternalApi($browser, 'GET', '/internal-api/competitions/' . $competitionId . '/standings');
        self::assertIsArray($list['standings']);
        self::assertCount(2, $list['standings']);

        // The public JSON: best 4 of 5, nothing published yet
        $browser->request('GET', '/api/competition-standings/' . $standingIds[0]);
        self::assertResponseIsSuccessful();
        $json = json_decode((string) $browser->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($json);
        self::assertSame(4, self::at($json, 'standing.rules.countBest'));
        self::assertSame('every_week', self::at($json, 'standing.rules.dropTiming'));
        self::assertSame(5, self::at($json, 'standing.roundsTotal'));
        self::assertSame(0, self::at($json, 'standing.roundsRequired'));
        self::assertTrue(self::at($json, 'standing.provisional'));
        self::assertSame('500 pieces', self::at($json, 'standing.division.name'));

        // Update keeps what is left out; null clears countBest
        $updated = self::callInternalApi($browser, 'PUT', '/internal-api/standings/' . $standingIds[1], ['name' => 'League - 300 pieces', 'rules' => ['countBest' => null]]);
        self::assertResponseIsSuccessful();
        self::assertSame('League - 300 pieces', $updated['name']);
        self::assertIsArray($updated['rules']);
        self::assertArrayNotHasKey('countBest', $updated['rules']);
        self::assertCount(5, (array) $updated['roundIds']);
        self::assertTrue($updated['published']);

        // An explicit null dropTiming = at_end, countBest stays
        $updated = self::callInternalApi($browser, 'PUT', '/internal-api/standings/' . $standingIds[0], ['rules' => ['dropTiming' => null]]);
        self::assertResponseIsSuccessful();
        self::assertSame(4, self::at($updated, 'rules.countBest'));
        self::assertSame('at_end', self::at($updated, 'rules.dropTiming'));

        $unpublished = self::callInternalApi($browser, 'POST', '/internal-api/standings/' . $standingIds[1] . '/unpublish');
        self::assertFalse($unpublished['published']);

        self::callInternalApi($browser, 'DELETE', '/internal-api/standings/' . $standingIds[1]);
        self::assertResponseStatusCodeSame(204);
        $list = self::callInternalApi($browser, 'GET', '/internal-api/competitions/' . $competitionId . '/standings');
        self::assertIsArray($list['standings']);
        self::assertCount(1, $list['standings']);

        // Every write is in the audit log
        $writes = array_filter($logs->getRecords(), static fn (LogRecord $record): bool => str_starts_with($record->message, 'Internal API write')
            && is_string($record->context['path'] ?? null) && str_contains($record->context['path'], 'standings'));
        self::assertGreaterThanOrEqual(6, count($writes));
        self::assertNotEmpty(array_filter($writes, static fn (LogRecord $record): bool => $record->context['createdId'] === $standingIds[0]));
    }

    public function testRefusalsAndUnknownIds(): void
    {
        $browser = self::createClient();
        $competition = self::callInternalApi($browser, 'POST', '/internal-api/competitions', [
            'name' => 'Refusal Open 2026',
            'location' => 'Brno',
            'locationCountryCode' => 'CZ',
            'dateFrom' => '2026-12-01',
            'dateTo' => '2026-12-01',
            'approve' => true,
        ]);
        self::assertIsString($competition['competitionId']);
        $base = '/internal-api/competitions/' . $competition['competitionId'] . '/standings';

        // Best N of a classification across the bracket: 422 with the handler's reason
        $stages = self::callInternalApi($browser, 'POST', $base, ['name' => 'Final', 'mode' => 'stages', 'rules' => ['countBest' => 3]]);
        self::assertResponseStatusCodeSame(422);
        self::assertSame('count_best_with_stages', $stages['code']);

        // A round of another event: 422
        $unknownRound = self::callInternalApi($browser, 'POST', $base, ['name' => 'Solo', 'roundIds' => [Uuid::uuid7()->toString()]]);
        self::assertResponseStatusCodeSame(422);
        self::assertSame('unknown_round', $unknownRound['code']);

        // Field errors: 400, every one listed
        $invalid = self::callInternalApi($browser, 'POST', $base, ['category' => 'quartet', 'rules' => ['countBest' => 0, 'dropTiming' => 'never', 'colour' => 'red'], 'other' => 1]);
        self::assertResponseStatusCodeSame(400);
        self::assertIsArray($invalid['errors']);
        self::assertArrayHasKey('category', $invalid['errors']);
        self::assertArrayHasKey('rules.countBest', $invalid['errors']);
        self::assertArrayHasKey('rules.colour', $invalid['errors']);
        self::assertArrayHasKey('rules.dropTiming', $invalid['errors']);
        self::assertArrayHasKey('other', $invalid['errors']);
        self::assertArrayHasKey('name', $invalid['errors']);

        $list = self::callInternalApi($browser, 'GET', $base);
        self::assertSame([], $list['standings']);

        foreach ([['GET', '/internal-api/competitions/' . Uuid::uuid7()->toString() . '/standings'], ['PUT', '/internal-api/standings/' . Uuid::uuid7()->toString()], ['DELETE', '/internal-api/standings/' . Uuid::uuid7()->toString()], ['POST', '/internal-api/standings/' . Uuid::uuid7()->toString() . '/publish']] as [$method, $uri]) {
            self::callInternalApi($browser, $method, $uri, $method === 'PUT' ? ['name' => 'x'] : null);
            self::assertResponseStatusCodeSame(404, $method . ' ' . $uri);
        }

        self::callInternalApi($browser, 'GET', $base, token: null);
        self::assertResponseStatusCodeSame(401);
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
