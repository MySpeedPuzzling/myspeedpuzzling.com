<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller\HomeFeed;

use Doctrine\DBAL\Connection;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\HomeFeedSeeding;
use SpeedPuzzling\Web\Tests\OverridesFeatureFlagEnv;
use SpeedPuzzling\Web\Tests\TestClock;
use SpeedPuzzling\Web\Tests\TestingLogin;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;

/**
 * The puzzle's card on Home (docs/features/puzzle-card.md "On Home"): a puzzle's picture and name open it on every card of the
 * feed, the result, the question and the offer open as before. How high the viewer's box is:
 * PuzzleCardControllerTest::testEveryPageSaysTheShapeOfTheCards()
 */
final class HomeFeedPuzzleCardTest extends WebTestCase
{
    use HomeFeedSeeding;
    use OverridesFeatureFlagEnv;

    private const string VIEWER = PlayerFixture::PLAYER_REGULAR;

    protected function tearDown(): void
    {
        $this->restoreFeatureFlagEnv();

        parent::tearDown();
    }

    public function testThePictureAndTheNameOfAPuzzleOpenItsCardOnEveryCard(): void
    {
        $this->overrideFeatureFlagEnv('FEED_QA', true);
        $browser = self::createClient();
        $container = self::getContainer();
        $database = $container->get(Connection::class);
        /** @var list<string> $puzzles */
        $puzzles = $database->fetchFirstColumn('SELECT id FROM puzzle p WHERE hide_until IS NULL AND NOT EXISTS (SELECT 1 FROM puzzle_solving_time t WHERE t.puzzle_id = p.id) ORDER BY id LIMIT 6');
        [$beaten, $group, $quiet] = $puzzles;
        $database->executeStatement("UPDATE puzzle SET image = 'puzzles/feed-' || id || '.jpg', image_ratio = 1.36");

        self::insertFeedTime($container, self::VIEWER, $beaten, 5000, 60 * 24 * 3);
        self::insertFeedTime($container, PlayerFixture::PLAYER_ADMIN, $beaten, 3000, 200);
        self::insertFeedTime($container, PlayerFixture::PLAYER_WITH_FAVORITES, $quiet, 3100, 400);

        foreach ([PlayerFixture::PLAYER_ADMIN, PlayerFixture::PLAYER_WITH_FAVORITES, PlayerFixture::PLAYER_WITH_STRIPE] as $index => $player) {
            self::insertFeedTime($container, $player, $group, 4000 + $index, 300 + $index);
        }

        // One session of three puzzles: a busy player's card with its rows on the page
        foreach (array_slice($puzzles, 3) as $index => $puzzle) {
            self::insertFeedTime($container, PlayerFixture::PLAYER_WITH_STRIPE, $puzzle, 3500 + $index, 20 + 5 * $index);
        }

        self::backfillHomeFeed($container);
        $question = Uuid::uuid7()->toString();
        $database->executeStatement(
            "INSERT INTO puzzle_qa_entry (id, kind, puzzle_id, player_id, language, content, created_at, routed_at) VALUES (:id, 'question', :puzzle, :player, 'en', 'Is the sky hard?', " . TestClock::SQL_NOW . ', ' . TestClock::SQL_NOW . ')',
            ['id' => $question, 'puzzle' => $quiet, 'player' => PlayerFixture::PLAYER_ADMIN],
        );
        $database->executeStatement('INSERT INTO puzzle_question_ask (question_id, player_id, asked_at, wave) VALUES (:q, :p, ' . TestClock::SQL_NOW . ', 1)', ['q' => $question, 'p' => self::VIEWER]);

        TestingLogin::asPlayer($browser, self::VIEWER);
        $page = $browser->request('GET', '/en/hub');
        self::assertResponseIsSuccessful();
        self::assertCount(1, $page->filter('template#puzzle-card-waiting'));
        $feed = $page->filter('#hf-list');

        // Picture and name, on each of these
        foreach (
            [
            '.hf-card-beat' => $beaten,
            '.hf-card-question' => $quiet,
            '#hf-list > article.hf-card-group:not(.hf-card-busy)' => $group,
            '.hf-card-busy .hf-compact' => null,
            ] as $selector => $puzzle
        ) {
            $card = $feed->filter($selector);
            self::assertGreaterThan(0, $card->count(), $selector);
            $opens = $card->first()->filter('a[data-opens-puzzle-card]')->reduce(static fn (Crawler $link): bool => $puzzle === null || str_ends_with((string) $link->attr('href'), $puzzle));
            self::assertCount(1, $opens->filter('a:has(img)'), $selector . ': the picture');
            self::assertCount(1, $opens->filter('a:not(:has(img))'), $selector . ': the name');
        }

        // The covers: the "+N" one would open the list
        self::assertCount(3, $feed->filter('.hf-card-busy .hf-thumbs a.hf-thumb[data-opens-puzzle-card]'));

        // Every way to a puzzle, but the one in ⋯; and no way to a result, a question or an offer
        $toPuzzles = $feed->filter('a[href*="/en/puzzle/"]:not(.dropdown-item)')->reduce(static fn (Crawler $link): bool => preg_match('~/en/puzzle/[0-9a-f-]{36}(\?|$)~', (string) $link->attr('href')) === 1);
        self::assertGreaterThan(8, $toPuzzles->count());
        self::assertSame([], $toPuzzles->reduce(static fn (Crawler $link): bool => $link->attr('data-opens-puzzle-card') === null)->each(static fn (Crawler $link): string => $link->outerHtml()));
        self::assertCount($toPuzzles->count(), $feed->filter('[data-opens-puzzle-card]'));
        self::assertGreaterThan(0, $feed->filter('.hf-card-link[data-turbo-frame="modal-frame"]')->count());

        // The sentence still reads as one
        self::assertSame('Was faster than you on ' . $this->puzzleName($beaten), trim($feed->filter('.hf-card-beat .hf-beat-line')->text()));

        // The whole offer is the offer's
        $market = $browser->request('GET', '/en/hub?chip=market');
        self::assertGreaterThan(0, $market->filter('.hf-card-listing')->count());
        self::assertCount(0, $market->filter('.hf-card-listing [data-opens-puzzle-card]'));
    }

    /**
     * The sign in the place of a picture opens the card as a picture does - also while the picture waits for its reveal, for the
     * name beside it is no secret then. A secret puzzle has no row, so no sign either, and a private partner stays without an id.
     */
    public function testTheSignInThePlaceOfAPictureOpensTheCardAndTellsNothingHidden(): void
    {
        $this->overrideFeatureFlagEnv('FEED_QA', true);
        $browser = self::createClient();
        $container = self::getContainer();
        $database = $container->get(Connection::class);
        /** @var list<string> $puzzles */
        $puzzles = $database->fetchFirstColumn('SELECT id FROM puzzle p WHERE hide_until IS NULL AND NOT EXISTS (SELECT 1 FROM puzzle_solving_time t WHERE t.puzzle_id = p.id) ORDER BY id LIMIT 4');
        [$without, $waiting, $secret, $pair] = $puzzles;
        $database->executeStatement("UPDATE puzzle SET image = 'puzzles/not-yet-' || id || '.jpg' WHERE id IN (:waiting, :secret)", ['waiting' => $waiting, 'secret' => $secret]);
        $database->executeStatement('UPDATE puzzle SET image = NULL WHERE id IN (:without, :pair)', ['without' => $without, 'pair' => $pair]);

        self::insertFeedTime($container, PlayerFixture::PLAYER_ADMIN, $without, 90000, 700);
        self::insertFeedTime($container, PlayerFixture::PLAYER_WITH_FAVORITES, $waiting, 91000, 500);
        self::insertFeedTime($container, PlayerFixture::PLAYER_REGULAR, $secret, 92000, 300);
        self::insertFeedTime($container, PlayerFixture::PLAYER_ADMIN, $pair, 93000, 100, [PlayerFixture::PLAYER_ADMIN, PlayerFixture::PLAYER_PRIVATE]);
        self::backfillHomeFeed($container);

        $later = TestClock::SQL_NOW . " + INTERVAL '1 day'";
        $database->executeStatement("UPDATE puzzle SET hide_image_until = {$later} WHERE id = :id", ['id' => $waiting]);

        // Blocks nobody and is not on the private partner's allow list
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_WITH_STRIPE);
        $rowOf = static fn (Crawler $page, string $puzzle): Crawler => $page->filter('#hf-list > article.hf-card-row')->reduce(
            static fn (Crawler $card): bool => str_contains($card->html(), $puzzle),
        );
        self::assertCount(1, $rowOf($browser->request('GET', '/en/hub'), $secret), 'Not yet a secret: it has its row');

        $database->executeStatement("UPDATE puzzle SET approved = true, hide_until = {$later} WHERE id = :id", ['id' => $secret]);
        $page = $browser->request('GET', '/en/hub');
        self::assertResponseIsSuccessful();

        foreach (['no picture' => $without, 'a picture that waits' => $waiting, 'with a private partner' => $pair] as $case => $puzzle) {
            $row = $rowOf($page, $puzzle);
            self::assertCount(1, $row, $case);
            $sign = $row->filter('a:has(.hf-line-no-picture)');
            $name = $row->filter('a.hf-puzzle-name');
            self::assertCount(1, $sign, $case);
            self::assertSame($name->attr('href'), $sign->attr('href'), $case);
            self::assertNotNull($sign->attr('data-opens-puzzle-card'), $case);
            self::assertSame($name->attr('data-opens-puzzle-card'), $sign->attr('data-opens-puzzle-card'), $case);
            // The name beside it is the one link for the keyboard and a screen reader, as beside a picture
            self::assertSame(['-1', 'true'], [$sign->attr('tabindex'), $sign->attr('aria-hidden')], $case);
        }

        $html = (string) $browser->getResponse()->getContent();
        self::assertStringNotContainsString('not-yet-', $html, 'A picture shows before its day');
        self::assertStringNotContainsString($secret, $html, 'A secret puzzle has a row or a link');
        self::assertStringNotContainsString(PlayerFixture::PLAYER_PRIVATE, $html, 'The private partner\'s id is in the page');
    }

    private function puzzleName(string $puzzleId): string
    {
        $name = self::getContainer()->get(Connection::class)->fetchOne('SELECT name FROM puzzle WHERE id = :id', ['id' => $puzzleId]);
        self::assertIsString($name);

        return $name;
    }
}
