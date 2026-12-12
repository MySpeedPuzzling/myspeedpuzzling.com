<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller\PuzzleQa;

use Doctrine\DBAL\Connection;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Tests\DataFixtures\CompetitionRoundFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleFixture;
use SpeedPuzzling\Web\Tests\HomeFeedSeeding;
use SpeedPuzzling\Web\Tests\OverridesFeatureFlagEnv;
use SpeedPuzzling\Web\Tests\TestClock;
use SpeedPuzzling\Web\Tests\TestingLogin;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * "Your questions and tips" (`puzzle_qa_mine`, docs/features/home-feed/phase-5-puzzle-qa.md "Your questions and tips",
 * D-mine) and the `private_profile_help` variant (D-private-help): the player's own entries with Delete, never anybody
 * else's; "Asked to you" = the feed card's rows over 30 days - a blocked asker (either way) left out, a private asker
 * "Hidden Puzzler"; a secret puzzle's entries left out; a guest sent to sign in; dark = 404.
 *
 * PLAYER_WITH_STRIPE is a member who solved PUZZLE_1000_02 (fixtures).
 */
final class MyPuzzleQaTest extends WebTestCase
{
    use HomeFeedSeeding;
    use OverridesFeatureFlagEnv;

    private const string PUZZLE = PuzzleFixture::PUZZLE_1000_02;
    private const string ME = PlayerFixture::PLAYER_WITH_STRIPE;
    private const string URL = '/en/my-questions';

    private KernelBrowser $browser;

    protected function setUp(): void
    {
        $this->overrideFeatureFlagEnv('FEED_QA', true);
        $this->browser = self::createClient();
    }

    protected function tearDown(): void
    {
        $this->restoreFeatureFlagEnv();

        parent::tearDown();
    }

    public function testTheOwnerSeesTheirEntriesAndDeletesThemFromThePage(): void
    {
        $othersQuestion = $this->seed('question', PlayerFixture::PLAYER_ADMIN, 'The question I answered?');
        $question = $this->seed('question', self::ME, 'My own question?', null, '3 minutes');
        $answer = $this->seed('answer', self::ME, 'My own answer.', $othersQuestion, '2 minutes');
        $tip = $this->seed('tip', self::ME, 'My own tip.', null, '1 minute');
        $this->seed('tip', PlayerFixture::PLAYER_REGULAR, 'Another player tip.');
        $this->seed('answer', PlayerFixture::PLAYER_REGULAR, 'Another player answer.', $question);

        TestingLogin::asPlayer($this->browser, self::ME);
        $crawler = $this->browser->request('GET', self::URL);
        self::assertResponseIsSuccessful();
        $response = $this->browser->getResponse();
        self::assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));
        self::assertStringContainsString('private', (string) $response->headers->get('Cache-Control'));
        self::assertSame('noindex', $response->headers->get('X-Robots-Tag'));
        self::assertCount(1, $crawler->filter('meta[name="robots"][content="noindex, follow"]'));

        // Own entries, newest first; the own question carries its answer count - never anybody else's words, never the
        // question behind an own answer
        $own = $crawler->filter('.qa-mine-own')->each(static fn ($row): string => (string) $row->attr('id'));
        self::assertSame(['qa-mine-' . $tip, 'qa-mine-' . $answer, 'qa-mine-' . $question], $own);
        $content = (string) $response->getContent();
        self::assertStringContainsString('My own question?', $content);
        self::assertStringContainsString('My own answer.', $content);
        self::assertStringContainsString('My own tip.', $content);
        self::assertStringContainsString('1 answer', $crawler->filter('#qa-mine-' . $question)->text());
        self::assertStringNotContainsString('Another player tip.', $content);
        self::assertStringNotContainsString('Another player answer.', $content);
        self::assertStringNotContainsString('The question I answered?', $content);

        // Delete from the page: back to the page whatever the kind (Turbo asks for a stream on every form submit)
        foreach ([$tip, $question] as $entry) {
            $this->browser->request('POST', '/en/puzzle-qa/' . $entry . '/delete', ['_token' => 'csrf-token', 'from' => 'mine', 'return' => self::URL], server: [
                'HTTP_ACCEPT' => 'text/vnd.turbo-stream.html, text/html',
                'HTTP_ORIGIN' => 'http://localhost',
            ]);
            self::assertResponseRedirects(self::URL, 303);
            self::assertSame('author', $this->db()->fetchOne('SELECT deleted_by FROM puzzle_qa_entry WHERE id = :id', ['id' => $entry]));
        }

        $crawler = $this->browser->request('GET', self::URL);
        self::assertSame(['qa-mine-' . $answer], $crawler->filter('.qa-mine-own')->each(static fn ($row): string => (string) $row->attr('id')));

        // Another player sees none of it on their own page
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_REGULAR);
        $this->browser->request('GET', self::URL);
        $content = (string) $this->browser->getResponse()->getContent();
        self::assertStringContainsString('Another player tip.', $content, 'their own tip - no canary otherwise');
        self::assertStringNotContainsString('My own answer.', $content);
    }

    public function testOwnEntriesArePagedTwentyAtATime(): void
    {
        $question = $this->seed('question', PlayerFixture::PLAYER_ADMIN, 'Paged question?');

        for ($i = 1; $i <= 21; $i++) {
            $this->seed('answer', self::ME, 'Paged answer ' . $i, $question, $i . ' minutes');
        }

        TestingLogin::asPlayer($this->browser, self::ME);
        $crawler = $this->browser->request('GET', self::URL);
        self::assertCount(20, $crawler->filter('.qa-mine-own'));
        self::assertCount(1, $crawler->filter('a[href="' . self::URL . '?offset=20"]'));
        self::assertStringNotContainsString('Paged answer 21<', (string) $this->browser->getResponse()->getContent());

        // The continuation shows only the part it continues
        $crawler = $this->browser->request('GET', self::URL . '?offset=20');
        self::assertResponseIsSuccessful();
        self::assertCount(1, $crawler->filter('.qa-mine-own'));
        self::assertStringContainsString('Paged answer 21', $crawler->filter('.qa-mine-own')->text());
        self::assertCount(0, $crawler->filter('#qa-mine-asked'));
    }

    public function testAskedToYouKeepsTheCardsRulesOver30Days(): void
    {
        $older = $this->seedAsk(PlayerFixture::PLAYER_ADMIN, 'Asked 20 days ago?', '20 days');
        $recent = $this->seedAsk(PlayerFixture::PLAYER_REGULAR, 'Asked 2 days ago?', '2 days');
        $private = $this->seedAsk(PlayerFixture::PLAYER_PRIVATE, 'Asked by a private player?', '1 day');
        $this->seedAsk(PlayerFixture::PLAYER_WITH_FAVORITES, 'Asked 40 days ago?', '40 days');

        TestingLogin::asPlayer($this->browser, self::ME);
        $crawler = $this->browser->request('GET', self::URL);
        self::assertResponseIsSuccessful();
        $asked = $crawler->filter('.qa-mine-asked')->each(static fn ($row): string => (string) $row->attr('id'));
        // Newest first; past the card's 14 days, never past 30
        self::assertSame(['qa-asked-' . $private, 'qa-asked-' . $recent, 'qa-asked-' . $older], $asked);
        $content = (string) $this->browser->getResponse()->getContent();
        self::assertStringNotContainsString('Asked 40 days ago?', $content);

        // The private asker: Hidden Puzzler, nothing that re-identifies her
        $row = $crawler->filter('#qa-asked-' . $private);
        self::assertStringContainsString('Hidden Puzzler', $row->text());
        self::assertStringNotContainsString(PlayerFixture::PLAYER_PRIVATE, $content);
        self::assertStringNotContainsString('Jane Smith', $content);
        self::assertStringNotContainsStringIgnoringCase('player2', $content);
        self::assertStringContainsString(PlayerFixture::PLAYER_REGULAR_NAME, $crawler->filter('#qa-asked-' . $recent)->text(), 'a public asker is named');

        // A block either way takes the ask away: the asker blocks the receiver, the receiver blocks an asker
        $this->block(PlayerFixture::PLAYER_REGULAR, self::ME);
        $this->block(self::ME, PlayerFixture::PLAYER_ADMIN);
        $crawler = $this->browser->request('GET', self::URL);
        self::assertSame(['qa-asked-' . $private], $crawler->filter('.qa-mine-asked')->each(static fn ($row): string => (string) $row->attr('id')));
        $content = (string) $this->browser->getResponse()->getContent();
        self::assertStringNotContainsString('Asked 2 days ago?', $content);
        self::assertStringNotContainsString('Asked 20 days ago?', $content);
        self::assertStringNotContainsString(PlayerFixture::PLAYER_REGULAR_NAME, $content);
    }

    /**
     * The feed mutes ("Hide this puzzler" on a card) are read inside the statement - written here through the card's own
     * route, so the ids are stored exactly as production stores them
     */
    public function testAnAskerMutedInTheFeedLeavesAskedToYou(): void
    {
        $muted = $this->seedAsk(PlayerFixture::PLAYER_REGULAR, 'Asked by a muted player?', '2 days');
        $other = $this->seedAsk(PlayerFixture::PLAYER_ADMIN, 'Asked by somebody else?', '3 days');
        self::seedHomeFeed(self::getContainer(), [PlayerFixture::PLAYER_REGULAR]);
        $eventId = $this->db()->fetchOne("SELECT id::text FROM feed_event WHERE actor_id = :actor AND kind = 'finish' LIMIT 1", ['actor' => PlayerFixture::PLAYER_REGULAR]);
        self::assertIsString($eventId);

        TestingLogin::asPlayer($this->browser, self::ME);
        $crawler = $this->browser->request('GET', self::URL);
        self::assertSame(['qa-asked-' . $muted, 'qa-asked-' . $other], $crawler->filter('.qa-mine-asked')->each(static fn ($row): string => (string) $row->attr('id')), 'both before the mute - no canary otherwise');

        $this->browser->request('POST', '/en/hub/feed/hide', ['_token' => 'csrf-token', 'event' => $eventId, 'card' => 'feed-card-' . $eventId, 'name' => 'John'], server: ['HTTP_ORIGIN' => 'http://localhost']);
        $hidden = $this->db()->fetchOne('SELECT hidden_player_ids::text FROM feed_settings WHERE player_id = :p', ['p' => self::ME]);
        self::assertIsString($hidden, 'not muted - no canary');
        self::assertStringContainsString(PlayerFixture::PLAYER_REGULAR, $hidden, 'not muted - no canary');

        $crawler = $this->browser->request('GET', self::URL);
        self::assertSame(['qa-asked-' . $other], $crawler->filter('.qa-mine-asked')->each(static fn ($row): string => (string) $row->attr('id')));
    }

    public function testAnAnsweredOrDismissedAskLeavesAskedToYou(): void
    {
        $answered = $this->seedAsk(PlayerFixture::PLAYER_ADMIN, 'Answered by me?', '3 days');
        $dismissed = $this->seedAsk(PlayerFixture::PLAYER_REGULAR, 'Not now?', '3 days');
        $this->seed('answer', self::ME, 'Here is how.', $answered);
        $this->db()->executeStatement('UPDATE puzzle_question_ask SET dismissed_at = ' . TestClock::SQL_NOW . ' WHERE question_id = :q', ['q' => $dismissed]);

        TestingLogin::asPlayer($this->browser, self::ME);
        $crawler = $this->browser->request('GET', self::URL);
        self::assertCount(0, $crawler->filter('.qa-mine-asked'));
        self::assertStringContainsString('No questions are waiting for you right now.', $crawler->filter('#qa-mine-asked')->ancestors()->first()->text());
    }

    public function testASecretPuzzlesEntriesAreLeftOut(): void
    {
        $this->seed('tip', self::ME, 'Tip on a puzzle that turns secret.');
        $this->seedAsk(PlayerFixture::PLAYER_ADMIN, 'Asked about a puzzle that turns secret?', '1 day');

        TestingLogin::asPlayer($this->browser, self::ME);
        $this->browser->request('GET', self::URL);
        $content = (string) $this->browser->getResponse()->getContent();
        self::assertStringContainsString('Tip on a puzzle that turns secret.', $content, 'no canary without the open puzzle');
        self::assertStringContainsString('Asked about a puzzle that turns secret?', $content, 'no canary without the open puzzle');

        $this->db()->executeStatement('UPDATE puzzle SET hide_until = ' . TestClock::SQL_NOW . " + INTERVAL '5 days' WHERE id = :id", ['id' => self::PUZZLE]);
        $this->db()->executeStatement(
            "INSERT INTO competition_round_puzzle (id, round_id, puzzle_id, unboxed, hide_until_round_starts, reveal_mode, hides_everywhere) VALUES (:id, :round, :puzzle, false, true, 'manual', true)",
            ['id' => Uuid::uuid7()->toString(), 'round' => CompetitionRoundFixture::ROUND_CZECH_FINAL, 'puzzle' => self::PUZZLE],
        );

        $this->browser->request('GET', self::URL);
        self::assertResponseIsSuccessful();
        $content = (string) $this->browser->getResponse()->getContent();
        self::assertStringNotContainsString('Tip on a puzzle that turns secret.', $content);
        self::assertStringNotContainsString('Asked about a puzzle that turns secret?', $content);
    }

    public function testAGuestIsSentToSignIn(): void
    {
        $this->browser->request('GET', self::URL);

        self::assertResponseRedirects();
        self::assertStringContainsString('/login', (string) $this->browser->getResponse()->headers->get('Location'));
    }

    public function testItIsDarkWhileTheFlagIsOff(): void
    {
        $this->overrideFeatureFlagEnv('FEED_QA', false);
        TestingLogin::asPlayer($this->browser, self::ME);

        $this->browser->request('GET', self::URL);
        self::assertResponseStatusCodeSame(404);

        $crawler = $this->browser->request('GET', '/en/edit-profile');
        self::assertResponseIsSuccessful();
        self::assertCount(0, $crawler->filter('[data-testid="edit-profile-my-questions"]'));
        self::assertCount(0, $crawler->filter('[data-testid="edit-profile-my-questions-help"]'));

        $crawler = $this->browser->request('GET', '/en/hub/feed/settings');
        self::assertResponseIsSuccessful();
        self::assertCount(0, $crawler->filter('[data-testid="feed-settings-my-questions"]'));
    }

    public function testEditProfileAndCustomizeFeedLinkThePage(): void
    {
        TestingLogin::asPlayer($this->browser, self::ME);
        $crawler = $this->browser->request('GET', '/en/edit-profile');
        self::assertResponseIsSuccessful();

        self::assertSame(self::URL, $crawler->filter('[data-testid="edit-profile-my-questions"]')->attr('href'));
        $help = $crawler->filter('[data-testid="edit-profile-my-questions-help"]');
        self::assertSame(self::URL, $help->attr('href'));
        self::assertStringContainsString('at most two a week.', $help->ancestors()->first()->text(), 'the link ends the switch\'s help');
        self::assertCount(1, $crawler->filter('label:contains("Ask me about puzzles I solved")'), 'the label is still translated');

        // Customize feed: under the "Questions for you" row, outside its label
        $crawler = $this->browser->request('GET', '/en/hub/feed/settings');
        self::assertResponseIsSuccessful();
        $link = $crawler->filter('[data-testid="feed-settings-my-questions"]');
        self::assertSame(self::URL, $link->attr('href'));
        self::assertCount(0, $crawler->filter('label [data-testid="feed-settings-my-questions"]'));
    }

    public function testThePrivateProfileHelpNamesQaOnlyWhileItIsShown(): void
    {
        TestingLogin::asPlayer($this->browser, self::ME);

        $this->browser->request('GET', '/en/edit-profile');
        self::assertResponseIsSuccessful();
        $content = (string) $this->browser->getResponse()->getContent();
        self::assertStringContainsString('Your comments, questions, answers and tips are shown as Hidden Puzzler too.', $content);

        $this->overrideFeatureFlagEnv('FEED_QA', false);
        $this->browser->request('GET', '/en/edit-profile');
        self::assertResponseIsSuccessful();
        $content = (string) $this->browser->getResponse()->getContent();
        self::assertStringContainsString('Your times are shown anonymously, as a Hidden Puzzler', $content, 'the member sees the visibility form - no canary otherwise');
        self::assertStringNotContainsString('questions, answers and tips', $content);
    }

    private function seed(string $kind, string $playerId, string $text, null|string $questionId = null, string $ago = '0 minutes'): string
    {
        $id = $this->db()->fetchOne(
            'INSERT INTO puzzle_qa_entry (id, kind, puzzle_id, player_id, question_id, language, content, created_at, routed_at) VALUES (gen_uuid_v7(), :kind, :puzzle, :player, :question, \'en\', :text, ' . TestClock::SQL_NOW . ' - CAST(:ago AS INTERVAL), ' . TestClock::SQL_NOW . ') RETURNING id::text',
            ['kind' => $kind, 'puzzle' => self::PUZZLE, 'player' => $playerId, 'question' => $questionId, 'text' => $text, 'ago' => $ago],
        );
        self::assertIsString($id);

        return $id;
    }

    /**
     * A question by `$askerId`, routed to ME `$ago`
     */
    private function seedAsk(string $askerId, string $text, string $ago): string
    {
        $question = $this->seed('question', $askerId, $text, null, $ago);
        $this->db()->executeStatement(
            'INSERT INTO puzzle_question_ask (question_id, player_id, asked_at, wave) VALUES (:q, :p, ' . TestClock::SQL_NOW . ' - CAST(:ago AS INTERVAL), 1)',
            ['q' => $question, 'p' => self::ME, 'ago' => $ago],
        );

        return $question;
    }

    private function block(string $blocker, string $blocked): void
    {
        $this->db()->executeStatement(
            "INSERT INTO user_block (id, blocker_id, blocked_id, blocked_at, source) VALUES (gen_uuid_v7(), :blocker, :blocked, " . TestClock::SQL_NOW . ", 'self')",
            ['blocker' => $blocker, 'blocked' => $blocked],
        );
    }

    private function db(): Connection
    {
        return self::getContainer()->get(Connection::class);
    }
}
