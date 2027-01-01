<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller\PuzzleQa;

use Doctrine\DBAL\Connection;
use SpeedPuzzling\Web\Query\GetPuzzleQa;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleSolvingTimeFixture;
use SpeedPuzzling\Web\Tests\OverridesFeatureFlagEnv;
use SpeedPuzzling\Web\Tests\TestClock;
use SpeedPuzzling\Web\Tests\TestingLogin;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * Puzzle Q&A end to end (docs/features/home-feed/phase-5-puzzle-qa.md): a question routed to the players who solved the
 * puzzle at ask time (wave 1 runs in the request), answered, marked helpful, its bell rows; tips only after a solve, one
 * per player; the puzzle page's section for a player, the guest's count line, nothing while dark; edit windows, delete,
 * admin remove; blocks and private players on the page.
 *
 * PUZZLE_1000_02 is solved by PLAYER_REGULAR, PLAYER_PRIVATE and PLAYER_WITH_STRIPE (fixtures, all within 60 days).
 */
final class PuzzleQaTest extends WebTestCase
{
    use OverridesFeatureFlagEnv;

    private const string PUZZLE = PuzzleFixture::PUZZLE_1000_02;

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

    public function testAQuestionReachesTheSolversAndTheirAnswersReachTheAsker(): void
    {
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_REGULAR);
        $this->post('/en/puzzle/' . self::PUZZLE . '/questions/ask', ['text' => 'Are the sky pieces all the same shape?', 'language' => 'en']);
        self::assertResponseStatusCodeSame(303);

        $question = $this->db()->fetchAssociative("SELECT id::text AS id, routed_at, language FROM puzzle_qa_entry WHERE kind = 'question' AND player_id = :p", ['p' => PlayerFixture::PLAYER_REGULAR]);
        self::assertIsArray($question);
        $questionId = self::asText($question['id']);
        self::assertNotNull($question['routed_at'], 'wave 1 ran in the request');
        self::assertSame('en', $question['language']);

        // The solvers, never the asker - and never across a block (PLAYER_REGULAR blocks PLAYER_PRIVATE, fixtures)
        $asked = $this->db()->fetchFirstColumn('SELECT player_id::text FROM puzzle_question_ask WHERE question_id = :q ORDER BY player_id', ['q' => $questionId]);
        self::assertSame([PlayerFixture::PLAYER_WITH_STRIPE], $asked);
        self::assertSame(1, $this->notifications('PuzzleQuestionAsked'));

        // The asker's page says it was sent - never to whom, never how many
        $this->browser->request('GET', '/en/puzzle/' . self::PUZZLE);
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('#puzzle-qa', 'Are the sky pieces all the same shape?');
        self::assertSelectorTextContains('#puzzle-qa', 'Sent to puzzlers who solved it');

        // A second unanswered question on the same puzzle is refused
        $this->post('/en/puzzle/' . self::PUZZLE . '/questions/ask', ['text' => 'And another one?', 'language' => 'en']);
        self::assertResponseStatusCodeSame(422);

        // A solver answers - the asker gets one row, reopened by the next answer
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_WITH_STRIPE);
        $this->post('/en/puzzle-qa/' . $questionId . '/answer', ['text' => 'Yes - sort them by the knobs.']);
        self::assertResponseStatusCodeSame(303);
        self::assertSame(1, $this->notifications('PuzzleQuestionAnswered'));

        $answer = $this->db()->fetchAssociative("SELECT id::text AS id, language, puzzle_id::text AS puzzle_id FROM puzzle_qa_entry WHERE kind = 'answer'");
        self::assertIsArray($answer);
        $answerId = self::asText($answer['id']);
        self::assertSame('en', $answer['language'], 'an answer takes the question\'s language');
        self::assertSame(self::PUZZLE, $answer['puzzle_id']);

        $this->browser->request('GET', '/en/puzzle/' . self::PUZZLE . '/questions/' . $questionId);
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('.qa-question-body', 'Yes - sort them by the knobs.');
        self::assertSelectorTextContains('.qa-question-body', 'Solved it');

        // The asker cannot answer their own question; their question is frozen now
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_REGULAR);
        $this->post('/en/puzzle-qa/' . $questionId . '/answer', ['text' => 'Me too']);
        self::assertResponseStatusCodeSame(404);
        $this->post('/en/puzzle-qa/' . $questionId . '/edit', ['text' => 'Changed after an answer', 'language' => 'en']);
        self::assertResponseStatusCodeSame(422);

        // The bell names the answerer
        $this->browser->request('GET', '/en/notifications');
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('answered your question about', (string) $this->browser->getResponse()->getContent());

        // The asker's "This helped" thanks the answer's author once, in-app only
        $this->post('/en/puzzle-qa/' . $answerId . '/helpful', ['on' => '1']);
        self::assertSame(1, $this->notifications('PuzzleAnswerHelpful'));
        self::assertSame(1, self::asInt($this->db()->fetchOne('SELECT COUNT(*) FROM puzzle_qa_helpful WHERE entry_id = :e', ['e' => $answerId])));

        // ... and the asker may ask again
        $this->post('/en/puzzle/' . self::PUZZLE . '/questions/ask', ['text' => 'Which corner first?', 'language' => 'en']);
        self::assertResponseStatusCodeSame(303);
    }

    public function testHelpfulIsNeverOnOnesOwnEntryNorOnAQuestion(): void
    {
        $tip = $this->seed('tip', PlayerFixture::PLAYER_REGULAR, 'Start with the border.');
        $question = $this->seed('question', PlayerFixture::PLAYER_PRIVATE, 'Hard?');

        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_REGULAR);
        $this->post('/en/puzzle-qa/' . $tip . '/helpful', ['on' => '1']);
        $this->post('/en/puzzle-qa/' . $question . '/helpful', ['on' => '1']);

        self::assertSame(0, self::asInt($this->db()->fetchOne('SELECT COUNT(*) FROM puzzle_qa_helpful')));

        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_WITH_STRIPE);
        $this->post('/en/puzzle-qa/' . $tip . '/helpful', ['on' => '1']);
        self::assertSame(1, self::asInt($this->db()->fetchOne('SELECT COUNT(*) FROM puzzle_qa_helpful')));
        $this->post('/en/puzzle-qa/' . $tip . '/helpful', ['on' => '0']);
        self::assertSame(0, self::asInt($this->db()->fetchOne('SELECT COUNT(*) FROM puzzle_qa_helpful')), 'a toggle');
    }

    /**
     * The Q&A page has no section to morph, only the tip's row: "Helpful" and an edited text must show there at once
     */
    public function testAChangedTipShowsAtOnceOnTheQaPage(): void
    {
        $tip = $this->seed('tip', PlayerFixture::PLAYER_REGULAR, 'Start with the border.');
        $row = ".qa-page #qa-entry-{$tip}";
        $changed = ['HTTP_ORIGIN' => 'http://localhost', 'HTTP_ACCEPT' => 'text/vnd.turbo-stream.html, text/html'];

        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_WITH_STRIPE);
        self::assertCount(1, $this->browser->request('GET', '/en/puzzle/' . self::PUZZLE . '/tips-and-questions?kind=tips')->filter($row));
        self::assertCount(0, $this->browser->request('GET', '/en/puzzle/' . self::PUZZLE)->filter($row), 'the puzzle page has the tip in its section');

        foreach (['1' => 'true', '0' => 'false'] as $on => $pressed) {
            $stream = $this->browser->request('POST', '/en/puzzle-qa/' . $tip . '/helpful', ['_token' => 'csrf-token', 'on' => (string) $on], server: $changed);
            self::assertResponseIsSuccessful();
            self::assertSame($pressed, $stream->filter("turbo-stream[targets=\"{$row}\"] #qa-helpful-{$tip}")->attr('aria-pressed'));
        }

        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_REGULAR);

        foreach (['/en/puzzle-qa/' . $tip . '/edit' => 'Start with the sky.', '/en/puzzle/' . self::PUZZLE . '/tip' => 'Start with the sea.'] as $form => $text) {
            $stream = $this->browser->request('POST', $form, ['_token' => 'csrf-token', 'text' => $text, 'language' => 'en'], server: [...$changed, 'HTTP_TURBO_FRAME' => 'modal-frame']);
            self::assertResponseIsSuccessful();
            self::assertSame($text, $stream->filter("turbo-stream[targets=\"{$row}\"] .qa-text")->text());
        }
    }

    public function testATipNeedsASolveAndAPlayerHasOne(): void
    {
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_WITH_FAVORITES);
        $this->post('/en/puzzle/' . self::PUZZLE . '/tip', ['text' => 'Easy one', 'language' => 'en']);
        self::assertResponseStatusCodeSame(422);
        self::assertStringContainsString('Only players who solved this puzzle can leave a tip.', (string) $this->browser->getResponse()->getContent());

        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_REGULAR);
        $this->post('/en/puzzle/' . self::PUZZLE . '/tip', ['text' => 'Do the frame first.', 'language' => 'de']);
        self::assertResponseStatusCodeSame(303);
        $this->post('/en/puzzle/' . self::PUZZLE . '/tip', ['text' => 'Do the windows first.', 'language' => 'en']);
        self::assertResponseStatusCodeSame(303);

        $tips = $this->db()->fetchAllAssociative("SELECT content, language, edited_at FROM puzzle_qa_entry WHERE kind = 'tip' AND player_id = :p", ['p' => PlayerFixture::PLAYER_REGULAR]);
        self::assertCount(1, $tips, 'a second tip changes the first');
        self::assertSame('Do the windows first.', $tips[0]['content']);
        self::assertSame('en', $tips[0]['language']);
        self::assertNotNull($tips[0]['edited_at']);
    }

    /**
     * Words not sent yet stay on the device (assets/kept_words.js), per puzzle and kind or per question - never over a
     * saved text
     */
    public function testTheFormsKeepTheirWords(): void
    {
        $question = $this->seed('question', PlayerFixture::PLAYER_REGULAR, 'Hard?');
        $puzzle = '/en/puzzle/' . self::PUZZLE;
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_WITH_STRIPE);

        $places = [
            $puzzle . '/questions/ask' => 'qa-question-' . self::PUZZLE,
            $puzzle . '/tip' => 'qa-tip-' . self::PUZZLE,
            $puzzle . '/questions/' . $question => 'qa-answer-' . $question,
        ];

        foreach ($places as $address => $place) {
            $field = $this->browser->request('GET', $address)->filter('textarea[data-controller="kept-words"]');

            self::assertCount(1, $field, $address);
            self::assertSame($place, $field->attr('data-kept-words-place-value'));
            self::assertSame(PlayerFixture::PLAYER_WITH_STRIPE, $field->attr('data-kept-words-player-value'));
            self::assertStringContainsString('kept-words:back->puzzle-qa-form#update', (string) $field->attr('data-action'));
        }

        $tip = $this->seed('tip', PlayerFixture::PLAYER_WITH_STRIPE, 'Start with the border.');

        foreach ([$puzzle . '/tip', '/en/puzzle-qa/' . $tip . '/edit'] as $address) {
            $field = $this->browser->request('GET', $address)->filter('#qa-form-text');

            self::assertSame('Start with the border.', $field->text());
            self::assertNull($field->attr('data-controller'), $address);
        }
    }

    /**
     * Over a saved text leaving asks "Leave without saving?", on the page of the apps and in the window; a form that starts
     * empty keeps its words and asks nothing (docs/design-system/windows.md "Leaving with something not saved")
     */
    public function testOnlyEditingAsksBeforeLeaving(): void
    {
        $question = $this->seed('question', PlayerFixture::PLAYER_REGULAR, 'Hard?');
        $puzzle = '/en/puzzle/' . self::PUZZLE;
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_WITH_STRIPE);
        $window = ['HTTP_TURBO_FRAME' => 'modal-frame'];

        foreach (['/questions/ask', '/tip', '/questions/' . $question] as $form) {
            self::assertCount(0, $this->browser->request('GET', $puzzle . $form)->filter('[data-controller~="leave-question"]'), $form);
            self::assertCount(0, $this->browser->request('GET', $puzzle . $form, server: $window)->filter('[data-controller~="leave-question"]'), $form . ', the window');
        }

        $edit = '/en/puzzle-qa/' . $this->seed('tip', PlayerFixture::PLAYER_WITH_STRIPE, 'Start with the border.') . '/edit';
        $asks = '[data-controller~="leave-question"]:not([data-leave-question-refused-value]) ';

        foreach ([$edit, $puzzle . '/tip'] as $form) {
            $page = $this->browser->request('GET', $form);
            self::assertCount(1, $page->filter($asks . '#qa-form-text'), $form);
            self::assertStringContainsString('Leave without saving?', $page->filter($asks . 'template')->html(), $form);
            self::assertCount(1, $this->browser->request('GET', $form, server: $window)->filter('#modal-frame > [data-modal-size][data-controller="leave-question"] #qa-form-text'), $form . ', the window');
        }

        $refused = $this->browser->request('POST', $edit, ['text' => '', 'language' => 'en', '_token' => $this->browser->request('GET', $edit)->filter('input[name="_token"]')->attr('value')]);
        self::assertCount(1, $refused->filter('[data-leave-question-refused-value="true"] #qa-form-text'), 'Not saved: leaving asks');
    }

    public function testATextTooLongIsRefusedWithTheTextKept(): void
    {
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_REGULAR);
        $long = str_repeat('a', 281);
        $this->post('/en/puzzle/' . self::PUZZLE . '/tip', ['text' => $long, 'language' => 'en']);

        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('#qa-form-error', 'That is too long');
        self::assertSelectorExists('#qa-form-text[aria-invalid="true"]');
        self::assertStringContainsString('at most 280 characters', (string) $this->browser->getResponse()->getContent());
        self::assertSame(0, self::asInt($this->db()->fetchOne("SELECT COUNT(*) FROM puzzle_qa_entry WHERE kind = 'tip'")));
    }

    /**
     * The guest view (docs/features/home-feed/phase-5-puzzle-qa.md "As built: the guest view"): tips and answered
     * questions with their answers, anonymous; an unanswered question, a private author's entry, a question whose only
     * answer is private and a private asker's question are left out entirely - not masked
     */
    public function testAGuestReadsTipsAndAnsweredQuestionsAnonymously(): void
    {
        $tip = $this->seed('tip', PlayerFixture::PLAYER_REGULAR, 'Public tip text.');
        $this->db()->executeStatement('INSERT INTO puzzle_qa_helpful (entry_id, player_id, created_at) VALUES (:e, :p, ' . TestClock::SQL_NOW . ')', ['e' => $tip, 'p' => PlayerFixture::PLAYER_ADMIN]);
        $this->seed('tip', PlayerFixture::PLAYER_PRIVATE, 'Private tip text.');
        $answered = $this->seed('question', PlayerFixture::PLAYER_ADMIN, 'Answered question text?');
        // PLAYER_WITH_STRIPE solved the puzzle ("a puzzler who solved it"), PLAYER_WITH_FAVORITES did not
        $this->seedAnswer($answered, PlayerFixture::PLAYER_WITH_STRIPE, '10 minutes', 'Answer by a solver.');
        $this->seedAnswer($answered, PlayerFixture::PLAYER_WITH_FAVORITES, '5 minutes', 'Answer by somebody else.');
        $this->seedAnswer($answered, PlayerFixture::PLAYER_PRIVATE, '4 minutes', 'Private answer text.');
        $unanswered = $this->seed('question', PlayerFixture::PLAYER_REGULAR, 'Unanswered question text?');
        $onlyPrivate = $this->seed('question', PlayerFixture::PLAYER_WITH_STRIPE, 'Only a private answer text?');
        $this->seedAnswer($onlyPrivate, PlayerFixture::PLAYER_PRIVATE, '3 minutes', 'Private only answer.');
        $privateAsker = $this->seed('question', PlayerFixture::PLAYER_PRIVATE, 'Private asker question text?');
        $this->seedAnswer($privateAsker, PlayerFixture::PLAYER_WITH_STRIPE, '2 minutes', 'Answer under a private question.');

        $crawler = $this->browser->request('GET', '/en/puzzle/' . self::PUZZLE);
        self::assertResponseIsSuccessful();

        $section = $crawler->filter('#puzzle-qa');
        self::assertCount(1, $section);
        $text = $section->text();
        self::assertStringContainsString('Public tip text.', $text);
        self::assertStringContainsString('1 found it helpful', $text);
        self::assertStringContainsString('Answered question text?', $text);
        self::assertStringContainsString('2 answers', $text, 'answers a guest is shown - never the private one');
        self::assertStringContainsString('A puzzler asks', $text);
        self::assertStringContainsString('Sign in to ask a question, answer or add your tip', $text);
        self::assertSame('nofollow', $section->filter('.qa-guest-line a')->attr('rel'));
        foreach (['Private tip text.', 'Unanswered question text?', 'Only a private answer text?', 'Private asker question text?', 'Hidden Puzzler'] as $absent) {
            self::assertStringNotContainsString($absent, $text);
        }
        $this->assertAnonymous($section->html(), 'the section');
        self::assertCount(0, $section->filter('img'), 'no avatar - the puzzle\'s own picture stays the preview candidate');
        self::assertCount(0, $section->filter('script[type="application/ld+json"]'), 'no structured data');

        // The chip counts what a guest is shown
        self::assertSame('Tips and questions 2', $crawler->filter('.qa-chip-label-' . self::PUZZLE)->text());

        // The question page: the answers anonymous, the solver labelled
        $crawler = $this->browser->request('GET', '/en/puzzle/' . self::PUZZLE . '/questions/' . $answered);
        self::assertResponseIsSuccessful();
        self::assertSame('noindex', $this->browser->getResponse()->headers->get('X-Robots-Tag'));
        $body = $crawler->filter('.qa-question-body');
        self::assertStringContainsString('Answer by a solver.', $body->text());
        self::assertStringContainsString('A puzzler who solved it', $body->text());
        self::assertStringContainsString('Answer by somebody else.', $body->text());
        self::assertStringNotContainsString('Private answer text.', $body->text());
        self::assertCount(0, $body->filter('textarea'), 'no composer');
        $this->assertAnonymous($body->html(), 'the question page');

        // Any question a guest is not shown is the sign-in redirect it always was
        foreach ([$unanswered, $onlyPrivate, $privateAsker] as $hidden) {
            $this->browser->request('GET', '/en/puzzle/' . self::PUZZLE . '/questions/' . $hidden);
            self::assertResponseRedirects();
            self::assertStringContainsString('/login', (string) $this->browser->getResponse()->headers->get('Location'));
        }

        // The Q&A page, both panes
        $crawler = $this->browser->request('GET', '/en/puzzle/' . self::PUZZLE . '/tips-and-questions?kind=tips');
        self::assertResponseIsSuccessful();
        $list = $crawler->filter('.qa-page');
        self::assertStringContainsString('Public tip text.', $list->text());
        self::assertStringNotContainsString('Private tip text.', $list->text());
        self::assertCount(0, $list->filter('.qa-buttons'), 'no buttons for a guest');
        $this->assertAnonymous($list->filter(".qa-card")->html(), 'the tips pane');

        $crawler = $this->browser->request('GET', '/en/puzzle/' . self::PUZZLE . '/tips-and-questions?kind=questions');
        self::assertResponseIsSuccessful();
        $list = $crawler->filter('.qa-page');
        self::assertStringContainsString('Answered question text?', $list->text());
        foreach (['Unanswered question text?', 'Only a private answer text?', 'Private asker question text?'] as $absent) {
            self::assertStringNotContainsString($absent, $list->text());
        }
        $this->assertAnonymous($list->filter(".qa-card")->html(), 'the questions pane');
    }

    /**
     * The shadow rule for guests has no author exception: an answer whose author the asker blocks is never shown to a
     * guest, and a question answered only that way counts as unanswered
     */
    public function testAGuestNeverSeesAShadowedAnswer(): void
    {
        $this->db()->executeStatement("INSERT INTO user_block (id, blocker_id, blocked_id, blocked_at, source) VALUES (gen_uuid_v7(), :blocker, :blocked, " . TestClock::SQL_NOW . ", 'self')", [
            'blocker' => PlayerFixture::PLAYER_ADMIN,
            'blocked' => PlayerFixture::PLAYER_WITH_STRIPE,
        ]);
        $question = $this->seed('question', PlayerFixture::PLAYER_ADMIN, 'Question of the blocker?');
        $this->seedAnswer($question, PlayerFixture::PLAYER_WITH_STRIPE, '10 minutes', 'Shadowed answer text.');

        $crawler = $this->browser->request('GET', '/en/puzzle/' . self::PUZZLE);
        self::assertCount(0, $crawler->filter('#puzzle-qa'), 'answered only in the shadow = unanswered for a guest');
        $this->browser->request('GET', '/en/puzzle/' . self::PUZZLE . '/questions/' . $question);
        self::assertResponseRedirects();

        $this->seedAnswer($question, PlayerFixture::PLAYER_REGULAR, '5 minutes', 'Visible answer text.');
        $crawler = $this->browser->request('GET', '/en/puzzle/' . self::PUZZLE);
        self::assertStringContainsString('1 answer', $crawler->filter('#puzzle-qa')->text());
        $this->browser->request('GET', '/en/puzzle/' . self::PUZZLE . '/questions/' . $question);
        self::assertResponseIsSuccessful();
        $content = (string) $this->browser->getResponse()->getContent();
        self::assertStringContainsString('Visible answer text.', $content);
        self::assertStringNotContainsString('Shadowed answer text.', $content);
    }

    /**
     * Every guest gets the same answer, so the shared edge cache may keep it (AnonymousCacheHeadersSubscriber, 60 s):
     * public, no cookie, no CSRF token, byte for byte the same Q&A markup for two guests
     */
    public function testTwoGuestsGetTheSameCacheableAnswer(): void
    {
        $this->seed('tip', PlayerFixture::PLAYER_REGULAR, 'Cached tip.');
        $question = $this->seed('question', PlayerFixture::PLAYER_ADMIN, 'Cached question?');
        $this->seedAnswer($question, PlayerFixture::PLAYER_WITH_STRIPE, '10 minutes', 'Cached answer.');

        foreach (
            [
                '/en/puzzle/' . self::PUZZLE => '#puzzle-qa',
                '/en/puzzle/' . self::PUZZLE . '/tips-and-questions?kind=tips' => '.qa-page',
                '/en/puzzle/' . self::PUZZLE . '/tips-and-questions?kind=questions' => '.qa-page',
                '/en/puzzle/' . self::PUZZLE . '/questions/' . $question => '.qa-page',
            ] as $url => $selector
        ) {
            $markup = [];

            foreach ([1, 2] as $guest) {
                $this->browser->restart();
                $crawler = $this->browser->request('GET', $url);
                self::assertResponseIsSuccessful($url);
                $response = $this->browser->getResponse();
                $cacheControl = (string) $response->headers->get('Cache-Control');
                self::assertStringContainsString('public', $cacheControl, $url);
                self::assertStringContainsString('s-maxage=60', $cacheControl, $url);
                self::assertSame([], $response->headers->getCookies(), $url);
                $html = $crawler->filter($selector)->html();
                self::assertStringNotContainsString('_token', $html, $url);
                $markup[$guest] = $html;
            }

            self::assertSame($markup[1], $markup[2], $url);
        }
    }

    public function testTheGuestViewIsDarkWhileTheFlagIsOff(): void
    {
        $this->overrideFeatureFlagEnv('FEED_QA', false);
        $this->seed('tip', PlayerFixture::PLAYER_REGULAR, 'Dark tip.');
        $question = $this->seed('question', PlayerFixture::PLAYER_ADMIN, 'Dark question?');
        $this->seedAnswer($question, PlayerFixture::PLAYER_WITH_STRIPE, '10 minutes', 'Dark answer.');

        $crawler = $this->browser->request('GET', '/en/puzzle/' . self::PUZZLE);
        self::assertResponseIsSuccessful();
        self::assertCount(0, $crawler->filter('#puzzle-qa'));
        self::assertCount(0, $crawler->filter('.puzzle-toggle-qa, .puzzle-toggle-qa-page'));
        self::assertStringNotContainsString('Dark tip.', (string) $this->browser->getResponse()->getContent());

        $this->browser->request('GET', '/en/puzzle/' . self::PUZZLE . '/tips-and-questions');
        self::assertResponseStatusCodeSame(404);
        $this->browser->request('GET', '/en/puzzle/' . self::PUZZLE . '/questions/' . $question);
        self::assertResponseStatusCodeSame(404);
    }

    public function testAGuestSeesNothingWhenThereIsNothing(): void
    {
        $crawler = $this->browser->request('GET', '/en/puzzle/' . self::PUZZLE);

        self::assertResponseIsSuccessful();
        self::assertCount(0, $crawler->filter('#puzzle-qa'));
    }

    public function testThePuzzlePageIsTodaysWhileDark(): void
    {
        $this->overrideFeatureFlagEnv('FEED_QA', false);
        $this->seed('tip', PlayerFixture::PLAYER_REGULAR, 'Hidden while dark');
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_WITH_STRIPE);

        $crawler = $this->browser->request('GET', '/en/puzzle/' . self::PUZZLE);

        self::assertResponseIsSuccessful();
        self::assertCount(0, $crawler->filter('#puzzle-qa'));
        self::assertCount(0, $crawler->filter('.puzzle-toggle-qa, .puzzle-toggle-qa-page'));
        self::assertCount(0, $crawler->filter('.puzzle-layout.has-qa'));
    }

    public function testASignedInPlayerReadsTipsAndQuestionsWithAMaskedPrivateAuthor(): void
    {
        $this->seed('tip', PlayerFixture::PLAYER_PRIVATE, 'Private player tip text.');
        $this->seed('tip', PlayerFixture::PLAYER_WITH_STRIPE, 'Public player tip text.');
        // Not on PLAYER_PRIVATE's allow list, no block either way
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_ADMIN);

        $crawler = $this->browser->request('GET', '/en/puzzle/' . self::PUZZLE);
        self::assertResponseIsSuccessful();

        $section = $crawler->filter('#puzzle-qa');
        self::assertStringContainsString('Private player tip text.', $section->text());
        self::assertStringContainsString('Public player tip text.', $section->text());
        self::assertStringContainsString('Hidden Puzzler', $section->text());
        self::assertStringNotContainsString(PlayerFixture::PLAYER_PRIVATE, $section->html(), 'a masked author carries no id');
    }

    public function testABlockedAuthorsTipIsHiddenAndTheBlockedSidesAnswerIsShadowed(): void
    {
        $this->db()->executeStatement("INSERT INTO user_block (id, blocker_id, blocked_id, blocked_at, source) VALUES (gen_uuid_v7(), :blocker, :blocked, " . TestClock::SQL_NOW . ", 'self')", [
            'blocker' => PlayerFixture::PLAYER_REGULAR,
            'blocked' => PlayerFixture::PLAYER_WITH_STRIPE,
        ]);
        $this->seed('tip', PlayerFixture::PLAYER_WITH_STRIPE, 'Tip of a blocked player.');
        $question = $this->seed('question', PlayerFixture::PLAYER_REGULAR, 'Question of the blocker?');

        // The blocked side answers the blocker's question: accepted the same way, notifies nobody
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_WITH_STRIPE);
        $this->post('/en/puzzle-qa/' . $question . '/answer', ['text' => 'Shadowed answer text.']);
        self::assertResponseStatusCodeSame(303);
        self::assertSame(0, $this->notifications('PuzzleQuestionAnswered'));

        $this->browser->request('GET', '/en/puzzle/' . self::PUZZLE . '/questions/' . $question);
        self::assertStringContainsString('Shadowed answer text.', (string) $this->browser->getResponse()->getContent(), 'its author sees it');

        // The blocker sees neither the tip nor the answer
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_REGULAR);
        $this->browser->request('GET', '/en/puzzle/' . self::PUZZLE);
        self::assertStringNotContainsString('Tip of a blocked player.', (string) $this->browser->getResponse()->getContent());
        $this->browser->request('GET', '/en/puzzle/' . self::PUZZLE . '/questions/' . $question);
        self::assertStringNotContainsString('Shadowed answer text.', (string) $this->browser->getResponse()->getContent());

        // A third viewer does not see the shadowed answer either
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_ADMIN);
        $this->browser->request('GET', '/en/puzzle/' . self::PUZZLE . '/questions/' . $question);
        self::assertResponseIsSuccessful();
        self::assertStringNotContainsString('Shadowed answer text.', (string) $this->browser->getResponse()->getContent());
    }

    public function testOnlyTheAuthorDeletesAndAnAdminRemoves(): void
    {
        $tip = $this->seed('tip', PlayerFixture::PLAYER_WITH_STRIPE, 'Somebody else\'s tip.');

        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_REGULAR);
        $this->post('/en/puzzle-qa/' . $tip . '/delete', []);
        self::assertResponseStatusCodeSame(404);

        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_ADMIN);
        $this->post('/admin/puzzle-qa/' . $tip . '/remove', []);
        self::assertSame('moderator', $this->db()->fetchOne('SELECT deleted_by FROM puzzle_qa_entry WHERE id = :id', ['id' => $tip]));
        self::assertSame(1, self::asInt($this->db()->fetchOne("SELECT COUNT(*) FROM moderation_action WHERE action_type = 'puzzle_qa_entry_removed'")));

        $own = $this->seed('tip', PlayerFixture::PLAYER_REGULAR, 'My own tip.');
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_REGULAR);
        $this->post('/en/puzzle-qa/' . $own . '/delete', []);
        self::assertSame('author', $this->db()->fetchOne('SELECT deleted_by FROM puzzle_qa_entry WHERE id = :id', ['id' => $own]));
    }

    public function testAMergedAwayPuzzleInAnOldLinkRedirectsToTheQuestionsPuzzle(): void
    {
        $question = $this->seed('question', PlayerFixture::PLAYER_PRIVATE, 'Moved?');
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_REGULAR);

        $this->browser->request('GET', '/en/puzzle/' . PuzzleFixture::PUZZLE_500_05 . '/questions/' . $question);

        // 302 and never cached: a merge is reversible
        self::assertResponseStatusCodeSame(302);
        self::assertResponseRedirects('/en/puzzle/' . self::PUZZLE . '/questions/' . $question);
        self::assertStringContainsString('no-store', (string) $this->browser->getResponse()->headers->get('Cache-Control'));
    }

    public function testTheRoutedSolverGetsTheCardOnHomeUntilAnswered(): void
    {
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_ADMIN);
        $this->post('/en/puzzle/' . self::PUZZLE . '/questions/ask', ['text' => 'Card question?', 'language' => 'en']);
        $question = self::asText($this->db()->fetchOne("SELECT id::text FROM puzzle_qa_entry WHERE kind = 'question'"));

        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_WITH_STRIPE);
        $crawler = $this->browser->request('GET', '/en/hub');
        self::assertResponseIsSuccessful();
        $card = $crawler->filter('#feed-question-' . $question);
        self::assertCount(1, $card, 'the routed solver sees the question on Home');
        self::assertStringContainsString('Card question?', $card->text());
        self::assertSame('feed-question-' . $question, $card->attr('id'), 'the card id is the question\'s, never a player id');

        // The answer's stream turns the card into its done state in place
        $this->browser->request('POST', '/en/puzzle-qa/' . $question . '/answer', ['_token' => 'csrf-token', 'text' => 'Here is how.'], server: ['HTTP_ACCEPT' => 'text/vnd.turbo-stream.html', 'HTTP_ORIGIN' => 'http://localhost']);
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('target="feed-question-' . $question . '"', (string) $this->browser->getResponse()->getContent());

        // A Home loaded fresh (the apps' Back after answering on the question page) shows the done state, not nothing
        $crawler = $this->browser->request('GET', '/en/hub');
        $done = $crawler->filter('#feed-question-' . $question);
        self::assertCount(1, $done, 'answered - the done line stays in the card\'s place on the next load');
        self::assertSame('div', $done->nodeName());
        self::assertStringContainsString('hf-question-done', (string) $done->attr('class'));
        self::assertStringContainsString('You answered', $done->text());
        self::assertStringNotContainsString('Card question?', $done->text(), 'the done line, never the card');
        self::assertCount(0, $crawler->filter('[data-controller~="feed-question-state"]'), 'a done line asks nothing when shown again');

        $this->browser->request('GET', '/en/hub/feed/question/state?ids=' . $question);
        self::assertSame(['open' => []], json_decode((string) $this->browser->getResponse()->getContent(), true), 'the card refresh still says it no longer needs the viewer');
    }

    /**
     * The done line on a fresh Home (D-card-in-place, device walk 2026-12-12): for GetQuestionsForYou::DONE_HOURS after
     * the viewer's answer, whatever happened to the question since; a deleted answer brings the open card back; a done
     * line never takes an open card's place
     */
    public function testTheDoneLineOnAFreshHome(): void
    {
        $receiver = PlayerFixture::PLAYER_WITH_STRIPE;
        $asks = [];

        foreach ([PlayerFixture::PLAYER_ADMIN => '1 hour', PlayerFixture::PLAYER_WITH_FAVORITES => '2 hours', PlayerFixture::PLAYER_REGULAR => '3 hours'] as $asker => $ago) {
            $question = $this->seed('question', $asker, 'Done line ' . $ago);
            $this->db()->executeStatement(
                'INSERT INTO puzzle_question_ask (question_id, player_id, asked_at, wave) VALUES (:q, :p, ' . TestClock::SQL_NOW . ' - CAST(:ago AS INTERVAL), 1)',
                ['q' => $question, 'p' => $receiver, 'ago' => $ago],
            );
            $asks[] = $question;
        }

        [$newest, $middle, $oldest] = $asks;
        $home = function (): array {
            $crawler = $this->browser->request('GET', '/en/hub');
            self::assertResponseIsSuccessful();

            return $crawler->filter('article.hf-card[id^="feed-question-"], div.hf-question-done[id^="feed-question-"]')->each(static fn ($card): string => $card->nodeName() . ' ' . $card->attr('id'));
        };
        TestingLogin::asPlayer($this->browser, $receiver);

        // Answered 11 hours ago - its done line, and still two open cards besides it
        $answer = $this->seedAnswer($newest, $receiver, '11 hours');
        self::assertSame(['div feed-question-' . $newest, 'article feed-question-' . $middle, 'article feed-question-' . $oldest], $home());

        // Its answer was the one that helped: still the done line (the open card would have retired)
        $this->db()->executeStatement('INSERT INTO puzzle_qa_helpful (entry_id, player_id, created_at) VALUES (:e, :p, ' . TestClock::SQL_NOW . ')', ['e' => $answer, 'p' => PlayerFixture::PLAYER_ADMIN]);
        self::assertSame(['div feed-question-' . $newest, 'article feed-question-' . $middle, 'article feed-question-' . $oldest], $home());

        // Answered more than DONE_HOURS ago: gone
        $this->seedAnswer($middle, $receiver, '13 hours');
        self::assertSame(['div feed-question-' . $newest, 'article feed-question-' . $oldest], $home());

        // The answer deleted: the question needs the viewer again - the open card is back
        $deleted = $this->seedAnswer($oldest, $receiver, '10 minutes');
        self::assertSame(['div feed-question-' . $newest, 'div feed-question-' . $oldest], $home());
        $this->db()->executeStatement('UPDATE puzzle_qa_entry SET deleted_at = ' . TestClock::SQL_NOW . ' WHERE id = :id', ['id' => $deleted]);
        self::assertSame(['div feed-question-' . $newest, 'article feed-question-' . $oldest], $home());

        // "Not now" on a question hides its done line too, and a block either way hides it (the asker named in it)
        $this->db()->executeStatement('UPDATE puzzle_question_ask SET dismissed_at = ' . TestClock::SQL_NOW . ' WHERE question_id = :q AND player_id = :p', ['q' => $oldest, 'p' => $receiver]);
        $this->db()->executeStatement('INSERT INTO user_block (id, blocker_id, blocked_id, blocked_at, source) VALUES (gen_uuid_v7(), :blocker, :blocked, ' . TestClock::SQL_NOW . ", 'self')", ['blocker' => PlayerFixture::PLAYER_ADMIN, 'blocked' => $receiver]);
        self::assertSame([], $home());

        // A private asker (not on her allow list): the masked done line - no name, no id
        $masked = $this->seed('question', PlayerFixture::PLAYER_PRIVATE, 'Done line masked');
        $this->db()->executeStatement(
            'INSERT INTO puzzle_question_ask (question_id, player_id, asked_at, wave) VALUES (:q, :p, ' . TestClock::SQL_NOW . " - INTERVAL '30 minutes', 1)",
            ['q' => $masked, 'p' => $receiver],
        );
        $this->seedAnswer($masked, $receiver, '5 minutes');
        $crawler = $this->browser->request('GET', '/en/hub');
        $done = $crawler->filter('#feed-question-' . $masked);
        self::assertCount(1, $done);
        self::assertSame('You answered', trim($done->text()));
        self::assertStringNotContainsString(PlayerFixture::PLAYER_PRIVATE, (string) $this->browser->getResponse()->getContent());
    }

    /**
     * The device walk 2026-12-12: only the puzzle's name or picture opened the question - the whole text does now, like a
     * comment row (the name link stays on top of it)
     */
    public function testTheWholeBellRowOpensTheQuestion(): void
    {
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_ADMIN);
        $this->post('/en/puzzle/' . self::PUZZLE . '/questions/ask', ['text' => 'Bell row question?', 'language' => 'en']);
        $question = self::asText($this->db()->fetchOne("SELECT id::text FROM puzzle_qa_entry WHERE kind = 'question'"));

        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_WITH_STRIPE);
        $crawler = $this->browser->request('GET', '/en/notifications');
        self::assertResponseIsSuccessful();

        $cell = $crawler->filter('[data-notification-kind="puzzle-qa"]');
        self::assertCount(1, $cell, 'the routed solver has the "asked" row');
        self::assertSame('row-link', $cell->attr('data-controller'));

        $link = $cell->filter('a[data-row-link-target="link"]');
        self::assertCount(1, $link);
        self::assertSame('/en/puzzle/' . self::PUZZLE . '/questions/' . $question, $link->attr('href'));
        self::assertSame('_top', $link->attr('data-turbo-frame'));
    }

    public function testNotNowHidesTheCardAndStopAskingSwitchesBeingAskedOff(): void
    {
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_ADMIN);
        $this->post('/en/puzzle/' . self::PUZZLE . '/questions/ask', ['text' => 'Not now question?', 'language' => 'en']);
        $question = self::asText($this->db()->fetchOne("SELECT id::text FROM puzzle_qa_entry WHERE kind = 'question'"));

        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_WITH_STRIPE);
        $this->post('/en/hub/feed/question/dismiss', ['card' => 'feed-question-' . $question, 'question' => $question]);
        self::assertNotNull($this->db()->fetchOne('SELECT dismissed_at FROM puzzle_question_ask WHERE question_id = :q AND player_id = :p', ['q' => $question, 'p' => PlayerFixture::PLAYER_WITH_STRIPE]));
        $crawler = $this->browser->request('GET', '/en/hub');
        self::assertCount(0, $crawler->filter('#feed-question-' . $question));

        $this->post('/en/hub/feed/question/stop', ['card' => 'feed-question-' . $question]);
        self::assertSame('{"questions": false}', $this->db()->fetchOne('SELECT kinds::text FROM feed_settings WHERE player_id = :p', ['p' => PlayerFixture::PLAYER_WITH_STRIPE]));

        // Customize feed's Reset never turns being asked back on (D-reset)
        $this->post('/en/hub/feed/settings/reset', []);
        self::assertSame('{"questions": false}', $this->db()->fetchOne('SELECT kinds::text FROM feed_settings WHERE player_id = :p', ['p' => PlayerFixture::PLAYER_WITH_STRIPE]));
    }

    public function testTheAppsNativeModalFormAnswersARefreshAndTheSiteModalAStream(): void
    {
        $ios = 'Mozilla/5.0 (iPhone; CPU iPhone OS 26_1 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Mobile/15E148 Hotwire Native iOS; MySpeedPuzzling iOS/1.0.0; build/1300; bridge-components: [button tab-links share haptic search overlay link-menu]';
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_REGULAR);

        // Turbo sends the stream Accept on every form POST - in the apps' native modal too: the page has no targets
        $this->browser->request('POST', '/en/puzzle/' . self::PUZZLE . '/tip', ['_token' => 'csrf-token', 'text' => 'From the app', 'language' => 'en', 'native_modal' => '1'], server: [
            'HTTP_ORIGIN' => 'http://localhost',
            'HTTP_ACCEPT' => 'text/vnd.turbo-stream.html, text/html',
            'HTTP_USER_AGENT' => $ios,
        ]);
        self::assertResponseRedirects('/refresh_historical_location', 303);

        // The site modal: a stream that refreshes the section and closes the modal
        $this->browser->request('POST', '/en/puzzle/' . self::PUZZLE . '/tip', ['_token' => 'csrf-token', 'text' => 'From the web', 'language' => 'en'], server: [
            'HTTP_ORIGIN' => 'http://localhost',
            'HTTP_ACCEPT' => 'text/vnd.turbo-stream.html, text/html',
            'HTTP_TURBO_FRAME' => 'modal-frame',
        ]);
        self::assertResponseIsSuccessful();
        $content = (string) $this->browser->getResponse()->getContent();
        self::assertStringContainsString('target="puzzle-qa"', $content);
        self::assertStringContainsString('target="modal-frame"', $content);
        self::assertStringContainsString('From the web', $content);
    }

    /**
     * "The chip": on the web the section stands in the aside, folded under the chip with its count (open from 992 px by
     * CSS). The apps keep it after the leaderboard, their chip is a link to the Q&A page.
     */
    public function testTheWebFoldsTheSectionUnderAToggleAndTheAppsKeepItAfterTheLeaderboard(): void
    {
        $this->seed('tip', PlayerFixture::PLAYER_WITH_STRIPE, 'A tip for the toggle.');
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_REGULAR);

        $crawler = $this->browser->request('GET', '/en/puzzle/' . self::PUZZLE);
        self::assertResponseIsSuccessful();
        self::assertCount(1, $crawler->filter('.puzzle-head-toggles[data-controller~="scroll-tabs"][data-scroll-tabs-target="scroller"]'), 'the edge that hides more chips fades');
        $toggle = $crawler->filter('.puzzle-head-toggles .puzzle-toggle-qa');
        self::assertCount(1, $toggle);
        self::assertSame('puzzleQa', $toggle->attr('aria-controls'));
        self::assertSame('1 tip', $toggle->text(), 'tips alone are counted as tips');
        self::assertCount(1, $crawler->filter('.puzzle-aside #puzzleQa.collapse #puzzle-qa'));
        self::assertStringContainsString('A tip for the toggle.', $crawler->filter('#puzzle-qa')->text());
        self::assertCount(0, $crawler->filter('.puzzle-layout > .puzzle-qa'));
        self::assertCount(0, $crawler->filter('.puzzle-toggle-qa-page'));
        self::assertCount(0, $crawler->filter('.puzzle-layout.has-qa'));

        $crawler = $this->browser->request('GET', '/en/puzzle/' . self::PUZZLE, server: [
            'HTTP_USER_AGENT' => 'Mozilla/5.0 (iPhone; CPU iPhone OS 26_1 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Mobile/15E148 Hotwire Native iOS; MySpeedPuzzling iOS/1.0.0; build/1300; bridge-components: [button tab-links share haptic search overlay link-menu]',
        ]);
        self::assertResponseIsSuccessful();
        self::assertCount(0, $crawler->filter('.puzzle-toggle-qa'));
        self::assertCount(0, $crawler->filter('#puzzleQa'));
        self::assertCount(1, $crawler->filter('.puzzle-layout.has-qa > .puzzle-qa'));
        self::assertSame('/en/puzzle/' . self::PUZZLE . '/tips-and-questions', $crawler->filter('.puzzle-head-toggles a.puzzle-toggle-qa-page')->attr('href'));
    }

    public function testReportAndBlockWorkByEntryButNeverOnOnesOwn(): void
    {
        $tip = $this->seed('tip', PlayerFixture::PLAYER_WITH_STRIPE, 'A tip to report.');
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_ADMIN);

        $this->browser->request('GET', '/en/report/puzzle_qa_entry/' . $tip);
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('Report this question, answer or tip', (string) $this->browser->getResponse()->getContent());

        // "Block this puzzler" from the entry's ⋯ (a session CSRF token, read from the page)
        $crawler = $this->browser->request('GET', '/en/puzzle/' . self::PUZZLE);
        $csrf = (string) $crawler->filter('form[action="/en/block/puzzle_qa_entry/' . $tip . '"] input[name="_token"]')->attr('value');
        $this->browser->request('POST', '/en/block/puzzle_qa_entry/' . $tip, ['_token' => $csrf, 'return' => '/en/puzzle/' . self::PUZZLE]);
        self::assertResponseRedirects('/en/puzzle/' . self::PUZZLE, 303);
        self::assertSame(1, self::asInt($this->db()->fetchOne('SELECT COUNT(*) FROM user_block WHERE blocker_id = :a AND blocked_id = :b', ['a' => PlayerFixture::PLAYER_ADMIN, 'b' => PlayerFixture::PLAYER_WITH_STRIPE])));

        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_WITH_STRIPE);
        $this->browser->request('GET', '/en/report/puzzle_qa_entry/' . $tip);
        self::assertResponseStatusCodeSame(404, 'never on one\'s own');
    }

    public function testABlockAfterRoutingTakesTheCardAndTheBellRowAway(): void
    {
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_ADMIN);
        $this->post('/en/puzzle/' . self::PUZZLE . '/questions/ask', ['text' => 'Blocked later?', 'language' => 'en']);
        $question = self::asText($this->db()->fetchOne("SELECT id::text FROM puzzle_qa_entry WHERE kind = 'question'"));

        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_WITH_STRIPE);
        $crawler = $this->browser->request('GET', '/en/hub');
        self::assertCount(1, $crawler->filter('#feed-question-' . $question), 'no card before the block - no canary');

        $this->db()->executeStatement("INSERT INTO user_block (id, blocker_id, blocked_id, blocked_at, source) VALUES (gen_uuid_v7(), :blocker, :blocked, " . TestClock::SQL_NOW . ", 'self')", [
            'blocker' => PlayerFixture::PLAYER_WITH_STRIPE,
            'blocked' => PlayerFixture::PLAYER_ADMIN,
        ]);

        $crawler = $this->browser->request('GET', '/en/hub');
        self::assertCount(0, $crawler->filter('#feed-question-' . $question));
        $this->browser->request('GET', '/en/notifications');
        self::assertStringNotContainsString('data-notification-kind="puzzle-qa"', (string) $this->browser->getResponse()->getContent());
    }

    public function testAddYourTipUsesTheTipGatesSolved(): void
    {
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_WITH_STRIPE);
        $this->browser->request('GET', '/en/puzzle/' . self::PUZZLE);
        self::assertStringContainsString('Add your tip', (string) $this->browser->getResponse()->getContent(), 'a solver gets "Add your tip" - no canary');

        // Her only result of the puzzle waits for verification: still "solved" for her statuses, but not for the tip gate
        $this->db()->executeStatement('UPDATE puzzle_solving_time SET suspicious = true WHERE id = :id', ['id' => PuzzleSolvingTimeFixture::TIME_40]);
        $this->browser->request('GET', '/en/puzzle/' . self::PUZZLE);
        self::assertResponseIsSuccessful();
        self::assertStringNotContainsString('Add your tip', (string) $this->browser->getResponse()->getContent());
    }

    public function testAnAnswerIsEditableFor15Minutes(): void
    {
        $inWindow = $this->seedAnswer($this->seed('question', PlayerFixture::PLAYER_ADMIN, 'Edit window one?'), PlayerFixture::PLAYER_WITH_STRIPE, '14 minutes');
        $late = $this->seedAnswer($this->seed('question', PlayerFixture::PLAYER_REGULAR, 'Edit window two?'), PlayerFixture::PLAYER_WITH_STRIPE, '16 minutes');
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_WITH_STRIPE);

        $this->post('/en/puzzle-qa/' . $inWindow . '/edit', ['text' => 'Changed in time']);
        self::assertResponseStatusCodeSame(303);
        self::assertSame('Changed in time', $this->db()->fetchOne('SELECT content FROM puzzle_qa_entry WHERE id = :id', ['id' => $inWindow]));

        $this->post('/en/puzzle-qa/' . $late . '/edit', ['text' => 'Changed too late']);
        self::assertResponseStatusCodeSame(422);
        self::assertSame('Answer', $this->db()->fetchOne('SELECT content FROM puzzle_qa_entry WHERE id = :id', ['id' => $late]));
    }

    public function testTheQuestionPageShowsATombstoneWithoutItsAskerOrText(): void
    {
        // PLAYER_REGULAR blocks PLAYER_PRIVATE (fixtures): her question is a "Hidden question" for him, its answers stay
        $hidden = $this->seed('question', PlayerFixture::PLAYER_PRIVATE, 'Her secret question text');
        $this->seedAnswer($hidden, PlayerFixture::PLAYER_WITH_STRIPE, '1 hour');
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_REGULAR);
        $this->browser->request('GET', '/en/puzzle/' . self::PUZZLE . '/questions/' . $hidden);
        self::assertResponseIsSuccessful();
        $content = (string) $this->browser->getResponse()->getContent();
        self::assertStringContainsString('Hidden question', $content);
        self::assertStringNotContainsString('Her secret question text', $content);
        self::assertStringNotContainsString('Jane Smith', $content);
        self::assertStringNotContainsString(PlayerFixture::PLAYER_PRIVATE, $content);

        // Deleted by its asker: "Question deleted" for everybody, no asker, no text
        $deleted = $this->seed('question', PlayerFixture::PLAYER_ADMIN, 'A question deleted later');
        $this->seedAnswer($deleted, PlayerFixture::PLAYER_WITH_STRIPE, '1 hour', 'Its answer stays');
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_ADMIN);
        $this->post('/en/puzzle-qa/' . $deleted . '/delete', []);
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_WITH_STRIPE);
        $this->browser->request('GET', '/en/puzzle/' . self::PUZZLE . '/questions/' . $deleted);
        self::assertResponseIsSuccessful();
        $content = (string) $this->browser->getResponse()->getContent();
        self::assertStringContainsString('Question deleted', $content);
        self::assertStringNotContainsString('A question deleted later', $content);
        self::assertStringNotContainsString('Admin User', $content);
        self::assertStringContainsString('Its answer stays', $content, 'its answers keep their place');
    }

    /**
     * The card's limits (D-card-retire, D-card-chips): at most two on Home, newest first; a question is retired once its
     * asker marked an answer "This helped" or it has three answers; never on a content chip
     */
    public function testTheQuestionCardsLimits(): void
    {
        $receiver = PlayerFixture::PLAYER_WITH_STRIPE;
        $questions = [];

        foreach ([PlayerFixture::PLAYER_ADMIN => '1 hour', PlayerFixture::PLAYER_WITH_FAVORITES => '2 hours', PlayerFixture::PLAYER_REGULAR => '3 hours'] as $asker => $ago) {
            $question = $this->seed('question', $asker, 'Card limits ' . $ago);
            $this->db()->executeStatement(
                'INSERT INTO puzzle_question_ask (question_id, player_id, asked_at, wave) VALUES (:q, :p, ' . TestClock::SQL_NOW . ' - CAST(:ago AS INTERVAL), 1)',
                ['q' => $question, 'p' => $receiver, 'ago' => $ago],
            );
            $questions[] = $question;
        }

        [$newest, $middle, $oldest] = $questions;
        $cards = function (string $url): array {
            $crawler = $this->browser->request('GET', $url);
            self::assertResponseIsSuccessful();

            return $crawler->filter('article[id^="feed-question-"]')->each(static fn ($card): string => (string) $card->attr('id'));
        };
        TestingLogin::asPlayer($this->browser, $receiver);

        self::assertSame(['feed-question-' . $newest, 'feed-question-' . $middle], $cards('/en/hub'), 'two at most, newest first');
        self::assertSame([], $cards('/en/hub/feed?chip=records'), 'a content chip stays pure');

        // The asker of the newest marks somebody else's answer "This helped": retired
        $helped = $this->seedAnswer($newest, PlayerFixture::PLAYER_PRIVATE, '30 minutes');
        $this->db()->executeStatement('INSERT INTO puzzle_qa_helpful (entry_id, player_id, created_at) VALUES (:e, :p, ' . TestClock::SQL_NOW . ')', ['e' => $helped, 'p' => PlayerFixture::PLAYER_ADMIN]);
        self::assertSame(['feed-question-' . $middle, 'feed-question-' . $oldest], $cards('/en/hub'));

        // Three answers: retired too
        foreach ([PlayerFixture::PLAYER_PRIVATE, PlayerFixture::PLAYER_ADMIN, PlayerFixture::PLAYER_REGULAR] as $answerer) {
            $this->seedAnswer($middle, $answerer, '20 minutes');
        }

        self::assertSame(['feed-question-' . $oldest], $cards('/en/hub'));
    }

    /**
     * The third step stands inside the second one: a name both have would put it in the place of the rows shown before
     */
    public function testEveryStepOfTheListHasAFrameOfItsOwn(): void
    {
        for ($i = 0; $i < GetPuzzleQa::LIST_PAGE * 2 + 5; $i++) {
            $this->seed('question', PlayerFixture::PLAYER_WITH_STRIPE, 'Question number ' . $i);
        }

        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_ADMIN);
        $crawler = $this->browser->request('GET', '/en/puzzle/' . self::PUZZLE . '/tips-and-questions?kind=questions');
        $rows = $crawler->filter('.qa-list > .qa-item')->count();

        foreach ([20, 40] as $from) {
            $frame = 'qa-list-from-' . $from;
            $link = $crawler->filter('turbo-frame#' . $frame . ' a.show-more-button');
            self::assertSame($frame, $link->attr('data-turbo-frame'));
            $crawler = $this->browser->request('GET', (string) $link->attr('href'), server: ['HTTP_TURBO_FRAME' => $frame]);
            self::assertCount(1, $crawler->filter('body > turbo-frame#' . $frame), 'the answer has the frame that asked, and no page around it');
            $rows += $crawler->filter('.qa-list > .qa-item')->count();
        }

        self::assertSame(GetPuzzleQa::LIST_PAGE * 2 + 5, $rows);
        self::assertCount(0, $crawler->filter('.show-more-button'));
    }

    /**
     * @param array<string, string> $fields
     */
    private function post(string $path, array $fields): void
    {
        $this->browser->request('POST', $path, ['_token' => 'csrf-token', ...$fields], server: ['HTTP_ORIGIN' => 'http://localhost']);
    }

    private function seed(string $kind, string $playerId, string $text): string
    {
        $id = self::asText($this->db()->fetchOne(
            "INSERT INTO puzzle_qa_entry (id, kind, puzzle_id, player_id, language, content, created_at, routed_at) VALUES (gen_uuid_v7(), :kind, :puzzle, :player, 'en', :text, " . TestClock::SQL_NOW . ', ' . TestClock::SQL_NOW . ') RETURNING id::text',
            ['kind' => $kind, 'puzzle' => self::PUZZLE, 'player' => $playerId, 'text' => $text],
        ));

        return $id;
    }

    private function seedAnswer(string $questionId, string $playerId, string $ago, string $text = 'Answer'): string
    {
        return self::asText($this->db()->fetchOne(
            "INSERT INTO puzzle_qa_entry (id, kind, puzzle_id, player_id, question_id, language, content, created_at) VALUES (gen_uuid_v7(), 'answer', :puzzle, :player, :question, 'en', :text, " . TestClock::SQL_NOW . ' - CAST(:ago AS INTERVAL)) RETURNING id::text',
            ['puzzle' => self::PUZZLE, 'player' => $playerId, 'question' => $questionId, 'ago' => $ago, 'text' => $text],
        ));
    }

    /**
     * No name, avatar, player code, player id, profile link, time or form in a guest's Q&A markup
     */
    private function assertAnonymous(string $html, string $where): void
    {
        foreach ([PlayerFixture::PLAYER_REGULAR, PlayerFixture::PLAYER_PRIVATE, PlayerFixture::PLAYER_ADMIN, PlayerFixture::PLAYER_WITH_STRIPE, PlayerFixture::PLAYER_WITH_FAVORITES] as $id) {
            self::assertStringNotContainsString($id, $html, "{$where} carries a player id");
        }

        foreach (['Jane Smith', 'Admin User', 'Michael Johnson', PlayerFixture::PLAYER_REGULAR_NAME, PlayerFixture::PLAYER_WITH_STRIPE_NAME, 'player1', 'player2', 'player4', '/player/', '<time', '<form', '<img', 'qa-avatar', 'Hidden Puzzler'] as $absent) {
            self::assertStringNotContainsStringIgnoringCase($absent, $html, "{$where} carries {$absent}");
        }
    }

    private function notifications(string $type): int
    {
        return self::asInt($this->db()->fetchOne('SELECT COUNT(*) FROM notification WHERE type = :type', ['type' => $type]));
    }

    private function db(): Connection
    {
        return self::getContainer()->get(Connection::class);
    }

    private static function asInt(mixed $value): int
    {
        self::assertIsNumeric($value);

        return (int) $value;
    }

    private static function asText(mixed $value): string
    {
        self::assertIsString($value);

        return $value;
    }
}
