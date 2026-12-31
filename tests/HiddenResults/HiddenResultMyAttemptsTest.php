<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\HiddenResults;

use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleFixture;
use SpeedPuzzling\Web\Tests\TestingLogin;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;

/**
 * "My attempts" on the puzzle page (docs/features/hidden-results.md §17): a waiting result is its own row there for its
 * tracker (badge, where the time would stand, Edit / Change time / the block) and - read-only - for a registered
 * co-puzzler; nobody else sees a trace of it, and a puzzle a competition keeps secret right now shows no row at all.
 */
final class HiddenResultMyAttemptsTest extends WebTestCase
{
    use HiddenResultScenario;

    private const string PUZZLE = PuzzleFixture::PUZZLE_1500_02;

    private KernelBrowser $browser;

    protected function setUp(): void
    {
        $this->browser = self::createClient();
    }

    public function testTheTrackerSeesItsRowWithTheBadgeAndWhereItWouldStand(): void
    {
        // Faster than every solo time of the puzzle: 1500 pieces in 20 minutes = 75 pieces a minute
        $id = $this->saveHidden(payloadOverrides: ['time' => '00:20:00', 'firstAttempt' => false]);
        $this->viewAs(PlayerFixture::PLAYER_REGULAR);

        $row = $this->rowOf($id);

        self::assertStringContainsString('00:20:00', $row->text());
        self::assertStringContainsString('Hidden until', $row->filter('[data-testid="my-hidden-attempt-badge"]')->text());
        self::assertMatchesRegularExpression('/^Would be #1 of \d+$/', trim($row->filter('[data-testid="my-hidden-attempt-standing"]')->text()));
        // Every action comes back to the puzzle page; Show now and Delete ask first (the native shells too)
        $back = '?return=/en/puzzle/' . self::PUZZLE;
        $links = $row->filter('[data-testid="my-hidden-attempt-actions"] a')->extract(['href']);
        self::assertContains('/en/hidden-results/' . $id . '/edit' . $back, $links);
        self::assertContains('/en/hidden-results/' . $id . '/change-time' . $back, $links);

        $showNow = $row->filter('form[action="/en/hidden-results/' . $id . '/show-now' . $back . '"]');
        self::assertCount(1, $showNow);
        self::assertSame('post', $showNow->attr('method'));
        self::assertStringContainsString('everybody now', (string) $showNow->attr('data-turbo-confirm'));

        $delete = $row->filter('form[action="/en/hidden-results/' . $id . '/delete' . $back . '"]');
        self::assertCount(1, $delete);
        self::assertStringContainsString('never be shown', (string) $delete->attr('data-turbo-confirm'));
        self::assertSame('destructive', $delete->attr('data-native-confirm-style'));
    }

    /**
     * "Would be #1 of 1" over "Nobody has a time yet" said two things at once: against nobody there is no place to tell,
     * and nobody is asked to be the first under their own time. Only they read it - a guest learns nothing of it.
     */
    public function testAloneOnThePuzzleItHasNoPlace(): void
    {
        $puzzleId = self::text($this->db()->fetchOne('SELECT id FROM puzzle p WHERE approved = true AND hide_image_until IS NULL AND NOT EXISTS (SELECT 1 FROM puzzle_solving_time t WHERE t.puzzle_id = p.id) ORDER BY id LIMIT 1'));
        $id = $this->saveHidden(puzzleId: $puzzleId, payloadOverrides: ['firstAttempt' => false]);
        $this->viewAs(PlayerFixture::PLAYER_REGULAR);

        $this->browser->request('GET', '/en/puzzle/' . $puzzleId);
        self::assertResponseIsSuccessful();
        $crawler = $this->browser->getCrawler();
        self::assertCount(1, $crawler->filter('[data-hidden-result-id="' . $id . '"]'));
        self::assertCount(0, $crawler->filter('[data-testid="my-hidden-attempt-standing"]'));
        self::assertStringContainsString('Nobody else has a time yet.', $crawler->filter('[data-testid="be-first-to-solve"]')->text());

        // Hidden together with somebody, it says nothing about the times alone
        $this->db()->executeStatement('DELETE FROM hidden_result WHERE id = :id', ['id' => $id]);
        $code = self::text($this->db()->fetchOne('SELECT code FROM player WHERE id = :id', ['id' => PlayerFixture::PLAYER_WITH_FAVORITES]));
        $this->saveHidden(puzzleId: $puzzleId, payloadOverrides: ['firstAttempt' => false, 'groupPlayers' => ['#' . $code]]);
        $this->browser->request('GET', '/en/puzzle/' . $puzzleId);
        self::assertSame('Nobody has a time yet. Be the first.', trim($this->browser->getCrawler()->filter('[data-testid="be-first-to-solve"]')->text()));

        $this->viewAs(null);
        $this->browser->request('GET', '/en/puzzle/' . $puzzleId);
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('Nobody has a time yet. Be the first.', $this->browser->getCrawler()->filter('[data-testid="be-first-to-solve"]')->text());
    }

    /**
     * The puzzle's card says the same to the tracker and to who is in the result, and nothing to anybody else: an answer of its
     * own for them would tell that a result waits
     */
    public function testThePuzzlesCardTellsOnlyThemThatNobodyElseHasATime(): void
    {
        $puzzleId = self::text($this->db()->fetchOne('SELECT id FROM puzzle p WHERE approved = true AND hide_image_until IS NULL AND NOT EXISTS (SELECT 1 FROM puzzle_solving_time t WHERE t.puzzle_id = p.id) ORDER BY id LIMIT 1'));
        $card = function (null|string $viewer) use ($puzzleId): string {
            $this->viewAs($viewer);
            $this->browser->request('GET', '/en/puzzle-card/' . $puzzleId, server: ['HTTP_TURBO_FRAME' => 'puzzle-card']);
            self::assertResponseIsSuccessful();

            return (string) $this->browser->getResponse()->getContent();
        };
        $others = [null, PlayerFixture::PLAYER_ADMIN, PlayerFixture::PLAYER_PRIVATE];
        $before = array_map($card, $others);
        self::assertStringContainsString('Nobody has a time yet. Be the first.', $card(PlayerFixture::PLAYER_REGULAR));

        $code = self::text($this->db()->fetchOne('SELECT code FROM player WHERE id = :id', ['id' => PlayerFixture::PLAYER_WITH_FAVORITES]));
        $this->saveHidden(puzzleId: $puzzleId, payloadOverrides: ['firstAttempt' => false, 'time' => '00:47:11', 'groupPlayers' => ['#' . $code]]);

        foreach ([PlayerFixture::PLAYER_REGULAR, PlayerFixture::PLAYER_WITH_FAVORITES] as $theirs) {
            self::assertStringContainsString('Nobody else has a time yet.', $card($theirs));
        }

        self::assertSame($before, array_map($card, $others), 'To everybody else the card is the same as before, to the last letter');
    }

    public function testASlowerTimeThanTheOwnBestSaysSo(): void
    {
        $best = $this->db()->fetchAssociative(
            "SELECT player_id, puzzle_id, seconds_to_solve FROM puzzle_solving_time WHERE puzzling_type = 'solo' AND seconds_to_solve IS NOT NULL AND suspicious = false AND player_id = :player ORDER BY seconds_to_solve LIMIT 1",
            ['player' => PlayerFixture::PLAYER_REGULAR],
        );
        self::assertIsArray($best, 'No canary: the player has no solo time.');
        $id = $this->saveHidden(puzzleId: self::text($best['puzzle_id']), payloadOverrides: ['time' => '09:59:00']);
        $this->viewAs(PlayerFixture::PLAYER_REGULAR);

        $this->browser->request('GET', '/en/puzzle/' . self::text($best['puzzle_id']));
        self::assertResponseIsSuccessful();
        $row = $this->browser->getCrawler()->filter('[data-hidden-result-id="' . $id . '"]');
        self::assertCount(1, $row);
        self::assertSame('Your best time stays faster', trim($row->filter('[data-testid="my-hidden-attempt-standing"]')->text()));
    }

    public function testACoPuzzlerSeesItReadOnlyAndNobodyElseSeesAnything(): void
    {
        $code = self::text($this->db()->fetchOne('SELECT code FROM player WHERE id = :id', ['id' => PlayerFixture::PLAYER_WITH_FAVORITES]));
        $id = $this->saveHidden(payloadOverrides: ['time' => '00:47:11', 'groupPlayers' => ['#' . $code]]);

        // A pair result is shown on the default (solo) tab too: the Pair tab may have no public row to open
        $this->viewAs(PlayerFixture::PLAYER_WITH_FAVORITES);
        $row = $this->rowOf($id);
        self::assertStringContainsString('Added by John Doe', $row->text());
        self::assertCount(0, $row->filter('[data-testid="my-hidden-attempt-actions"]'));
        self::assertStringNotContainsString('/edit', (string) $row->html());
        self::assertStringNotContainsString(PlayerFixture::PLAYER_REGULAR, (string) $row->html(), 'No tracker id in the markup.');

        foreach ([null, PlayerFixture::PLAYER_ADMIN, PlayerFixture::PLAYER_PRIVATE] as $viewer) {
            $this->viewAs($viewer);
            $content = $this->page();
            self::assertStringNotContainsString($id, $content, $viewer ?? 'guest');
            self::assertStringNotContainsString('my-hidden-attempt', $content, $viewer ?? 'guest');
            self::assertStringNotContainsString('47:11', $content, $viewer ?? 'guest');
        }
    }

    public function testAPuzzleKeptSecretNowShowsNoRow(): void
    {
        $id = $this->saveHidden();
        // A competition's puzzle whose picture is hidden: the page still opens (only a hidden name answers 404)
        $this->db()->executeStatement(
            "UPDATE puzzle SET hide_image_until = :until, approved = false WHERE id = :id",
            ['until' => $this->clock()->now()->modify('+5 days')->format('Y-m-d H:i:s'), 'id' => self::PUZZLE],
        );
        $this->viewAs(PlayerFixture::PLAYER_REGULAR);

        self::assertStringNotContainsString($id, $this->page());

        // ...while "Hidden for now" keeps it, unnamed
        $this->browser->request('GET', '/en/player-profile/' . PlayerFixture::PLAYER_REGULAR);
        self::assertResponseIsSuccessful();
        self::assertCount(1, $this->browser->getCrawler()->filter('[data-testid="hidden-result-row"][data-hidden-result-id="' . $id . '"]'));
    }

    private function viewAs(null|string $playerId): void
    {
        $this->browser->getCookieJar()->clear();
        $this->browser->restart();

        if ($playerId !== null) {
            TestingLogin::asPlayer($this->browser, $playerId);
        }
    }

    private function page(): string
    {
        $this->browser->request('GET', '/en/puzzle/' . self::PUZZLE);
        self::assertResponseIsSuccessful();

        return (string) $this->browser->getResponse()->getContent();
    }

    private function rowOf(string $id): Crawler
    {
        $this->page();
        $row = $this->browser->getCrawler()->filter('[data-testid="my-hidden-attempt"][data-hidden-result-id="' . $id . '"]');
        self::assertCount(1, $row, 'The row is in "My attempts".');

        return $row;
    }
}
