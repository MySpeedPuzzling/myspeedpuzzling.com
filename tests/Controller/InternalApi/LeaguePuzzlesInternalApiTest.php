<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller\InternalApi;

use SpeedPuzzling\Web\Tests\DataFixtures\LeagueFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleFixture;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * `GET|PUT /internal-api/leagues/{id}/puzzles` (league-division-puzzles, docs/features/internal-api.md "Leagues").
 */
final class LeaguePuzzlesInternalApiTest extends WebTestCase
{
    use InternalApiRequests;

    private const string URL = '/internal-api/leagues/' . LeagueFixture::LEAGUE_PAIRS . '/puzzles';

    public function testReadsAndSetsTheChoices(): void
    {
        $browser = self::createClient();

        self::callInternalApi($browser, 'GET', self::URL, token: null);
        self::assertResponseStatusCodeSame(401);
        self::callInternalApi($browser, 'GET', '/internal-api/leagues/018d0060-0000-0000-0000-000000009999/puzzles');
        self::assertResponseStatusCodeSame(404);

        $answer = self::callInternalApi($browser, 'GET', self::URL);
        self::assertResponseIsSuccessful();
        self::assertTrue($answer['showTopTimes']);
        self::assertSame([], $answer['choices']);
        self::assertSame([], $answer['notAssignedYet']);
        $divisions = self::divisions($answer);
        self::assertSame(['Competitive', 'Relaxed'], array_column($divisions, 'name'));
        self::assertSame(['night', 'night', 'night'], array_column($divisions[0]['puzzles'], 'source'));
        self::assertSame(PuzzleFixture::PUZZLE_6000, $divisions[0]['puzzles'][0]['puzzleId']);
        self::assertSame([], $divisions[1]['puzzles']);

        $answer = self::callInternalApi($browser, 'PUT', self::URL, [
            'choices' => [['divisionId' => LeagueFixture::LEAGUE_DIVISION_RELAXED, 'puzzleId' => PuzzleFixture::PUZZLE_6000, 'shown' => true]],
            'showTopTimes' => false,
        ]);
        self::assertResponseIsSuccessful();
        self::assertFalse($answer['showTopTimes']);
        self::assertSame([['divisionId' => LeagueFixture::LEAGUE_DIVISION_RELAXED, 'puzzleId' => PuzzleFixture::PUZZLE_6000, 'shown' => true]], $answer['choices']);
        self::assertSame([['puzzleId' => PuzzleFixture::PUZZLE_6000, 'source' => 'choice']], array_map(static fn (array $puzzle): array => ['puzzleId' => $puzzle['puzzleId'], 'source' => $puzzle['source']], self::divisions($answer)[1]['puzzles']));

        // Back to automatic; the flag stays when not given
        $answer = self::callInternalApi($browser, 'PUT', self::URL, ['choices' => [['divisionId' => LeagueFixture::LEAGUE_DIVISION_RELAXED, 'puzzleId' => PuzzleFixture::PUZZLE_6000, 'shown' => null]]]);
        self::assertResponseIsSuccessful();
        self::assertSame([], $answer['choices']);
        self::assertFalse($answer['showTopTimes']);
    }

    public function testRefusals(): void
    {
        $browser = self::createClient();

        $answer = self::callInternalApi($browser, 'PUT', self::URL, ['choices' => [['divisionId' => LeagueFixture::LEAGUE_DIVISION_RELAXED, 'puzzleId' => PuzzleFixture::PUZZLE_500_01, 'shown' => true]]]);
        self::assertResponseStatusCodeSame(422);
        self::assertSame(['unknown', 'choices[0].puzzleId'], [$answer['code'], $answer['field']]);

        // Malformed input is a 400 (InternalApiInput), nothing dispatched
        $answer = self::callInternalApi($browser, 'PUT', self::URL, ['choices' => [['divisionId' => LeagueFixture::LEAGUE_DIVISION_RELAXED, 'puzzleId' => PuzzleFixture::PUZZLE_6000, 'shown' => 'yes']]]);
        self::assertResponseStatusCodeSame(400);
        self::assertArrayHasKey('choices[0].shown', self::errors($answer));

        $answer = self::callInternalApi($browser, 'PUT', self::URL, ['choices' => [['puzzleId' => PuzzleFixture::PUZZLE_6000, 'shown' => true]]]);
        self::assertResponseStatusCodeSame(400);
        self::assertArrayHasKey('choices[0].divisionId', self::errors($answer));

        self::callInternalApi($browser, 'PUT', self::URL, ['showTopTimes' => false, 'surprise' => 1]);
        self::assertResponseStatusCodeSame(400);

        $answer = self::callInternalApi($browser, 'GET', self::URL);
        self::assertTrue($answer['showTopTimes'], 'nothing changed');
    }

    /**
     * @param array<string, mixed> $answer
     * @return array<mixed>
     */
    private static function errors(array $answer): array
    {
        self::assertIsArray($answer['errors'] ?? null, (string) json_encode($answer));

        return $answer['errors'];
    }

    /**
     * @param array<string, mixed> $answer
     * @return list<array{name: string, puzzles: list<array{puzzleId: string, source: string}>}>
     */
    private static function divisions(array $answer): array
    {
        self::assertIsArray($answer['divisions']);

        /** @var list<array{name: string, puzzles: list<array{puzzleId: string, source: string}>}> $divisions */
        $divisions = array_values($answer['divisions']);

        return $divisions;
    }
}
