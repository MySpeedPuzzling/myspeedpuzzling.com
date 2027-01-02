<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests;

use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use SpeedPuzzling\Web\Entity\CompetitionRound;
use SpeedPuzzling\Web\Tests\DataFixtures\CompetitionRoundFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\OAuth2ClientFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleFixture;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\UX\LiveComponent\Test\InteractsWithLiveComponents;

/**
 * An unfinished result's estimated finish time (docs/features/competitions-management/unfinished-results-plan.md
 * "Estimated finish time", UnfinishedFinishEstimate): shown beside its PPM wherever the PPM is shown, only while no later
 * total is known - with one, the real "finished in …" stays alone. 473/500 in 120 min = "≈ 02:02–02:06 estimated".
 */
final class UnfinishedFinishEstimateShownTest extends WebTestCase
{
    use InteractsWithLiveComponents;
    use UnfinishedResultSeeding;

    private const string PLAYER = PlayerFixture::PLAYER_WITH_STRIPE;
    private const string PUZZLE = PuzzleFixture::PUZZLE_500_05;
    private const string ESTIMATE = 'data-testid="unfinished-result-estimate"';
    private const string RANGE = '≈ 02:02–02:06 estimated';

    private KernelBrowser $browser;

    protected function setUp(): void
    {
        $this->browser = self::createClient();
    }

    public function testTheProfileListShowsTheEstimateBesideThePpm(): void
    {
        $this->seedUnfinishedResult(self::PLAYER, self::PUZZLE, 473, timeLimitSeconds: 7200);
        TestingLogin::asPlayer($this->browser, self::PLAYER);

        $html = $this->render('PlayerSolvedPuzzles', ['playerId' => self::PLAYER]);

        // Once in the table's look, once in the row on phones, there before the event's name (docs/features/result-row.md)
        self::assertSame(2, substr_count($html, self::ESTIMATE));
        self::assertSame(2, substr_count($html, self::RANGE));
        $onPhones = new Crawler($html)->filter('.ps-tags .result-row-before-event [' . self::ESTIMATE . ']');
        self::assertSame(self::RANGE, $onPhones->text());
        self::assertMatchesRegularExpression('/estimated\s*WJPC/', $onPhones->closest('.ps-tags')?->text() ?? '');
    }

    public function testALaterTotalIsShownInsteadOfAnEstimate(): void
    {
        $this->seedUnfinishedResult(self::PLAYER, self::PUZZLE, 473, finishedLaterSeconds: 7388, timeLimitSeconds: 7200);
        TestingLogin::asPlayer($this->browser, self::PLAYER);

        $html = $this->render('PlayerSolvedPuzzles', ['playerId' => self::PLAYER]);

        self::assertStringNotContainsString(self::ESTIMATE, $html);
        // Under the pieces in the table, on phones in the place of the estimate
        self::assertSame(2, substr_count($html, 'finished in 02:03:08'));
        self::assertSame('finished in 02:03:08', new Crawler($html)->filter('.ps-tags .result-row-phone[data-testid="finished-later"]')->text());
        // The PPM stays - it is measured within the limit either way
        self::assertStringContainsString('3.94', $html);
    }

    public function testWithoutAKnownLimitThereIsNoEstimate(): void
    {
        $this->seedUnfinishedResult(self::PLAYER, self::PUZZLE, 473);
        TestingLogin::asPlayer($this->browser, self::PLAYER);

        $html = $this->render('PlayerSolvedPuzzles', ['playerId' => self::PLAYER]);

        self::assertStringContainsString('473 / 500 pcs', strip_tags($html));
        self::assertStringNotContainsString(self::ESTIMATE, $html);
    }

    public function testTheResultDetailShowsTheEstimate(): void
    {
        $time = $this->seedUnfinishedResult(self::PLAYER, self::PUZZLE, 473, timeLimitSeconds: 7200);
        TestingLogin::asPlayer($this->browser, self::PLAYER);

        $this->browser->request('GET', '/en/result/' . $time->id->toString());

        self::assertResponseIsSuccessful();
        $content = (string) $this->browser->getResponse()->getContent();
        self::assertSame(1, substr_count($content, self::ESTIMATE));
        self::assertStringContainsString(self::RANGE, $content);
    }

    public function testTheResultDetailOfALaterFinishHasNoEstimate(): void
    {
        $time = $this->seedUnfinishedResult(self::PLAYER, self::PUZZLE, 473, finishedLaterSeconds: 7388, timeLimitSeconds: 7200);
        TestingLogin::asPlayer($this->browser, self::PLAYER);

        $this->browser->request('GET', '/en/result/' . $time->id->toString());

        self::assertResponseIsSuccessful();
        self::assertStringNotContainsString(self::ESTIMATE, (string) $this->browser->getResponse()->getContent());
    }

    public function testThePuzzlePageShowsTheEstimateUnderThePieces(): void
    {
        $this->seedUnfinishedResult(self::PLAYER, self::PUZZLE, 473, timeLimitSeconds: 7200);

        $component = $this->createLiveComponent('PuzzleTimes', [
            'puzzleId' => self::PUZZLE,
            'piecesCount' => 500,
            'category' => 'solo',
        ], $this->browser);
        $component->setRouteLocale('en');
        $html = $component->render()->toString();

        self::assertSame(1, substr_count($html, 'data-testid="unfinished-row"'));
        self::assertSame(1, substr_count($html, self::ESTIMATE));
        self::assertStringContainsString(self::RANGE, $html);
    }

    public function testTheRecapShowsTheEstimateInPlaceOfALaterTotal(): void
    {
        $time = $this->seedUnfinishedResult(self::PLAYER, self::PUZZLE, 473, timeLimitSeconds: 7200);
        TestingLogin::asPlayer($this->browser, self::PLAYER);

        $this->browser->request('GET', '/en/time-added/' . $time->id->toString());

        self::assertResponseIsSuccessful();
        $content = (string) $this->browser->getResponse()->getContent();
        self::assertStringContainsString('data-testid="recap-unfinished-estimate"', $content);
        self::assertStringContainsString('At this pace about 2:02–2:06 h', $content);
        // No PPM on the recap - it shows none for a finished time either
        self::assertStringNotContainsString('data-testid="unfinished-result-ppm"', $content);
    }

    public function testTheRoundPageShowsTheEstimateUnderThePpm(): void
    {
        // The WJPC qualification: 60 min, PUZZLE_500_01 - 450 pieces in it = 8 s/piece, 50 left → 01:02–01:06
        $round = self::getContainer()->get(EntityManagerInterface::class)->find(CompetitionRound::class, CompetitionRoundFixture::ROUND_WJPC_QUALIFICATION);
        self::assertNotNull($round);
        $this->seedUnfinishedResult(self::PLAYER, PuzzleFixture::PUZZLE_500_01, 450, round: $round, secondsSpent: 3600);
        self::getContainer()->get(Connection::class)->executeStatement(
            'UPDATE competition_round SET starts_at = ' . TestClock::SQL_NOW . " - INTERVAL '2 days' WHERE id = :id",
            ['id' => CompetitionRoundFixture::ROUND_WJPC_QUALIFICATION],
        );

        $this->browser->request('GET', '/en/events/wjpc-2024/results/qualification-round');

        self::assertResponseIsSuccessful();
        $content = (string) $this->browser->getResponse()->getContent();
        self::assertSame(1, substr_count($content, self::ESTIMATE));
        self::assertStringContainsString('≈ 01:02–01:06 estimated', $content);
    }

    public function testApiV1CarriesTheEstimateOnlyWithoutALaterTotal(): void
    {
        $open = $this->seedUnfinishedResult(PlayerFixture::PLAYER_REGULAR, self::PUZZLE, 473, timeLimitSeconds: 7200);
        $later = $this->seedUnfinishedResult(PlayerFixture::PLAYER_REGULAR, PuzzleFixture::PUZZLE_500_04, 473, finishedLaterSeconds: 7388, timeLimitSeconds: 7200);

        $token = OAuth2TestHelper::createAccessToken($this->browser, OAuth2ClientFixture::CONFIDENTIAL_CLIENT_ID, PlayerFixture::PLAYER_REGULAR, ['results:read']);
        OAuth2TestHelper::addBearerToken($this->browser, $token);
        $this->browser->request('GET', '/api/v1/me/results');

        self::assertResponseIsSuccessful();
        /** @var array{results: list<array<string, mixed>>} $response */
        $response = json_decode((string) $this->browser->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR);
        $byId = array_column($response['results'], null, 'time_id');

        self::assertSame(7320, $byId[$open->id->toString()]['estimated_finish_low_seconds']);
        self::assertSame(7560, $byId[$open->id->toString()]['estimated_finish_high_seconds']);
        self::assertNull($byId[$later->id->toString()]['estimated_finish_low_seconds']);
        self::assertNull($byId[$later->id->toString()]['estimated_finish_high_seconds']);

        $timed = array_values(array_filter(
            $response['results'],
            static fn (array $result): bool => !in_array($result['time_id'], [$open->id->toString(), $later->id->toString()], true),
        ))[0];
        self::assertArrayHasKey('estimated_finish_low_seconds', $timed);
        self::assertNull($timed['estimated_finish_low_seconds']);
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
}
