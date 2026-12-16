<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller\InternalApi;

use DateTimeImmutable;
use SpeedPuzzling\Web\Entity\Puzzle;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleFixture;
use SpeedPuzzling\Web\Tests\Services\Leagues\PuzzlePlan\PuzzlePlanSeason;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * `/internal-api/leagues/{id}/puzzle-plan` (docs/features/internal-api.md "Leagues"): the whole plan without a browser.
 */
final class LeaguePuzzlePlanInternalApiTest extends WebTestCase
{
    use InternalApiRequests;

    private const array PUZZLES = [PuzzleFixture::PUZZLE_500_01, PuzzleFixture::PUZZLE_500_02, PuzzleFixture::PUZZLE_500_03];

    public function testAPlanFromItsSetsToTheNights(): void
    {
        $browser = self::createClient();
        $season = self::season($browser);
        $url = '/internal-api/leagues/' . $season->leagueId . '/puzzle-plan';

        self::callInternalApi($browser, 'GET', $url, token: null);
        self::assertResponseStatusCodeSame(401);
        self::callInternalApi($browser, 'GET', '/internal-api/leagues/018d0060-0000-0000-0000-000000009999/puzzle-plan');
        self::assertResponseStatusCodeSame(404);

        $plan = self::callInternalApi($browser, 'GET', $url);
        self::assertResponseIsSuccessful();
        self::assertResponseHeaderSame('Cache-Control', 'no-store, private');
        self::assertFalse($plan['setsSaved']);
        self::assertSame(9, $plan['openPlaces']);

        $plan = self::callInternalApi($browser, 'PUT', $url . '/sets', ['entries' => array_map(static fn (string $id): array => ['puzzleId' => $id, 'copies' => 1], self::PUZZLES)]);
        self::assertResponseIsSuccessful();
        self::assertTrue($plan['setsSaved']);

        $plan = self::callInternalApi($browser, 'POST', $url . '/make', ['seed' => 7]);
        self::assertResponseIsSuccessful();
        self::assertSame(0, $plan['openPlaces']);
        self::assertSame([], $plan['issues']);
        // The puzzles are on the first night only
        self::assertSame([false, true, true], array_column(self::list($plan, 'nights'), 'lacksPuzzles'));
        self::assertSame([1, 1, 1], array_column(self::list($plan, 'nights')[0]['used'] ?? [], 'teams'));

        // The same puzzle twice: saved and told
        $place = self::list($plan, 'teams')[0]['places'];
        self::assertIsArray($place);
        $plan = self::callInternalApi($browser, 'PUT', $url . '/places', ['choices' => [
            ['entrantId' => $season->teams['Amber Owls'], 'roundId' => $season->rounds['Monday'][2], 'puzzleId' => $place[0]['puzzleId']],
        ]]);
        self::assertResponseIsSuccessful();
        self::assertContains('repeat', array_column(self::list($plan, 'issues'), 'kind'));
        self::assertTrue(self::list($plan, 'teams')[0]['places'][1]['byHand']);

        $plan = self::callInternalApi($browser, 'POST', $url . '/nights');
        self::assertResponseIsSuccessful();
        self::assertSame([false, false, false], array_column(self::list($plan, 'nights'), 'lacksPuzzles'));
    }

    public function testRefusals(): void
    {
        $browser = self::createClient();
        $season = self::season($browser);
        $url = '/internal-api/leagues/' . $season->leagueId . '/puzzle-plan';

        $answer = self::callInternalApi($browser, 'PUT', $url . '/sets', ['entries' => [['puzzleId' => PuzzleFixture::PUZZLE_6000, 'copies' => 3]]]);
        self::assertResponseStatusCodeSame(422);
        self::assertSame(['unknown', 'entries[0].puzzleId'], [$answer['code'], $answer['field']]);

        $answer = self::callInternalApi($browser, 'PUT', $url . '/sets', ['entries' => [['puzzleId' => PuzzleFixture::PUZZLE_500_01, 'copies' => 0]]]);
        self::assertResponseStatusCodeSame(422);
        self::assertSame('out_of_range', $answer['code']);

        self::callInternalApi($browser, 'PUT', $url . '/places', ['choices' => [['entrantId' => $season->teams['Amber Owls'], 'roundId' => $season->rounds['Monday'][1]]]]);
        self::assertResponseStatusCodeSame(400);
        self::callInternalApi($browser, 'POST', $url . '/make', ['mix' => true]);
        self::assertResponseStatusCodeSame(400);
    }

    public function testASecretPuzzleIsNamedByItsPlaceOnly(): void
    {
        $browser = self::createClient();
        $season = self::season($browser);
        $entityManager = self::getContainer()->get('doctrine.orm.entity_manager');
        $puzzle = $entityManager->find(Puzzle::class, PuzzleFixture::PUZZLE_500_02);
        self::assertNotNull($puzzle);
        $puzzle->hideUntil = new DateTimeImmutable('2030-01-01');
        $name = $puzzle->name;
        $entityManager->flush();

        $plan = self::callInternalApi($browser, 'GET', '/internal-api/leagues/' . $season->leagueId . '/puzzle-plan');
        self::assertResponseIsSuccessful();
        $content = (string) $browser->getResponse()->getContent();
        self::assertStringNotContainsString(PuzzleFixture::PUZZLE_500_02, $content);
        self::assertStringNotContainsString($name, $content);
        $puzzles = self::list($plan, 'sets')[0]['puzzles'];
        self::assertIsArray($puzzles);
        self::assertSame([false, true, false], array_column($puzzles, 'secret'));
    }

    private static function season(KernelBrowser $browser): PuzzlePlanSeason
    {
        return PuzzlePlanSeason::create(
            $browser->getContainer()->get('doctrine.orm.entity_manager'),
            PlayerFixture::PLAYER_WITH_STRIPE,
            new DateTimeImmutable('2026-10-20 00:00:00'),
            3,
            ['Monday' => ['teams' => ['Amber Owls', 'Birch Street', 'Cloudberry Crew']]],
            self::PUZZLES,
            onEveryNight: false,
        );
    }

    /**
     * @param array<string, mixed> $answer
     *
     * @return list<array<string, mixed>>
     */
    private static function list(array $answer, string $key): array
    {
        self::assertIsArray($answer[$key] ?? null);

        /** @var list<array<string, mixed>> */
        return $answer[$key];
    }
}
