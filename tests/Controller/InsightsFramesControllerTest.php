<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller;

use SpeedPuzzling\Web\Controller\Insights\InsightsLineUpPeopleController;
use SpeedPuzzling\Web\Tests\TestClock;
use Doctrine\DBAL\Connection;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Tests\DataFixtures\ManufacturerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\InsightsLadderSeeding;
use SpeedPuzzling\Web\Tests\QueryCountAssertions;
use SpeedPuzzling\Web\Tests\TestingLogin;
use SpeedPuzzling\Web\Tests\FoldAssertions;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;

/**
 * The lazy frames of the Insights page (docs/features/insights/page.md "Lazy frames"): like the page,
 * always the viewer's own data, every frame for a free and a member player - a free player's HTML carries one
 * lock per section with counts, never members-only values - time predictions switched off, rankings opted out, and
 * the canaries (secret puzzles, suspicious results, a hidden teammate). The fixture players join the insights ladder
 * (InsightsLadderSeeding) so the MSP rating, the radar, a pair and the pace history all have something to show.
 */
final class InsightsFramesControllerTest extends WebTestCase
{
    use FoldAssertions;

    use InsightsLadderSeeding;
    use QueryCountAssertions;

    private const string FREE = PlayerFixture::PLAYER_REGULAR;
    private const string MEMBER = PlayerFixture::PLAYER_WITH_STRIPE;

    /** Frame route => the sections it renders */
    private const array FRAMES = [
        '/en/insights/rating' => ['rating', 'forecast'],
        '/en/insights/shelf' => ['shelf'],
        '/en/insights/re-solve' => ['resolve'],
        '/en/insights/pairs-and-teams' => ['pairs'],
        '/en/insights/improvement' => ['improvement'],
    ];

    private const string PAIR_NAME = 'Canary Pair Name';

    /**
     * A whole shelf frame request on a cache miss (measured 7): account + profile 2, the cache key 1, ShelfPicks 3, the
     * picks' estimate lines 1 (ResolvePersonalEstimates; + the gate record once when a picture estimate is listed)
     */
    private const int SHELF_FRAME_BUDGET = 7;

    public function testAGuestIsSentToSignIn(): void
    {
        $browser = self::createClient();

        foreach (array_keys(self::FRAMES) as $url) {
            $this->frame($browser, $url);
            self::assertResponseRedirects(null, null, $url);
            self::assertStringStartsWith('/login', (string) $browser->getResponse()->headers->get('Location'));
        }
    }

    public function testAFrameOpenedOnItsOwnGoesToItsSection(): void
    {
        $browser = $this->browser(player: self::MEMBER);

        $browser->request('GET', '/en/insights/pairs-and-teams?pieces=500&brands[]=x');
        self::assertResponseRedirects('/en/insights?pieces=500#insights-pairs');

        $browser->request('GET', '/en/insights/top-findings');
        self::assertResponseRedirects('/en/insights#insights-findings');
    }

    public function testTheFramesThePageAsksForAreTheOnesThatAnswer(): void
    {
        $browser = $this->browser(player: self::MEMBER);
        $this->joinLadder($browser, self::MEMBER);

        $page = $browser->request('GET', '/en/insights?pieces=500');
        self::assertResponseIsSuccessful();

        foreach (['top', 'rating', 'shelf', 'resolve', 'pairs', 'improvement'] as $part) {
            $frame = $page->filter('turbo-frame[data-testid="insights-frame-' . $part . '"]');
            self::assertCount(1, $frame, $part);
            // The top row's frame sits in the findings grid (display: contents - nothing to come into view): eager
            self::assertSame($part === 'top' ? null : 'lazy', $frame->attr('loading'), $part);
            self::assertSame('_top', $frame->attr('target'));
            self::assertNotNull($frame->attr('data-live-ignore'));

            $id = (string) $frame->attr('id');
            $src = (string) $frame->attr('src');
            $answer = $this->frame($browser, $src, $id);
            self::assertResponseIsSuccessful();
            self::assertCount(1, $answer->filter('turbo-frame#' . $id), $part);
            self::assertStringContainsString('no-store', (string) $browser->getResponse()->headers->get('Cache-Control'));
            self::assertStringContainsString('private', (string) $browser->getResponse()->headers->get('Cache-Control'));
            self::assertSame('noindex, nofollow', $browser->getResponse()->headers->get('X-Robots-Tag'));
        }

        // The rating reads no filter of the page, the others only theirs
        self::assertSame('/en/insights/rating', $page->filter('turbo-frame[data-testid="insights-frame-rating"]')->attr('src'));
        self::assertSame('/en/insights/re-solve?pieces=500', $page->filter('turbo-frame[data-testid="insights-frame-resolve"]')->attr('src'));

        // The placeholders carry the questions' anchors, no section test id of the first response
        self::assertCount(1, $page->filter('[data-testid="insights-findings"] turbo-frame[data-testid="insights-frame-top"]'), 'in the findings grid');
        self::assertCount(1, $page->filter('[data-testid="insights-tile-rating"]'), 'the rating tile is in the first response');

        // The questions are one closed line with their number, every one leads to a part of the page
        $questions = $page->filter('[data-testid="insights-questions"]');
        self::assertFolds([''], $questions);
        $targets = $questions->filter('.fold-body a')->each(static fn (Crawler $question): string => (string) $question->attr('href'));
        self::assertSame((string) count($targets), $questions->filter('.fold-count')->text());
        self::assertCount(0, $questions->filter('.fold-body .own-icon'), 'no lock for a member');

        foreach ($targets as $target) {
            self::assertCount(1, $page->filter($target), $target);
        }

        foreach (['rating', 'forecast', 'try-next', 'resolve', 'pairs', 'improvement'] as $anchor) {
            self::assertCount(1, $page->filter('#insights-' . $anchor), $anchor);
            self::assertCount(1, $page->filter('.ins-asks a[href="#insights-' . $anchor . '"]'), $anchor);
        }
    }

    public function testAMemberGetsEveryFrame(): void
    {
        $browser = $this->browser(player: self::MEMBER);
        $this->joinLadder($browser, self::MEMBER);

        foreach ([100 => 1.0, 40 => 1.1, 0 => 1.05] as $daysAgo => $rating) {
            $this->connection($browser)->executeStatement(
                'INSERT INTO player_rating_snapshot (id, player_id, pieces_count, snapshot_date, computed_at, elo_rating)
                VALUES (gen_uuid_v7(), :id, 500, ' . TestClock::SQL_TODAY . ' - CAST(:daysAgo AS int), ' . TestClock::SQL_NOW . ', :rating)
                ON CONFLICT (player_id, pieces_count, snapshot_date) DO UPDATE SET elo_rating = EXCLUDED.elo_rating',
                ['id' => self::MEMBER, 'daysAgo' => $daysAgo, 'rating' => $rating],
            );
        }

        $frames = $this->everyFrame($browser);

        $rating = $frames['/en/insights/rating'];
        self::assertCount(0, $rating->filter('.ins-lock'), 'no locks for a member');
        self::assertStringContainsString("today's leaderboard", $rating->filter('[data-testid="insights-rating-takeaway"]')->text());
        self::assertGreaterThan(0, $rating->filter('[data-testid="insights-rating-moves"] .ins-moves__list--points li')->count(), 'moves');
        self::assertSame(['points', 'hour'], $rating->filter('[data-testid="insights-rating-moves"] .seg-switch input')->extract(['value']), 'one list or the other');
        self::assertCount(4, $rating->filter('[data-testid="insights-section-rating"] .numbers--bare dt'));
        self::assertCount(1, $rating->filter('[data-testid="insights-rating-strips"]'));
        self::assertGreaterThan(0, $rating->filter('[data-testid="insights-rating-strips"] rect')->count());
        self::assertCount(1, $rating->filter('[id^="ins-chart-forecast-"]'), 'forecast chart');
        self::assertGreaterThan(0, $rating->filter('[data-testid="insights-forecast-milestones"] li')->count());

        $shelf = $frames['/en/insights/shelf'];
        self::assertGreaterThan(0, $shelf->filter('[data-testid="insights-shelf-picks"] li')->count(), 'shelf picks');
        self::assertCount($shelf->filter('[data-testid="insights-shelf-picks"] li')->count(), $shelf->filter('[data-testid="insights-shelf-picks"] [data-testid="estimate-line"]'), '6c\'s estimate line on every pick');
        self::assertCount(0, $shelf->filter('[data-testid="insights-shelf-picks"] a [data-testid="estimate-line"]'), 'the line is no part of a link');
        // No picture says the level here, so the line does, in words
        $levels = $shelf->filter('[data-testid="insights-shelf-picks"] .est-line > .est-chip')->each(static fn (Crawler $chip): string => trim($chip->filter('.est-chip__label')->text()));
        self::assertNotEmpty($levels);
        self::assertNotContains('', $levels);
        self::assertStringContainsString('Insights Puzzle 4', $shelf->filter('[data-testid="insights-shelf-picks"]')->text());

        $top = $this->frame($browser, '/en/insights/top-findings');
        self::assertResponseIsSuccessful();
        self::assertCount(1, $top->filter('[data-testid="insights-finding-try_next"]:not(.is-locked)'));
        self::assertStringContainsString('Likely', $top->filter('[data-testid="insights-finding-try_next"]')->text());
        self::assertCount(1, $top->filter('[data-testid="insights-finding-rating_moves"]:not(.is-locked)'));
        self::assertMatchesRegularExpression('/\+\d/', $top->filter('[data-testid="insights-finding-rating_moves"]')->text());

        $page = $browser->request('GET', '/en/insights');
        self::assertCount(0, $page->filter('[data-testid="insights-tile-rating"] .members-tag'));

        $resolve = $frames['/en/insights/re-solve'];
        self::assertGreaterThan(0, $resolve->filter('[data-testid="insights-resolve-list"] li')->count(), 'old puzzles to re-solve');
        self::assertCount(1, $resolve->filter('[id^="ins-chart-resolve-"]'));
        self::assertCount(1, $resolve->filter('a[href*="/en/what-to-solve-next"]'), 'the Puzzle Picker');

        $pairs = $frames['/en/insights/pairs-and-teams'];
        // "How you do together": the pair/team model's synergy of the pair, with what their paces predict
        $together = $pairs->filter('[data-testid="insights-together-pairs"] [data-testid="insights-together-row"]');
        self::assertCount(1, $together);
        self::assertCount(0, $pairs->filter('[data-testid="insights-together-teams"]'), 'pairs and teams are never mixed');
        self::assertStringContainsString(self::PAIR_NAME, $together->text());
        self::assertStringContainsString('8 results together', $together->text());
        // The estimate cards' format ("≈ 35 min for you two"), never a stopwatch time
        self::assertMatchesRegularExpression('/≈ (\d+\x{A0}h\x{A0}?)?(\d+\x{A0}min)? for \d+ pieces/u', $together->filter('[data-testid="insights-together-paces"]')->text());
        self::assertDoesNotMatchRegularExpression('/\d+:\d{2}/', $together->filter('[data-testid="insights-together-paces"]')->text());
        self::assertNotSame('', trim($together->filter('[data-testid="insights-together-verdict"]')->text()));
        self::assertStringContainsString('pairs +', $pairs->filter('[data-testid="insights-together-note"]')->text(), 'the coordination factor of the sizes listed');
        self::assertCount(1, $pairs->filter('[data-testid="insights-pairs-together"]'), 'together vs. alone stays');
        // Opens on who they puzzle with; everything that compares waits for the switch, which is off
        self::assertStringContainsString(self::PAIR_NAME, $pairs->filter('[data-testid="insights-pairs-often"]')->text());
        self::assertNull($pairs->filter('#insights-pairs-compare')->attr('checked'));
        self::assertCount(1, $pairs->filter('[data-testid="insights-together-when"][data-plain]'));
        self::assertNotSame('', trim($pairs->filter('[data-testid="insights-together-people"]')->text()), 'a named pair says who is in it');
        self::assertStringContainsString('estimates_result=pair', (string) $pairs->filter('[data-testid="insights-pairs-best-pairs"] a')->first()->attr('href'), 'a puzzle done as a pair opens on the pair\'s estimates');

        foreach (['insights-pairs-takeaway', 'insights-together-paces', 'insights-together-verdict', 'insights-together-note'] as $compared) {
            self::assertCount(1, $pairs->filter('[data-testid="' . $compared . '"][data-compare]'), $compared);
        }

        self::assertCount(1, $pairs->filter('[data-compare] [data-testid="insights-pairs-together"]'));
        self::assertFolds([''], $pairs->filter('[data-testid="insights-find"]'));
        self::assertCount(1, $pairs->filter('[data-testid="insights-find"] turbo-frame[loading="lazy"][src="/en/insights/pairs-and-teams/people"]'));

        $improvement = $frames['/en/insights/improvement'];
        self::assertCount(1, $improvement->filter('[id^="ins-chart-improvement-"]'), 'pace curve');
        $overTime = $improvement->filter('[data-testid="insights-rating-over-time"] .ins-take');
        self::assertStringContainsString('Over 30 days: −50. Over 90 days: +50.', $overTime->text());
        self::assertSame('−50', $overTime->filter('.numbers-change.is-down')->text());
        self::assertSame('+50', $overTime->filter('.numbers-change.is-up')->text());
        // The ladder puzzles are rated after the batch: the pace on a puzzle of average difficulty, its note and takeaway
        self::assertCount(1, $improvement->filter('[data-testid="insights-improvement-average-note"]'));
        self::assertStringContainsString('On a puzzle of average difficulty', $improvement->filter('[data-testid="insights-improvement-takeaway"]')->text());
        self::assertStringContainsString('Your pace on a puzzle of average difficulty', $improvement->filter('.ins-legend')->text());
    }

    public function testAFreePlayerGetsOneLockPerSectionWithCounts(): void
    {
        $browser = $this->browser(player: self::FREE);
        $this->joinLadder($browser, self::FREE);

        $frames = $this->everyFrame($browser);

        $locks = [
            '/en/insights/rating' => ['rating', 'forecast'],
            '/en/insights/shelf' => ['shelf'],
            '/en/insights/re-solve' => ['resolve'],
            '/en/insights/pairs-and-teams' => ['pairs'],
            '/en/insights/improvement' => ['improvement'],
        ];

        foreach ($locks as $url => $sections) {
            foreach ($sections as $section) {
                $lock = $frames[$url]->filter('[data-testid="insights-lock-' . $section . '"]');
                self::assertCount(1, $lock, $section);
                self::assertMatchesRegularExpression('/\d/', $lock->filter('.ins-lock__title')->text(), $section . ': real counts');
                self::assertCount(1, $lock->filter('form button, a.btn'), $section . ': the trial or the membership in reach');
            }
        }

        // Members-only content never reaches a free player's HTML
        $html = implode("\n", array_map(static fn (Crawler $frame): string => (string) $frame->html(), $frames));
        self::assertStringNotContainsString('ins-moves', $html, 'moves');
        self::assertStringNotContainsString('insights-rating-strips', $html, 'portfolio strips');
        self::assertStringNotContainsString('insights-ladder-path', $html);
        self::assertStringNotContainsString('ins-chart', $html, 'charts');
        self::assertStringNotContainsString('data-chart', $html);
        self::assertDoesNotMatchRegularExpression('/\d{2}:\d{2}:\d{2}/', $html, 'no time at all: expected times, best times, paces');
        self::assertStringNotContainsString('insights-together', $html, '"How you do together" is for members');
        self::assertStringNotContainsString(self::PAIR_NAME, $html, 'who brings out the best is for members');
        self::assertStringNotContainsString('insights-improvement-jumps', $html);
        self::assertStringNotContainsString('Insights Puzzle', $html, 'no puzzle of a suggestion');
        self::assertStringNotContainsString('insights-shelf-picks', $html);

        // A question whose answer is for members says so, before anybody jumps there
        $questions = $browser->request('GET', '/en/insights')->filter('[data-testid="insights-questions"] .fold-body a');
        self::assertCount(15, $questions);
        self::assertCount(8, $questions->reduce(static fn (Crawler $question): bool => $question->filter('.own-icon')->count() === 1 && str_ends_with($question->text(), '(members only)')));

        // The top row: both cards locked, with their counts; the rating tile locked
        $top = $this->frame($browser, '/en/insights/top-findings');
        self::assertResponseIsSuccessful();
        self::assertCount(2, $top->filter('.ins-finding.is-locked'));
        self::assertCount(2, $top->filter('.ins-finding.is-locked .visually-hidden'), 'the padlock says "members only" to a screen reader too');
        self::assertMatchesRegularExpression('/\d/', $top->filter('[data-testid="insights-finding-try_next"]')->text());
        self::assertMatchesRegularExpression('/\d/', $top->filter('[data-testid="insights-finding-rating_moves"]')->text());
        self::assertStringNotContainsString('Insights Puzzle', (string) $top->html());
        self::assertStringNotContainsString('Likely', (string) $top->html());

        $page = $browser->request('GET', '/en/insights');
        self::assertCount(1, $page->filter('[data-testid="insights-tile-rating"] .members-tag'));
    }

    public function testPredictionsSwitchedOffMeanNoExpectedTimes(): void
    {
        $browser = $this->browser(player: self::MEMBER);
        $this->joinLadder($browser, self::MEMBER);
        $this->connection($browser)->executeStatement('UPDATE player SET time_predictions_opted_out = true WHERE id = :id', ['id' => self::MEMBER]);

        $rating = $this->frame($browser, '/en/insights/rating');
        self::assertResponseIsSuccessful();
        self::assertCount(1, $rating->filter('[data-testid="insights-section-rating"] [data-testid="insights-predictions-off"] a[href$="/settings/features#feature-time-predictions"]'));
        self::assertCount(0, $rating->filter('[data-testid="insights-rating-moves"]'));
        self::assertCount(1, $rating->filter('[data-testid="insights-forecast-predictions-off"]'));
        self::assertStringNotContainsString('best moves', $rating->filter('[data-testid="insights-section-forecast"] .ins-legend')->text());
        self::assertStringNotContainsString('likely', (string) $rating->html());
        // The rating itself and its entries stay
        self::assertCount(1, $rating->filter('[data-testid="insights-rating-strips"]'));

        $shelf = $this->frame($browser, '/en/insights/shelf');
        self::assertResponseIsSuccessful();
        self::assertCount(1, $shelf->filter('[data-testid="insights-predictions-off"] a[href$="/settings/features#feature-time-predictions"]'));
        self::assertCount(0, $shelf->filter('[data-testid="insights-shelf-picks"]'));

        $top = $this->frame($browser, '/en/insights/top-findings');
        self::assertResponseIsSuccessful();
        self::assertCount(0, $top->filter('.ins-finding'));
        $page = $browser->request('GET', '/en/insights');
        self::assertCount(0, $page->filter('turbo-frame[data-testid="insights-frame-top"]'), 'no top cards without predictions');

        $resolve = $this->frame($browser, '/en/insights/re-solve');
        self::assertResponseIsSuccessful();
        self::assertCount(1, $resolve->filter('[data-testid="insights-predictions-off"] a[href$="/settings/features#feature-time-predictions"]'));
        self::assertCount(0, $resolve->filter('[data-testid="insights-resolve-list"]'));

        // How you do together stays (it is about results), without the paces' expected time
        $pairs = $this->frame($browser, '/en/insights/pairs-and-teams?period=all');
        self::assertResponseIsSuccessful();
        self::assertCount(1, $pairs->filter('[data-testid="insights-together-row"]'));
        self::assertCount(0, $pairs->filter('[data-testid="insights-together-paces"]'));
    }

    public function testOptedOutOfRankingsMeansARatingWithoutALadderPlace(): void
    {
        $browser = $this->browser(player: self::MEMBER);
        $this->joinLadder($browser, self::MEMBER);
        $this->connection($browser)->executeStatement('UPDATE player SET ranking_opted_out = true WHERE id = :id', ['id' => self::MEMBER]);

        $rating = $this->frame($browser, '/en/insights/rating');
        self::assertResponseIsSuccessful();

        $takeaway = $rating->filter('[data-testid="insights-rating-takeaway"]')->text();
        self::assertStringContainsString('chose not to appear in rankings', $takeaway);
        self::assertStringNotContainsString('#', $takeaway, 'no place');
        self::assertCount(0, $rating->filter('[data-testid="insights-ladder-path"], [data-testid="insights-milestone-ladder"]'));
    }

    public function testSecretPuzzlesSuspiciousResultsAndHiddenTeammatesStayOut(): void
    {
        $browser = $this->browser(player: self::MEMBER);
        $this->joinLadder($browser, self::MEMBER, beforeRecalculating: function (Connection $connection): void {
            // A shelf puzzle and an old solved puzzle turn secret
            $connection->executeStatement(
                "UPDATE puzzle SET name = 'Secret canary ' || id, hide_until = " . TestClock::SQL_NOW . " + INTERVAL '1 year' WHERE id IN (:shelf, :solved)",
                ['shelf' => self::ladderPuzzle(41), 'solved' => self::ladderPuzzle(40)],
            );
            // The partner is private and has not let the member see them
            $connection->executeStatement("UPDATE player SET is_private = true, name = 'Hidden canary partner' WHERE id = :id", ['id' => self::ladderPlayer(2)]);
            $connection->executeStatement('UPDATE puzzling_team SET name = NULL');
            // An old result found suspicious
            $connection->executeStatement(
                "UPDATE puzzle_solving_time SET suspicious = true WHERE player_id = :player AND puzzle_id = :puzzle",
                ['player' => self::MEMBER, 'puzzle' => self::ladderPuzzle(39)],
            );
        });

        $frames = $this->everyFrame($browser);
        $html = implode("\n", array_map(static fn (Crawler $frame): string => (string) $frame->html(), $frames))
            . $this->frame($browser, '/en/insights/top-findings')->html();

        self::assertStringNotContainsString('Secret canary', $html);
        self::assertStringNotContainsString(self::ladderPuzzle(41), $html);
        self::assertStringNotContainsString(self::ladderPuzzle(40), $html);
        self::assertStringNotContainsString(self::ladderPuzzle(39), $html, 'a suspicious result is no candidate and no entry');
        self::assertStringNotContainsString('Hidden canary partner', $html);
        self::assertStringNotContainsString(self::ladderPlayer(2), $html);
        self::assertStringContainsString('Hidden Puzzler', $frames['/en/insights/pairs-and-teams']->filter('[data-testid="insights-together-pairs"]')->text());
    }

    public function testOnlyTheViewersOwnData(): void
    {
        $browser = $this->browser(player: self::MEMBER);
        $this->joinLadder($browser, self::MEMBER);

        // Another player signed in gets their own (empty) pairs - nothing of the member's
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_ADMIN);
        $pairs = $this->frame($browser, '/en/insights/pairs-and-teams?period=all');
        self::assertResponseIsSuccessful();
        self::assertStringNotContainsString(self::PAIR_NAME, (string) $pairs->html());

        $rating = $this->frame($browser, '/en/insights/rating');
        self::assertResponseIsSuccessful();
        self::assertStringNotContainsString('Insights Puzzle 41', (string) $rating->html(), 'the member\'s shelf');
    }

    public function testAPendingPuzzleCountsTowardsTwentySolvers(): void
    {
        $browser = $this->browser(player: self::MEMBER);
        $this->joinLadder($browser, self::MEMBER, beforeRecalculating: function (Connection $connection): void {
            // A puzzle the member solved with 14 other public first tries: 15 of the 20 solvers the rating needs
            $connection->executeStatement("INSERT INTO puzzle (id, pieces_count, name, approved, is_available) VALUES (:id, 500, 'Insights Puzzle 57', true, true)", ['id' => self::ladderPuzzle(57)]);
            $this->seedSolves($connection, TestClock::now()->modify('today 12:00:00'), ['SELECT p, 57, 1800 + 30 * p, 50, true FROM generate_series(2, 15) AS p']);
            $connection->executeStatement(
                "INSERT INTO puzzle_solving_time (id, player_id, puzzle_id, seconds_to_solve, tracked_at, finished_at, verified, first_attempt)
                VALUES (gen_random_uuid(), :player, :puzzle, 1500, " . TestClock::SQL_NOW . " - INTERVAL '40 days', " . TestClock::SQL_NOW . " - INTERVAL '40 days', true, true)",
                ['player' => self::MEMBER, 'puzzle' => self::ladderPuzzle(57)],
            );
        });

        $rating = $this->frame($browser, '/en/insights/rating');
        self::assertResponseIsSuccessful();

        $metas = $rating->filter('[data-testid="insights-pending-meta"]')->each(static fn (Crawler $meta): string => $meta->text());
        self::assertContains('15 of 20 solvers 5 more needed', $metas, 'two facts, the dot between them is the style\'s');
    }

    public function testRatingOverTimeShowsNoPlaceAndNothingForAPrivateProfile(): void
    {
        $browser = $this->browser(player: self::MEMBER);
        $this->joinLadder($browser, self::MEMBER);
        $connection = $this->connection($browser);

        foreach ([[10, 0.700], [1, 0.720]] as [$daysAgo, $rating]) {
            $connection->executeStatement(
                "INSERT INTO player_rating_snapshot (id, player_id, pieces_count, snapshot_date, elo_rating, elo_rank, computed_at)
                VALUES (:id, :player, 500, CAST(" . TestClock::SQL_TODAY . " AS timestamp) - make_interval(days => :days), :rating, 7, " . TestClock::SQL_NOW . ")",
                ['id' => Uuid::uuid7()->toString(), 'player' => self::MEMBER, 'days' => $daysAgo, 'rating' => $rating],
            );
        }

        // Opted out of rankings: the rating over time, never a place (the snapshot's stored rank follows another rule)
        $connection->executeStatement('UPDATE player SET ranking_opted_out = true WHERE id = :id', ['id' => self::MEMBER]);
        $improvement = $this->frame($browser, '/en/insights/improvement?period=all');
        self::assertResponseIsSuccessful();

        $chart = $improvement->filter('[id^="ins-chart-rating-"] [data-symfony--ux-chartjs--chart-view-value]');
        self::assertCount(1, $chart);
        $view = (string) $chart->attr('data-symfony--ux-chartjs--chart-view-value');
        self::assertStringContainsString('Rating 720', $view);
        self::assertStringNotContainsString('leaderboard', $view);

        // Private: no MSP rating at all, like the rating section says
        $connection->executeStatement('UPDATE player SET is_private = true WHERE id = :id', ['id' => self::MEMBER]);
        $improvement = $this->frame($browser, '/en/insights/improvement?period=all');
        self::assertResponseIsSuccessful();
        self::assertCount(1, $improvement->filter('[data-testid="insights-rating-over-time-private"]'));
        self::assertCount(0, $improvement->filter('[id^="ins-chart-rating-"]'));
    }

    public function testWithoutAFitTheResultsTogetherStayInSight(): void
    {
        $browser = $this->browser(player: self::MEMBER);
        $this->joinLadder($browser, self::MEMBER);
        $this->connection($browser)->executeStatement('DELETE FROM group_prediction_member_state');

        $pairs = $this->frame($browser, '/en/insights/pairs-and-teams?period=all');
        self::assertResponseIsSuccessful();
        self::assertCount(1, $pairs->filter('[data-testid="insights-together-none"]'));
        self::assertCount(0, $pairs->filter('#insights-pairs-compare'), 'nothing to switch');
        self::assertCount(1, $pairs->filter('.ins-pairs.is-comparing [data-testid="insights-pairs-together"]'), 'so nothing is hidden');
    }

    public function testFindSomeoneOrSetUpATeam(): void
    {
        $url = '/en/insights/pairs-and-teams/people';
        $browser = $this->browser(player: self::MEMBER);
        $this->joinLadder($browser, self::MEMBER, beforeRecalculating: static function (Connection $connection): void {
            // The team page lists puzzles of a brand
            $connection->executeStatement('UPDATE puzzle SET manufacturer_id = :brand WHERE manufacturer_id IS NULL', ['brand' => ManufacturerFixture::MANUFACTURER_RAVENSBURGER]);
        });

        $people = $this->frame($browser, $url, InsightsLineUpPeopleController::FRAME_ID);
        self::assertResponseIsSuccessful();
        $boxes = $people->filter('[data-testid="insights-people"] input[name="with[]"]');
        self::assertGreaterThan(0, $boxes->count());
        self::assertStringNotContainsString(self::ladderPlayer(2), (string) $people->html(), 'codes travel, never player ids');

        $partner = $this->connection($browser)->fetchOne('SELECT code FROM player WHERE id = :id', ['id' => self::ladderPlayer(2)]);
        self::assertIsString($partner);
        self::assertContains(strtoupper($partner), $boxes->each(static fn (Crawler $box): string => strtoupper((string) $box->attr('value'))));

        // The pair they have: its results and page, the paces behind the switch
        $result = $this->frame($browser, $url . '?with[]=' . $partner, InsightsLineUpPeopleController::RESULT_FRAME_ID);
        self::assertResponseIsSuccessful();
        self::assertCount(1, $result->filter('[data-testid="insights-people-result"] .ins-row__name a[href*="/en/teams/"][data-turbo-frame="_top"]'));
        self::assertStringContainsString('8 together', $result->filter('[data-testid="insights-people-result"]')->text());
        self::assertMatchesRegularExpression('/≈ .+ 500-piece/', $result->filter('[data-testid="insights-people-pace"][data-compare]')->text());

        $pick = $result->filter('[data-testid="insights-people-pick"]')->attr('href');
        self::assertIsString($pick);
        self::assertStringContainsString('solving=', $pick);
        $browser->request('GET', $pick);
        $browser->followRedirect();
        self::assertResponseIsSuccessful();
        self::assertStringContainsString(self::PAIR_NAME, (string) $browser->getResponse()->getContent(), 'the picker picks for that pair');

        // The pair's page says the same number as the section
        $teamUrl = $result->filter('[data-testid="insights-people-result"] a[data-turbo-frame="_top"]')->first()->attr('href');
        self::assertIsString($teamUrl);
        $team = $browser->request('GET', $teamUrl);
        self::assertResponseIsSuccessful();
        self::assertCount(1, $team->filter('[data-testid="team-synergy"]'));
        self::assertCount(1, $team->filter('[data-testid="team-pick-puzzle"]'));

        // Nobody ticked, or a code that is nobody's
        foreach (['', '?with[]=NOBODY999'] as $query) {
            $nobody = $this->frame($browser, $url . $query, InsightsLineUpPeopleController::RESULT_FRAME_ID);
            self::assertResponseIsSuccessful();
            self::assertCount(0, $nobody->filter('[data-testid="insights-people-result"]'));
        }

        $this->connection($browser)->executeStatement('UPDATE player SET time_predictions_opted_out = true WHERE id = :id', ['id' => self::MEMBER]);
        $withoutPredictions = $this->frame($browser, $url . '?with[]=' . $partner, InsightsLineUpPeopleController::RESULT_FRAME_ID);
        self::assertCount(1, $withoutPredictions->filter('[data-testid="insights-people-result"]'));
        self::assertCount(0, $withoutPredictions->filter('[data-testid="insights-people-pace"]'));

        // Opened on its own it is the page; a free player has no such page
        $browser->request('GET', $url);
        self::assertResponseRedirects();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);
        $this->frame($browser, $url, InsightsLineUpPeopleController::FRAME_ID);
        self::assertResponseStatusCodeSame(404);
    }

    public function testATeamNameIsEscapedOnce(): void
    {
        $browser = $this->browser(player: self::MEMBER);
        $this->joinLadder($browser, self::MEMBER, beforeRecalculating: function (Connection $connection): void {
            $connection->executeStatement("UPDATE puzzling_team SET name = 'Jan''s & Eva' WHERE name = :name", ['name' => self::PAIR_NAME]);
        });

        $pairs = $this->frame($browser, '/en/insights/pairs-and-teams?period=all');
        self::assertResponseIsSuccessful();
        $html = (string) $browser->getResponse()->getContent();

        self::assertStringNotContainsString('&amp;#039;', $html);
        self::assertStringNotContainsString('&amp;amp;', $html);
        self::assertStringContainsString("with Jan's & Eva", $pairs->filter('[data-testid="insights-pairs-best-pairs"]')->text());
        self::assertStringContainsString("Jan's & Eva", $pairs->filter('[data-testid="insights-pairs-takeaway"]')->text());
    }

    public function testEveryFrameShowsAnErrorInsteadOfFailingSilently(): void
    {
        $browser = $this->browser(player: self::MEMBER);
        $this->joinLadder($browser, self::MEMBER);

        $page = $browser->request('GET', '/en/insights');
        self::assertResponseIsSuccessful();

        $frames = $page->filter('turbo-frame[data-testid^="insights-frame-"]');
        self::assertCount(6, $frames);

        foreach ($frames as $frame) {
            self::assertInstanceOf(\DOMElement::class, $frame);
            self::assertSame('loading-place', $frame->getAttribute('data-controller'));
            self::assertStringContainsString('This did not load. Try again', (string) $frame->textContent);
        }

        // An expired session: the frame's request is sent to sign in - the answer has no frame, which the controller turns
        // into these words (turbo:frame-missing)
        $browser->getCookieJar()->clear();
        $browser->restart();
        $this->frame($browser, '/en/insights/shelf');
        self::assertResponseRedirects();
        self::assertStringStartsWith('/login', (string) $browser->getResponse()->headers->get('Location'));
    }

    public function testTheShelfFrameRequestStaysWithinItsBudget(): void
    {
        $browser = $this->browser(player: self::MEMBER);
        $this->joinLadder($browser, self::MEMBER);

        // The first request of a session does one-off work (sign-in bookkeeping) - not the frame's
        $this->frame($browser, '/en/insights/shelf');

        $this->startCountingQueries($browser);
        $shelf = $this->frame($browser, '/en/insights/shelf');
        self::assertResponseIsSuccessful();
        self::assertGreaterThan(0, $shelf->filter('[data-testid="estimate-line"]')->count());

        self::assertQueryCountAtMost($browser, self::SHELF_FRAME_BUDGET, 'the shelf frame on a cache miss');
    }

    /**
     * @return array<string, Crawler> url => frame
     */
    private function everyFrame(KernelBrowser $browser): array
    {
        $frames = [];

        foreach (self::FRAMES as $url => $sections) {
            $frame = $this->frame($browser, $url . ($url === '/en/insights/rating' ? '' : '?period=all'));
            self::assertResponseIsSuccessful($url);

            foreach ($sections as $section) {
                self::assertCount(1, $frame->filter('turbo-frame [data-testid="insights-section-' . $section . '"]'), $section);
                // The shelf section's anchor: "insights-shelf" is the members' shelf filter's select
                self::assertCount(1, $frame->filter('#insights-' . ($section === 'shelf' ? 'try-next' : $section)), $section);
            }

            $frames[$url] = $frame;
        }

        return $frames;
    }

    private function frame(KernelBrowser $browser, string $url, string $frameId = 'insights-frame'): Crawler
    {
        return $browser->request('GET', $url, server: ['HTTP_TURBO_FRAME' => $frameId]);
    }

    private function browser(string $player): KernelBrowser
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, $player);

        return $browser;
    }

    /**
     * The fixture player joins the insights ladder with a named pair (InsightsLadderSeeding::joinInsightsLadder()), the
     * pair/team model fitted (its "How you do together")
     *
     * @param null|callable(Connection): void $beforeRecalculating
     */
    private function joinLadder(KernelBrowser $browser, string $playerId, null|callable $beforeRecalculating = null): void
    {
        $this->joinInsightsLadder($browser, $playerId, self::PAIR_NAME, $beforeRecalculating, fitGroupModel: true);
    }

    private function connection(KernelBrowser $browser): Connection
    {
        return $browser->getContainer()->get(Connection::class);
    }
}
