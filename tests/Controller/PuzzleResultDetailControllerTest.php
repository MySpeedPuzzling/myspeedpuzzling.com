<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller;

use Doctrine\DBAL\Connection;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Message\AddPuzzleSolvingTime;
use SpeedPuzzling\Web\Tests\ClonesSolvingTimes;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleSolvingTimeFixture;
use SpeedPuzzling\Web\Tests\OwnIconFinder;
use SpeedPuzzling\Web\Tests\QueryCountAssertions;
use SpeedPuzzling\Web\Tests\TestClock;
use SpeedPuzzling\Web\Tests\TestingLogin;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * docs/features/puzzle-result-detail.md. The route only takes RFC 4122 uuids, so every test opens a copy of a
 * fixture time (ClonesSolvingTimes) - the copy joins the same subject's attempts.
 */
final class PuzzleResultDetailControllerTest extends WebTestCase
{
    use ClonesSolvingTimes;
    use QueryCountAssertions;

    public function testFullPageIsNoindexWithCanonicalToThePuzzle(): void
    {
        $browser = self::createClient();
        $timeId = $this->cloneSolvingTime(PuzzleSolvingTimeFixture::TIME_08, ['seconds_to_solve' => 2400, 'days_ago' => 1]);

        $crawler = $browser->request('GET', '/en/result/' . $timeId);

        self::assertResponseIsSuccessful();
        self::assertSame('noindex, follow', $crawler->filter('meta[name="robots"]')->attr('content'));
        self::assertStringEndsWith('/en/puzzle/' . PuzzleFixture::PUZZLE_500_02, (string) $crawler->filter('link[rel="canonical"]')->attr('href'));
        self::assertCount(0, $crawler->filter('turbo-frame#modal-frame [data-modal-size]'));
        self::assertStringContainsString('Turbo-Frame', (string) $browser->getResponse()->headers->get('Vary'));
        // Back to the puzzle when nothing says where the visitor came from
        self::assertCount(1, $crawler->filter('a[href="/en/puzzle/' . PuzzleFixture::PUZZLE_500_02 . '"].btn-outline-secondary'));
    }

    public function testModalWhenOpenedIntoTheModalFrame(): void
    {
        $browser = self::createClient();
        $timeId = $this->cloneSolvingTime(PuzzleSolvingTimeFixture::TIME_08, ['seconds_to_solve' => 2400, 'days_ago' => 1]);

        $crawler = $browser->request('GET', '/en/result/' . $timeId, server: ['HTTP_TURBO_FRAME' => 'modal-frame']);

        self::assertResponseIsSuccessful();
        $content = (string) $browser->getResponse()->getContent();
        self::assertStringStartsWith('<turbo-frame id="modal-frame">', trim($content));
        self::assertStringNotContainsString('<html', $content);
        // Its widths are its own (_puzzle-result.scss): two columns only when there is a list of attempts
        self::assertSame('', $crawler->filter('[data-modal-size]')->attr('data-modal-size'));
        self::assertCount(1, $crawler->filter('[data-modal-size].pr-view--several'));
        self::assertStringContainsString('Turbo-Frame', (string) $browser->getResponse()->headers->get('Vary'));

        // Every link out of the result leaves the modal
        $profileLink = $crawler->filter('a[href="/en/player-profile/' . PlayerFixture::PLAYER_REGULAR . '"]');
        self::assertSame('_top', $profileLink->attr('data-turbo-frame'));

        // The puzzle and the player stay while the rest scrolls, as high as its content; back closes it
        $root = $crawler->filter('[data-modal-size]');
        foreach (['data-modal-scrollable', 'data-modal-history'] as $attribute) {
            self::assertNotNull($root->attr($attribute), $attribute);
        }
        self::assertCount(1, $crawler->filter('.modal-body .pr-puzzle'));
        self::assertNull($root->attr('data-modal-sheet'));
        self::assertCount(1, $crawler->filter('.modal-body .pr-best-time'));
    }

    public function testSoloShowsOnlyThatPlayersAttemptsWithStanding(): void
    {
        $browser = self::createClient();
        // PLAYER_REGULAR on PUZZLE_500_02: 2200, 1900, 1700 + this 2400 from yesterday
        $timeId = $this->cloneSolvingTime(PuzzleSolvingTimeFixture::TIME_08, ['seconds_to_solve' => 2400, 'days_ago' => 1]);

        $crawler = $this->modal($browser, $timeId);

        $attempts = $crawler->filter('li.pr-attempt');
        self::assertCount(4, $attempts);
        self::assertStringNotContainsString(PlayerFixture::PLAYER_WITH_STRIPE_NAME, $crawler->text());

        // Newest first: yesterday's 40:00 is 11:40 slower than the attempt before it
        self::assertSame('true', $attempts->eq(0)->attr('aria-current'));
        self::assertStringContainsString('00:40:00', $attempts->eq(0)->text());
        self::assertSame('11:40 slower', $attempts->eq(0)->filter('.pr-delta.is-slower')->text());
        // The best: 28:20, 3:20 faster than the attempt before it
        self::assertCount(1, OwnIconFinder::find($attempts->eq(1)->filter('.pr-best-mark[title="Personal best"]'), 'best'));
        self::assertSame('3:20 faster', $attempts->eq(1)->filter('.pr-delta.is-faster')->text());
        self::assertCount(0, $attempts->eq(3)->filter('.pr-delta'), 'Nothing before the first one');
        // How far behind the best, with the pace: not said where the one before is the best
        self::assertSame(['', '', '3:20 slower than the best one', '8:20 slower than the best one'], $attempts->each(static fn (Crawler $attempt): string => $attempt->filter('.pr-behind-best')->text('')));
        self::assertSame('12.50 PPM', $attempts->eq(0)->filter('.pr-attempt-pace')->text());
        // A phone says both on one line, at every attempt and not only at the opened one
        self::assertSame(
            [['12.50 PPM'], ['17.65 PPM'], ['15.79 PPM', '3:20 slower than the best one'], ['13.64 PPM', '8:20 slower than the best one']],
            $attempts->each(static fn (Crawler $attempt): array => $attempt->filter('.pr-attempt-facts > span')->each(static fn (Crawler $fact): string => $fact->text())),
        );
        self::assertSame('4 attempts', $crawler->filter('.pr-attempts-head h2')->text());

        // Leaderboard for a guest: 22:30, 28:20, 33:20, 35:00
        $text = $crawler->text();
        self::assertStringContainsString('00:28:20', $text);
        self::assertStringContainsString('#2 of 4', $text);
        // The next faster time is the fastest: said once, as the place above
        self::assertSame('5:50 to place 1', $crawler->filter('[data-testid="result-gaps"]')->text());
        // The share and its line only from ten places on
        self::assertSame('Place', $crawler->filter('[data-testid="result-place"] .pr-figure-label')->text());
        self::assertCount(0, $crawler->filter('.pr-scale'));
        // One sentence, against the first time
        self::assertStringEndsWith('faster than the first time', $crawler->filter('[data-testid="result-sentence"]')->text());
    }

    public function testNextFasterGapWhenItIsNotTheLeader(): void
    {
        $browser = self::createClient();
        $timeId = $this->cloneSolvingTime(PuzzleSolvingTimeFixture::TIME_45_UNBOXED, ['seconds_to_solve' => 2300, 'days_ago' => 1, 'unboxed' => false]);

        $crawler = $this->modal($browser, $timeId);

        self::assertStringContainsString('#3 of 4', $crawler->text());
        // The slower half reads both gaps too
        self::assertSame(['5:00 to place 2', '10:50 to the fastest'], $crawler->filter('[data-testid="result-gaps"] > span')->each(static fn (Crawler $gap): string => $gap->text()));
    }

    public function testPairShowsOnlyThatExactPair(): void
    {
        $browser = self::createClient();
        // Another pair with PLAYER_REGULAR on the same puzzle must not mix in
        $otherPairTime = $this->addTime(PlayerFixture::PLAYER_REGULAR_USER_ID, PuzzleFixture::PUZZLE_1000_01, '01:30:00', ['#admin']);
        $timeId = $this->cloneSolvingTime(PuzzleSolvingTimeFixture::TIME_12, ['seconds_to_solve' => 3300, 'days_ago' => 1, 'first_attempt' => false]);

        $crawler = $this->modal($browser, $timeId);

        self::assertCount(2, $crawler->filter('li.pr-attempt'));
        self::assertStringNotContainsString('01:30:00', $crawler->text());
        self::assertStringContainsString('#1 of 2', $crawler->text());
        self::assertCount(1, $crawler->filter('a[href^="/en/teams/"]'));
        // Per person PPM next to the pair's
        self::assertStringContainsString('(2×', $crawler->text());
        // The private member stays masked
        self::assertStringNotContainsString('Jane Smith', $crawler->text());

        $crawler = $this->modal($browser, $otherPairTime);
        self::assertCount(1, $crawler->filter('li.pr-attempt'));
        self::assertStringContainsString('#2 of 2', $crawler->text());
        self::assertSame('35:00 to place 1', $crawler->filter('[data-testid="result-gaps"]')->text());
        // One attempt: no list, the applause is a button with its word
        self::assertCount(0, $crawler->filter('.pr-attempts-head'));
        self::assertCount(0, $crawler->filter('.pr-view--several'));
        self::assertCount(1, $crawler->filter('li.pr-attempt.is-only .pr-applaud'));
    }

    public function testATeamCalledLikeOneOfItsPeopleIsNotNamedTwice(): void
    {
        $browser = self::createClient();
        $timeId = $this->addTime(PlayerFixture::PLAYER_REGULAR_USER_ID, PuzzleFixture::PUZZLE_1000_01, '01:30:00', ['#admin']);

        $this->nameTeamOf($timeId, 'Night Owls');
        self::assertSame('Night Owls', $this->modal($browser, $timeId)->filter('.pr-team-link')->text());

        $this->nameTeamOf($timeId, 'JOHN Doe');
        $crawler = $this->modal($browser, $timeId);
        self::assertStringContainsString('John Doe', $crawler->filter('.lb-people')->text());
        self::assertSame('Team page', $crawler->filter('.pr-team-link')->text());
    }

    public function testPrivatePlayerIsNotFoundForStrangersButShownToTheOwnerAndTheFriend(): void
    {
        $browser = self::createClient();
        $timeId = $this->cloneSolvingTime(PuzzleSolvingTimeFixture::TIME_02, ['days_ago' => 1]);

        $browser->request('GET', '/en/result/' . $timeId);
        self::assertResponseStatusCodeSame(404);

        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_WITH_STRIPE);
        $browser->request('GET', '/en/result/' . $timeId);
        self::assertResponseStatusCodeSame(404);

        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_PRIVATE);
        $browser->request('GET', '/en/result/' . $timeId);
        self::assertResponseIsSuccessful();

        // On her allow list
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_WITH_FAVORITES);
        $browser->request('GET', '/en/result/' . $timeId);
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('Jane Smith', (string) $browser->getResponse()->getContent());
    }

    public function testPairOfAPrivatePlayerAndAGuestIsShownLikeOnTheLeaderboard(): void
    {
        // A guest is never private, so the leaderboard lists this pair for everybody - its detail must open too
        $browser = self::createClient();
        $timeId = $this->addTime(PlayerFixture::PLAYER_PRIVATE_USER_ID, PuzzleFixture::PUZZLE_1000_01, '01:40:00', ['Grandma']);

        $crawler = $this->modal($browser, $timeId);

        self::assertStringContainsString('Grandma', $crawler->text());
        self::assertStringNotContainsString('Jane Smith', $crawler->text());
    }

    public function testUnknownTimeIsNotFound(): void
    {
        $browser = self::createClient();

        $browser->request('GET', '/en/result/' . Uuid::uuid7()->toString());
        self::assertResponseStatusCodeSame(404);

        $browser->request('GET', '/en/result/not-a-uuid');
        self::assertResponseStatusCodeSame(404);
    }

    public function testMembersSeeTheChartOthersALinkToMembership(): void
    {
        $browser = self::createClient();
        $timeId = $this->cloneSolvingTime(PuzzleSolvingTimeFixture::TIME_08, ['seconds_to_solve' => 2400, 'days_ago' => 1]);

        $crawler = $this->modal($browser, $timeId);
        self::assertCount(0, $crawler->filter('canvas'));
        $lock = $crawler->filter('[data-testid="result-chart-locked"]');
        self::assertSame('/en/membership', $lock->attr('href'));
        self::assertSame('_top', $lock->attr('data-turbo-frame'));

        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_WITH_STRIPE);
        $crawler = $this->modal($browser, $timeId);
        self::assertCount(1, $crawler->filter('canvas'));
        self::assertCount(0, $crawler->filter('[data-members-glass]'));

        // The puzzle's fastest and median time as captioned reference lines (time_chart_controller.js draws them)
        $chartData = (string) $crawler->filter('canvas')->attr('data-symfony--ux-chartjs--chart-view-value');
        self::assertStringContainsString('"referenceCaption":"Fastest ', $chartData);
        self::assertStringContainsString('"referenceCaption":"Median ', $chartData);
    }

    public function testEditButtonOnlyForTheOwnerSuspiciousTimesForEverybody(): void
    {
        $browser = self::createClient();
        $timeId = $this->cloneSolvingTime(PuzzleSolvingTimeFixture::TIME_08, ['seconds_to_solve' => 2400, 'days_ago' => 1]);
        self::getContainer()->get(Connection::class)->executeStatement(
            'UPDATE puzzle_solving_time SET suspicious = true WHERE id = :id',
            ['id' => PuzzleSolvingTimeFixture::TIME_06],
        );

        $crawler = $this->modal($browser, $timeId);
        self::assertCount(4, $crawler->filter('li.pr-attempt'));
        self::assertCount(0, $crawler->filter('a[href*="/edit-time/"]'));
        self::assertCount(1, $crawler->filter('[data-testid="suspicious-badge"]'));
        self::assertCount(0, $crawler->filter('.pr-best-waits'), 'A time that counts stands large');

        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);
        $crawler = $this->modal($browser, $timeId);
        self::assertCount(4, $crawler->filter('li.pr-attempt'));
        // The Photo button is a link to the form too, for a browser without JavaScript
        self::assertCount(4, $crawler->filter('a[href*="/edit-time/"][data-turbo-frame="modal-frame"]:not(.pr-photo-button)'));
        self::assertCount(1, $crawler->filter('a.pr-photo-button[href*="/edit-time/"]'));
        self::assertStringContainsString('Verification needed', $crawler->text());
    }

    public function testSuspiciousOnlyResultOpensForEverybodyWithThePuzzlePhotoAsPreview(): void
    {
        $browser = self::createClient();
        $timeId = $this->cloneSolvingTime(PuzzleSolvingTimeFixture::TIME_08, ['seconds_to_solve' => 600, 'days_ago' => 1]);
        $database = self::getContainer()->get(Connection::class);
        $database->executeStatement(
            'UPDATE puzzle_solving_time SET suspicious = true WHERE player_id = (SELECT player_id FROM puzzle_solving_time WHERE id = :id)
                AND puzzle_id = (SELECT puzzle_id FROM puzzle_solving_time WHERE id = :id) AND team IS NULL',
            ['id' => $timeId],
        );
        $database->executeStatement(
            "UPDATE puzzle SET image = 'result-preview-box.jpg' WHERE id = (SELECT puzzle_id FROM puzzle_solving_time WHERE id = :id)",
            ['id' => $timeId],
        );

        // A guest - e.g. the player opening a mailed link signed out - and then another player
        $this->assertSuspiciousResultShown($browser, $timeId, 'a guest');

        // All of them wait: the fastest stays large with the label beside it, compared with nothing and nobody
        $crawler = $this->modal($browser, $timeId);
        self::assertSame('00:10:00', $crawler->filter('.pr-best-waits .pr-best-time')->text());
        self::assertSame('Verification needed', $crawler->filter('.pr-best-waits [data-testid="result-time-waits"]')->text());
        self::assertCount(4, $crawler->filter('li.pr-attempt [data-testid="suspicious-badge"]'));
        self::assertCount(0, $crawler->filter('[data-testid="result-place"], [data-testid="result-gaps"], [data-testid="result-sentence"], .pr-delta'));

        // The only attempt has no list: it says so once, beside the time
        $database->executeStatement('DELETE FROM puzzle_solving_time WHERE id IN (:a, :b, :c)', [
            'a' => PuzzleSolvingTimeFixture::TIME_06,
            'b' => PuzzleSolvingTimeFixture::TIME_07,
            'c' => PuzzleSolvingTimeFixture::TIME_08,
        ]);
        $crawler = $this->modal($browser, $timeId);
        self::assertCount(1, $crawler->filter('li.pr-attempt'));
        self::assertCount(1, $crawler->filter('.pr-best-waits [data-testid="result-time-waits"]'));
        self::assertCount(1, $crawler->filter('.result-pill-verification'));

        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_WITH_FAVORITES);
        $this->assertSuspiciousResultShown($browser, $timeId, 'another player');
    }

    private function nameTeamOf(string $timeId, string $name): void
    {
        self::getContainer()->get(Connection::class)->executeStatement(
            'UPDATE puzzling_team SET name = :name WHERE id = (SELECT puzzling_team_id FROM puzzle_solving_time WHERE id = :id)',
            ['name' => $name, 'id' => $timeId],
        );
    }

    private function assertSuspiciousResultShown(KernelBrowser $browser, string $timeId, string $who): void
    {
        $crawler = $browser->request('GET', '/en/result/' . $timeId);

        self::assertResponseIsSuccessful($who);
        self::assertGreaterThan(0, $crawler->filter('.result-pill-verification')->count(), $who);
        self::assertStringContainsString('result-preview-box.jpg', (string) $crawler->filter('meta[property="og:image"]')->attr('content'), $who);
    }

    public function testBlockedPlayersResultIsNotFoundForTheBlocker(): void
    {
        $browser = self::createClient();
        $timeId = $this->cloneSolvingTime(PuzzleSolvingTimeFixture::TIME_45_UNBOXED, ['days_ago' => 1]);
        self::getContainer()->get(Connection::class)->executeStatement(
            "INSERT INTO user_block (id, blocker_id, blocked_id, blocked_at, source) VALUES (:id, :blocker, :blocked, " . TestClock::SQL_NOW . ", 'self')",
            ['id' => Uuid::uuid7()->toString(), 'blocker' => PlayerFixture::PLAYER_WITH_FAVORITES, 'blocked' => PlayerFixture::PLAYER_WITH_STRIPE],
        );

        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_ADMIN);
        $browser->request('GET', '/en/result/' . $timeId);
        self::assertResponseIsSuccessful();

        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_WITH_FAVORITES);
        $browser->request('GET', '/en/result/' . $timeId);
        self::assertResponseStatusCodeSame(404);
    }

    public function testPairWithAHiddenMemberIsNotFoundForTheBlockerButStaysForTheMembers(): void
    {
        $browser = self::createClient();
        // TIME_12: PLAYER_REGULAR's pair with PLAYER_PRIVATE - and PLAYER_REGULAR hides PLAYER_PRIVATE (fixtures)
        $timeId = $this->cloneSolvingTime(PuzzleSolvingTimeFixture::TIME_12, ['days_ago' => 1]);
        self::getContainer()->get(Connection::class)->executeStatement(
            "INSERT INTO user_block (id, blocker_id, blocked_id, blocked_at, source) VALUES (:id, :blocker, :blocked, " . TestClock::SQL_NOW . ", 'self')",
            ['id' => Uuid::uuid7()->toString(), 'blocker' => PlayerFixture::PLAYER_ADMIN, 'blocked' => PlayerFixture::PLAYER_PRIVATE],
        );

        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_ADMIN);
        $browser->request('GET', '/en/result/' . $timeId);
        self::assertResponseStatusCodeSame(404);

        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);
        $browser->request('GET', '/en/result/' . $timeId);
        self::assertResponseIsSuccessful();
    }

    public function testModalCostsFourQueries(): void
    {
        $browser = self::createClient();
        $timeId = $this->cloneSolvingTime(PuzzleSolvingTimeFixture::TIME_08, ['seconds_to_solve' => 2400, 'days_ago' => 1]);

        $this->startCountingQueries($browser);
        $browser->request('GET', '/en/result/' . $timeId, server: ['HTTP_TURBO_FRAME' => 'modal-frame']);

        self::assertResponseIsSuccessful();
        // Attempts (with the puzzle and the subject) + standing + the attempts' applause counts and comment summaries (one
        // statement each - ResultSocialQueryBudgetTest, ResultCommentsQueryBudgetTest)
        $this->assertQueryCountAtMost($browser, 4, 'Result detail modal for a guest');
    }

    private function modal(KernelBrowser $browser, string $timeId): Crawler
    {
        $crawler = $browser->request('GET', '/en/result/' . $timeId, server: ['HTTP_TURBO_FRAME' => 'modal-frame']);
        self::assertResponseIsSuccessful();

        return $crawler;
    }

    /**
     * @param array<string> $groupPlayers
     */
    private function addTime(string $userId, string $puzzleId, string $time, array $groupPlayers): string
    {
        $timeId = Uuid::uuid7();

        self::getContainer()->get(MessageBusInterface::class)->dispatch(new AddPuzzleSolvingTime(
            timeId: $timeId,
            userId: $userId,
            puzzleId: $puzzleId,
            competitionId: null,
            time: $time,
            comment: null,
            finishedPuzzlesPhoto: null,
            groupPlayers: $groupPlayers,
            finishedAt: null,
            firstAttempt: false,
            unboxed: false,
        ));

        return $timeId->toString();
    }
}
