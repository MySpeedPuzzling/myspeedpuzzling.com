<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests;

use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use SpeedPuzzling\Web\Entity\CompetitionRound;
use SpeedPuzzling\Web\Query\GetEditionRounds;
use SpeedPuzzling\Web\Query\GetExportableSolvingTimes;
use SpeedPuzzling\Web\Query\GetPlayerSolvedPuzzles;
use SpeedPuzzling\Web\Query\GetRoundResults;
use SpeedPuzzling\Web\Services\PuzzlerDataExporter;
use SpeedPuzzling\Web\Services\ResultImageVersion;
use SpeedPuzzling\Web\Query\GetPlayerProfile;
use SpeedPuzzling\Web\Tests\DataFixtures\CompetitionFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\CompetitionRoundFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\OAuth2ClientFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleFixture;
use SpeedPuzzling\Web\Value\ExportFormat;
use SpeedPuzzling\Web\Value\RoundResultStatus;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\UX\LiveComponent\Test\InteractsWithLiveComponents;

/**
 * An unfinished result's PPM - pieces placed within the round's time limit (docs/features/competitions-management/
 * unfinished-results-plan.md "PPM from the time limit"): shown wherever a finished time shows its PPM (the result detail,
 * the profile list, the share card) and next to the pieces on the round page and the puzzle page; nothing without a
 * known limit; finished results unchanged. 473 pieces in 120 min = 3.94 PPM.
 */
final class UnfinishedResultsPpmTest extends WebTestCase
{
    use InteractsWithLiveComponents;
    use UnfinishedResultSeeding;

    private const string PLAYER = PlayerFixture::PLAYER_WITH_STRIPE;
    private const string PUZZLE = PuzzleFixture::PUZZLE_500_05;
    private const string PPM = 'data-testid="unfinished-result-ppm"';

    private KernelBrowser $browser;

    protected function setUp(): void
    {
        $this->browser = self::createClient();
    }

    public function testTheProfileListShowsThePpmWhereATimeShowsItsPpm(): void
    {
        $this->seedUnfinishedResult(self::PLAYER, self::PUZZLE, 473, finishedLaterSeconds: 7388, timeLimitSeconds: 7200);
        TestingLogin::asPlayer($this->browser, self::PLAYER);

        $html = $this->render('PlayerSolvedPuzzles', ['playerId' => self::PLAYER]);

        self::assertSame(1, substr_count($html, self::PPM));
        self::assertSame('3.94', new Crawler($html)->filter('[' . self::PPM . ']')->text());
        // The later total is still the one shown as "finished in", never as a PPM
        self::assertStringContainsString('finished in 02:03:08', $html);
    }

    public function testAPairsProfileRowShowsThePerPersonPpmToo(): void
    {
        $this->seedUnfinishedResult(PlayerFixture::PLAYER_REGULAR, self::PUZZLE, 473, puzzlers: [PlayerFixture::PLAYER_REGULAR, 'Guest Partner'], timeLimitSeconds: 7200);
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_REGULAR);

        $html = $this->render('PlayerSolvedPuzzles', ['playerId' => PlayerFixture::PLAYER_REGULAR, 'category' => 'duo']);

        $ppm = new Crawler($html)->filter('[' . self::PPM . ']');
        self::assertStringContainsString('3.94', $ppm->text());
        self::assertSame('2× 1.97', $ppm->filter('small')->text());
    }

    public function testWithoutAKnownLimitNoPpmIsShown(): void
    {
        $this->seedUnfinishedResult(self::PLAYER, self::PUZZLE, 473);
        TestingLogin::asPlayer($this->browser, self::PLAYER);

        $html = $this->render('PlayerSolvedPuzzles', ['playerId' => self::PLAYER]);

        self::assertStringContainsString('473 / 500 pcs', strip_tags($html));
        self::assertStringNotContainsString(self::PPM, $html);
    }

    public function testTheResultDetailShowsThePpm(): void
    {
        $time = $this->seedUnfinishedResult(self::PLAYER, self::PUZZLE, 473, timeLimitSeconds: 7200);
        TestingLogin::asPlayer($this->browser, self::PLAYER);

        $this->browser->request('GET', '/en/result/' . $time->id->toString());

        self::assertResponseIsSuccessful();
        $content = (string) $this->browser->getResponse()->getContent();
        self::assertSame(1, substr_count($content, self::PPM));
        self::assertStringContainsString('>3.94 PPM<', $content);
    }

    public function testThePuzzlePageShowsThePpmNextToThePieces(): void
    {
        $this->seedUnfinishedResult(self::PLAYER, self::PUZZLE, 473, timeLimitSeconds: 7200);

        $html = $this->renderPuzzleTimes();

        self::assertSame(1, substr_count($html, 'data-testid="unfinished-row"'));
        self::assertSame(1, substr_count($html, self::PPM));
        self::assertStringContainsString('>3.94 PPM<', $html);
    }

    public function testTheRoundPageShowsThePpmNextToThePieces(): void
    {
        // The WJPC qualification: 60 min, PUZZLE_500_01 - 450 pieces in it = 7.5 PPM
        $round = self::getContainer()->get(EntityManagerInterface::class)->find(CompetitionRound::class, CompetitionRoundFixture::ROUND_WJPC_QUALIFICATION);
        self::assertNotNull($round);
        $time = $this->seedUnfinishedResult(self::PLAYER, PuzzleFixture::PUZZLE_500_01, 450, round: $round, secondsSpent: 3600);
        self::assertSame(3600, $time->timeLimitSeconds);
        // The round has started - its results are listed
        self::getContainer()->get(Connection::class)->executeStatement(
            'UPDATE competition_round SET starts_at = ' . TestClock::SQL_NOW . " - INTERVAL '2 days' WHERE id = :id",
            ['id' => CompetitionRoundFixture::ROUND_WJPC_QUALIFICATION],
        );

        $this->browser->request('GET', '/en/events/wjpc-2024/results/qualification-round');

        self::assertResponseIsSuccessful();
        $content = (string) $this->browser->getResponse()->getContent();
        self::assertSame(1, substr_count($content, self::PPM));
        self::assertMatchesRegularExpression('/>7\.5 PPM</', $content);
        self::assertStringNotContainsString('is-not-narrow', $content, 'On a phone too');

        // The rounds of online events stay as they are until 28 February 2027 (docs/TODO.md)
        self::getContainer()->get(Connection::class)->executeStatement('UPDATE competition SET is_online = true WHERE slug = :slug', ['slug' => 'wjpc-2024']);
        $page = $this->browser->request('GET', '/en/events/wjpc-2024/results/qualification-round');
        self::assertCount(1, $page->filter('.times-fact.is-not-narrow > [data-testid="unfinished-result-ppm"]'));
    }

    /**
     * One kept-going result, every page that shows its PPM or estimate: the pace over the time solved, and tooltips that say
     * so (`kept_going` of _unfinished_result_ppm / _estimate) - never "within the time limit"
     */
    public function testAResultThatKeptGoingShowsItsPpmOverTheTimeItSolved(): void
    {
        // Kept going into the extra time to 75 min: 450 pieces in it = 6 PPM, never 7.5 over the 60 min limit
        $round = self::getContainer()->get(EntityManagerInterface::class)->find(CompetitionRound::class, CompetitionRoundFixture::ROUND_WJPC_QUALIFICATION);
        self::assertNotNull($round);
        $time = $this->seedUnfinishedResult(self::PLAYER, PuzzleFixture::PUZZLE_500_01, 450, round: $round, keptGoingSeconds: 4500);
        // The profile list shows the player's fixture time of PUZZLE_500_01 - its kept-going row is one of a puzzle never timed
        $this->seedUnfinishedResult(self::PLAYER, self::PUZZLE, 450, secondsSpent: 4500, timeLimitSeconds: 3600, keptGoingSeconds: 4500);
        self::getContainer()->get(Connection::class)->executeStatement(
            'UPDATE competition_round SET starts_at = ' . TestClock::SQL_NOW . " - INTERVAL '2 days' WHERE id = :id",
            ['id' => CompetitionRoundFixture::ROUND_WJPC_QUALIFICATION],
        );
        TestingLogin::asPlayer($this->browser, self::PLAYER);

        $this->browser->request('GET', '/en/events/wjpc-2024/results/qualification-round');
        self::assertResponseIsSuccessful();
        $roundPage = (string) $this->browser->getResponse()->getContent();
        self::assertSame(1, substr_count($roundPage, self::PPM));
        self::assertMatchesRegularExpression('/>6(\.0)? PPM</', $roundPage);
        self::assertDoesNotMatchRegularExpression('/>7\.5 PPM</', $roundPage);

        $this->browser->request('GET', '/en/result/' . $time->id->toString());
        self::assertResponseIsSuccessful();
        $detail = (string) $this->browser->getResponse()->getContent();

        $pages = [
            'round page' => [$roundPage, true],
            'result detail' => [$detail, true],
            'puzzle page' => [$this->renderPuzzleTimes(PuzzleFixture::PUZZLE_500_01), true],
            // The profile row's PPM is a bare number (as for a finished time) - only its estimate has a tooltip
            'profile list' => [$this->render('PlayerSolvedPuzzles', ['playerId' => self::PLAYER]), false],
        ];

        foreach ($pages as $page => [$html, $ppmTitled]) {
            if ($ppmTitled) {
                self::assertStringContainsString('title="Pieces per minute over the time solved, into the extra time after the limit"', $html, $page);
            }

            self::assertStringContainsString('title="Estimated finish time at the pace over the time solved, into the extra time after the limit', $html, $page);
            self::assertStringNotContainsString('Pieces per minute within the time limit', $html, $page);
            self::assertStringNotContainsString('Estimated finish time at the pace within the time limit', $html, $page);
        }
    }

    public function testRoundResultsCarryTheLimitOfTheUnfinishedRowOnly(): void
    {
        $round = self::getContainer()->get(EntityManagerInterface::class)->find(CompetitionRound::class, CompetitionRoundFixture::ROUND_WJPC_QUALIFICATION);
        self::assertNotNull($round);
        $time = $this->seedUnfinishedResult(self::PLAYER, PuzzleFixture::PUZZLE_500_01, 450, round: $round, secondsSpent: 3600);

        $detail = null;
        foreach (self::getContainer()->get(GetEditionRounds::class)->forCompetition(CompetitionFixture::COMPETITION_WJPC_2024) as $editionRound) {
            if ($editionRound->id === CompetitionRoundFixture::ROUND_WJPC_QUALIFICATION) {
                $detail = $editionRound;
            }
        }
        self::assertNotNull($detail);

        foreach (self::getContainer()->get(GetRoundResults::class)->forRound($detail, null)[PuzzleFixture::PUZZLE_500_01] ?? [] as $result) {
            if ($result->timeId === $time->id->toString()) {
                self::assertSame(RoundResultStatus::Unfinished, $result->status);
                self::assertSame(3600, $result->timeLimitSeconds);
            } else {
                self::assertNull($result->timeLimitSeconds);
            }
        }
    }

    public function testTheShareCardIsDrawnAgainOnceTheLimitIsKnown(): void
    {
        $time = $this->seedUnfinishedResult(self::PLAYER, self::PUZZLE, 473);
        $timeId = $time->id->toString();
        $solved = self::getContainer()->get(GetPlayerSolvedPuzzles::class);
        $profile = self::getContainer()->get(GetPlayerProfile::class)->byId(self::PLAYER);
        $version = self::getContainer()->get(ResultImageVersion::class);

        $withoutLimit = $solved->byTimeId($timeId);
        self::assertNull($withoutLimit->timeLimitSeconds);

        self::getContainer()->get(Connection::class)->executeStatement('UPDATE puzzle_solving_time SET time_limit_seconds = 7200 WHERE id = :id', ['id' => $timeId]);
        $withLimit = $solved->byTimeId($timeId);
        self::assertSame(7200, $withLimit->timeLimitSeconds);

        // The version hashes what the card shows - its PPM makes it another card
        self::assertNotSame($version->of($withoutLimit, $profile, null), $version->of($withLimit, $profile, null));
    }

    public function testApiV1AndTheExportCarryTheTimeLimit(): void
    {
        $time = $this->seedUnfinishedResult(PlayerFixture::PLAYER_REGULAR, self::PUZZLE, 473, finishedLaterSeconds: 7388, timeLimitSeconds: 7200);
        $timeId = $time->id->toString();

        $token = OAuth2TestHelper::createAccessToken($this->browser, OAuth2ClientFixture::CONFIDENTIAL_CLIENT_ID, PlayerFixture::PLAYER_REGULAR, ['results:read']);
        OAuth2TestHelper::addBearerToken($this->browser, $token);
        $this->browser->request('GET', '/api/v1/me/results');

        self::assertResponseIsSuccessful();
        /** @var array{results: list<array<string, mixed>>} $response */
        $response = json_decode((string) $this->browser->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR);
        $byId = array_column($response['results'], null, 'time_id');
        self::assertSame(7200, $byId[$timeId]['time_limit_seconds']);
        $timed = array_values(array_filter($response['results'], static fn (array $result): bool => $result['time_id'] !== $timeId))[0];
        self::assertArrayHasKey('time_limit_seconds', $timed);
        self::assertNull($timed['time_limit_seconds']);

        $times = self::getContainer()->get(GetExportableSolvingTimes::class)->byPlayerId(PlayerFixture::PLAYER_REGULAR);
        /** @var list<array<string, mixed>> $json */
        $json = json_decode(self::getContainer()->get(PuzzlerDataExporter::class)->export($times, ExportFormat::Json), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame(7200, array_column($json, null, 'result_id')[$timeId]['time_limit_seconds']);
    }

    /**
     * @param array<string, mixed> $props
     */
    private function render(string $component, array $props): string
    {
        $live = $this->createLiveComponent($component, $props, $this->browser);
        $live->setRouteLocale('en');

        return $live->render()->toString();
    }

    private function renderPuzzleTimes(string $puzzleId = self::PUZZLE): string
    {
        $component = $this->createLiveComponent('PuzzleTimes', [
            'puzzleId' => $puzzleId,
            'piecesCount' => 500,
            'category' => 'solo',
        ], $this->browser);
        $component->setRouteLocale('en');

        return $component->render()->toString();
    }
}
