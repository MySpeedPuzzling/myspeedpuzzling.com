<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller\Leagues;

use DateTimeImmutable;
use SpeedPuzzling\Web\Message\SetLeaguePlannedPuzzles;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleFixture;
use SpeedPuzzling\Web\Tests\QueryCountAssertions;
use SpeedPuzzling\Web\Tests\Services\Leagues\PuzzlePlan\PuzzlePlanSeason;
use SpeedPuzzling\Web\Tests\TestingLogin;
use SpeedPuzzling\Web\Value\League\LeaguePlannedPuzzleChoice;
use SpeedPuzzling\Web\Value\RoundEntryResult;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * The puzzle plan on the night (docs/features/leagues/puzzle-plan.md): the three places where results are entered get
 * the round puzzle planned for each entry - and nothing a guest can open tells anything of the plan. What the scripts do
 * with it: tests/participants-sheet-round/puzzles.mjs.
 */
final class PlannedPuzzlesInEntryTest extends WebTestCase
{
    use QueryCountAssertions;

    private const array PUZZLES = [PuzzleFixture::PUZZLE_500_01, PuzzleFixture::PUZZLE_500_02, PuzzleFixture::PUZZLE_500_03];

    private KernelBrowser $browser;

    protected function setUp(): void
    {
        $this->browser = self::createClient();
        $this->browser->disableReboot();
    }

    public function testTheEntryPagesKnowThePlannedPuzzleOfEachEntry(): void
    {
        $season = $this->season();
        $night = $season->rounds['Monday'][1];
        $owls = 'team:' . $season->entries['Amber Owls'][1];
        $slots = $this->roundPuzzles($night);
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_WITH_STRIPE);

        // Birch Street is not planned, so nothing is said of it
        $this->assertPlannedOnEveryEntryPage($season, $night, [$night => [$owls => $slots[self::PUZZLES[1]]]]);

        // The night nobody planned, and one where everybody solves all the puzzles, keep their shape
        self::assertArrayNotHasKey('plannedPuzzles', $this->json('/en/official-results/rounds/' . $season->rounds['Monday'][2]));
        self::getContainer()->get('doctrine.dbal.default_connection')->executeStatement("UPDATE competition_round SET puzzle_format = 'total', puzzles_to_solve = NULL WHERE id = :round", ['round' => $night]);
        self::assertArrayNotHasKey('plannedPuzzles', $this->json('/en/official-results/rounds/' . $night));
    }

    public function testOnAMakeUpNightTheyKnowThePuzzleTheTeamMissed(): void
    {
        $season = $this->season();
        $makeUp = $season->addNight('Monday', 10, [['week' => 1]], ['Amber Owls', 'Birch Street'], self::PUZZLES);
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_WITH_STRIPE);

        $regular = $season->rounds['Monday'][1];
        $this->assertPlannedOnEveryEntryPage($season, $makeUp, [
            $regular => ['team:' . $season->entries['Amber Owls'][1] => $this->roundPuzzles($regular)[self::PUZZLES[1]]],
            $makeUp => ['team:' . $season->entries['Amber Owls'][10] => $this->roundPuzzles($makeUp)[self::PUZZLES[1]]],
        ]);

        // Played after all: the regular night tells its plan as before, the make-up nothing
        $season->record('Amber Owls', 1, self::PUZZLES[0], RoundEntryResult::finished(3000));
        self::assertArrayNotHasKey('plannedPuzzles', $this->json('/en/official-results/rounds/' . $makeUp));
        self::assertArrayHasKey('plannedPuzzles', $this->json('/en/official-results/rounds/' . $regular));
    }

    /**
     * A round outside a league asks one statement about plans, as before make-up nights were planned.
     */
    public function testARoundOfNoLeagueCostsOneStatement(): void
    {
        $season = $this->season();
        $night = $season->addNight('Monday', 10, [], ['Amber Owls'], self::PUZZLES);
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_WITH_STRIPE);
        $this->startCountingQueries($this->browser);
        self::assertArrayNotHasKey('plannedPuzzles', $this->json('/en/official-results/rounds/' . $night));

        $sql = $this->executedSql($this->browser);
        self::assertCount(1, array_filter($sql, static fn (string $statement): bool => str_contains($statement, 'league_planned_puzzle')));
        self::assertSame([], array_filter($sql, static fn (string $statement): bool => str_contains($statement, 'league_entrant_link')));
    }

    public function testNothingPublicTellsThePlan(): void
    {
        $season = $this->season(onEveryNight: false);
        $season->record('Amber Owls', 1, self::PUZZLES[0], RoundEntryResult::finished(3000));
        $event = $season->events['Monday'];

        foreach (
            [
                '/en/leagues/lantern-street-puzzle-league',
                '/en/league-table/' . $season->leagueId,
                '/api/leagues/' . $season->leagueId,
                '/embed/league/' . $season->leagueId,
            ] as $url
        ) {
            $this->browser->request('GET', $url);
            $content = (string) $this->browser->getResponse()->getContent();
            self::assertResponseIsSuccessful($url);
            self::assertStringNotContainsStringIgnoringCase('planned', $content, $url);
            self::assertStringNotContainsStringIgnoringCase('puzzle-plan', $content, $url);
        }

        // Somebody else's round state: refused, so is the plan in it
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_REGULAR);
        $this->browser->request('GET', '/en/official-results/rounds/' . $season->rounds['Monday'][1], server: ['HTTP_ACCEPT' => 'application/json']);
        self::assertResponseStatusCodeSame(403);
        $this->browser->request('GET', '/en/participants-sheet-api/' . $event . '/state', server: ['HTTP_ACCEPT' => 'application/json']);
        self::assertResponseStatusCodeSame(403);
    }

    /**
     * The live entry's state and the results desk of the night, and the participants sheet with every night of the event.
     *
     * @param array<string, array<string, string>> $expected round id => entry ref => round puzzle id
     */
    private function assertPlannedOnEveryEntryPage(PuzzlePlanSeason $season, string $night, array $expected): void
    {
        self::assertSame($expected[$night], $this->json('/en/official-results/rounds/' . $night)['plannedPuzzles'] ?? null);

        $desk = $this->browser->request('GET', '/en/manage-round-results/' . $night);
        self::assertResponseIsSuccessful();
        $state = json_decode((string) $desk->filter('[data-results-desk-state-value]')->attr('data-results-desk-state-value'), true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($state);
        self::assertSame($expected[$night], $state['plannedPuzzles'] ?? null);

        $rounds = $this->json('/en/participants-sheet-api/' . $season->events['Monday'] . '/state')['rounds'] ?? null;
        self::assertIsArray($rounds);
        self::assertEquals($expected, array_filter(array_column($rounds, 'plannedPuzzles', 'id')));
    }

    private function season(bool $onEveryNight = true): PuzzlePlanSeason
    {
        $season = PuzzlePlanSeason::create(
            self::getContainer()->get('doctrine.orm.entity_manager'),
            PlayerFixture::PLAYER_WITH_STRIPE,
            new DateTimeImmutable('2026-10-14 00:00:00'),
            2,
            ['Monday' => ['teams' => ['Amber Owls', 'Birch Street']]],
            self::PUZZLES,
            $onEveryNight,
        );
        self::getContainer()->get(MessageBusInterface::class)->dispatch(new SetLeaguePlannedPuzzles($season->leagueId, [
            new LeaguePlannedPuzzleChoice($season->teams['Amber Owls'], $season->rounds['Monday'][1], self::PUZZLES[1]),
        ]));

        return $season;
    }

    /**
     * @return array<string, string> puzzle id => round puzzle id
     */
    private function roundPuzzles(string $roundId): array
    {
        /** @var array<string, string> $slots */
        $slots = self::getContainer()->get('doctrine.dbal.default_connection')->fetchAllKeyValue('SELECT puzzle_id, id FROM competition_round_puzzle WHERE round_id = :round', ['round' => $roundId]);

        return $slots;
    }

    /**
     * @return array<string, mixed>
     */
    private function json(string $url): array
    {
        $this->browser->request('GET', $url, server: ['HTTP_ACCEPT' => 'application/json']);
        self::assertResponseIsSuccessful($url);
        /** @var array<string, mixed> $answer */
        $answer = json_decode((string) $this->browser->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR);

        return $answer;
    }
}
