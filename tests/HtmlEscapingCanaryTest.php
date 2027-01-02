<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests;

use SpeedPuzzling\Web\Message\PrepareStopwatch;
use Doctrine\ORM\EntityManagerInterface;
use SpeedPuzzling\Web\Message\AddRegistrationQuestion;
use SpeedPuzzling\Web\Tests\DataFixtures\CompetitionFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\CompetitionRoundFixture;
use SpeedPuzzling\Web\Value\League\Ranking\RankingImportedLine;
use SpeedPuzzling\Web\Tests\Services\Leagues\Ranking\WithRankingData;
use SpeedPuzzling\Web\Tests\OnlineCompetitions\PairsAndTeams\OnlineTeamSeeding;
use SpeedPuzzling\Web\Value\RegistrationQuestionDraft;
use SpeedPuzzling\Web\Value\RegistrationQuestionKind;
use SpeedPuzzling\Web\Value\RegistrationQuestionOptionDraft;
use SpeedPuzzling\Web\Value\RoundCategory;
use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\DataProvider;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Message\CreateGallery;
use SpeedPuzzling\Web\Message\StartConversation;
use SpeedPuzzling\Web\Tests\DataFixtures\CompetitionSeriesFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\CollectionFixture;
use SpeedPuzzling\Web\Message\AskToBorrowPuzzles;
use SpeedPuzzling\Web\Services\NewsletterTokenSigner;
use SpeedPuzzling\Web\Services\PopularPuzzles;
use SpeedPuzzling\Web\Message\EnableOnlineJoin;
use SpeedPuzzling\Web\Tests\DataFixtures\OnlineRoundsFixture;
use SpeedPuzzling\Web\Tests\OnlineStage\StageWatchScene;
use SpeedPuzzling\Web\Tests\OnlineBroadcast\BroadcastWatchScene;
use SpeedPuzzling\Web\Tests\OnlineStage\OnlineStageScene;
use SpeedPuzzling\Web\Tests\OnlineVenue\OnlineVenueScene;
use SpeedPuzzling\Web\Tests\TestDouble\TurnstileHttpMock;
use SpeedPuzzling\Web\Tests\DataFixtures\MarketplaceEventFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\OrganizationFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\ArtistFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\LentPuzzleFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleSolvingTimeFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\SellSwapListItemFixture;
use SpeedPuzzling\Web\Value\GalleryVisibility;
use SpeedPuzzling\Web\Value\NewsletterAudience;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use SpeedPuzzling\Web\Events\RegistrationPlacesChanged;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\ReceivedStamp;
use Symfony\Contracts\Translation\TranslatorInterface;
use Twig\Environment;
use SpeedPuzzling\Web\Tests\UnofficialResults\UnofficialResultsScene;
use SpeedPuzzling\Web\Tests\OnlineGiveaways\OnlineGiveawaysScene;
use SpeedPuzzling\Web\Value\RegistrationEmailRound;
use SpeedPuzzling\Web\Value\RegistrationQuestions;
use SpeedPuzzling\Web\Message\ApprovePuzzleBoxChangeRequest;
use SpeedPuzzling\Web\Message\SubmitPuzzleBoxChangeRequest;
use SpeedPuzzling\Web\Value\NotificationType;
use SpeedPuzzling\Web\Value\PuzzleBoxNames;
use SpeedPuzzling\Web\Value\PuzzleBoxPlace;

/**
 * Text a person typed must never reach a page or an e-mail as markup. The risky spot is a translation printed with
 * `|raw` (its own HTML is ours): every value put into it has to be escaped by hand - `|e`, `|e('html_attr')`, or
 * `|nl2br` (escapes first). A name like the payload below was once printed raw in the bell (#601).
 *
 * Each surface gets the payload into the field a player controls and checks the rendered HTML holds its escaped form
 * (so the surface really prints it - no canary otherwise) and never the tag itself. **Add every new `trans(…)|raw`
 * that carries user text here.**
 */
final class HtmlEscapingCanaryTest extends WebTestCase
{
    use WithRankingData;

    use PopularPuzzlesSeeding;
    use OnlineTeamSeeding;
    use OverridesFeatureFlagEnv;
    use StopwatchesToJoin;
    use InsightsLadderSeeding;
    use ToldOfferSeeding;

    private const string PAYLOAD = '<img src=x onerror=alert(1)>';
    private const string ESCAPED = '&lt;img src=x onerror=alert(1)&gt;';
    // An <img> with an `onerror` of its own. The word inside a whole value is only text (a picture's alt with the escaped
    // name); a quote opens a value only right after its `=`, so a stray one hides nothing. A tag inside a value is found
    // from its own `<img`. Atomic and possessive: a long page never makes it step back
    private const string IMG_WITH_ONERROR = '~<img\b(?:(?!\bonerror\b)(?>=\s*+(?:"[^"]*+"|\'[^\']*+\'|[^\s>"\'][^\s>]*+)|[^>]))*+\bonerror\b~i';

    /**
     * A name typed before a game of puzzle chess: in its title, its rows, and the list
     */
    public function testKeptGamesOfPuzzleChess(): void
    {
        $this->overrideFeatureFlagEnvValue('PUZZLE_CHESS', 'everybody');
        $browser = self::createClient();
        // A name has 40 characters there
        $game = PuzzleChessGameSeeding::kept(self::getContainer()->get(MessageBusInterface::class), PlayerFixture::PLAYER_REGULAR_USER_ID, [PlayerFixture::PLAYER_REGULAR], [['name' => self::PAYLOAD]]);
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);

        foreach (['', '/' . $game] as $page) {
            $browser->request('GET', '/en/puzzle-chess/games' . $page);
            self::assertResponseIsSuccessful();
            $this->assertEscaped((string) $browser->getResponse()->getContent(), 'puzzle chess' . $page);
        }
    }

    /**
     * The sentence of a game's result is printed with `|raw`, its name escaped before: once, in the heading and in the list.
     * Read from the answer's own text, a parser would decode what is being asked about
     */
    public function testTheResultOfAGameOfPuzzleChess(): void
    {
        $this->overrideFeatureFlagEnvValue('PUZZLE_CHESS', 'everybody');
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);

        foreach ([self::PAYLOAD => self::ESCAPED, '"><b id="x">O\'Brien & Co' => '&quot;&gt;&lt;b id=&quot;x&quot;&gt;O&#039;Brien &amp; Co'] as $typed => $escaped) {
            // The other side was faster, so the name is the winner's
            $game = PuzzleChessGameSeeding::kept(self::getContainer()->get(MessageBusInterface::class), PlayerFixture::PLAYER_REGULAR_USER_ID, [PlayerFixture::PLAYER_REGULAR], [['name' => $typed]]);

            foreach (['/' . $game => '<h1 class="chess-kept-title">%s</h1>', '' => '<span class="chess-kept-name">%s</span>'] as $page => $place) {
                $browser->request('GET', '/en/puzzle-chess/games' . $page);
                $html = (string) $browser->getResponse()->getContent();

                self::assertStringContainsString(sprintf($place, $escaped . ' wins by 0:25'), $html);
                // Nowhere else either: no attribute, no title of the page
                self::assertStringNotContainsString($typed, $html);
                self::assertStringNotContainsString(htmlspecialchars($escaped), $html, 'Escaped twice');
            }
        }
    }

    /**
     * The bell row of a conversation request: the initiator's name, and the puzzle of a marketplace request
     */
    public function testBellRowOfAConversationRequest(): void
    {
        $browser = self::createClient();
        $container = self::getContainer();
        $connection = $container->get(Connection::class);

        $connection->executeStatement('UPDATE player SET name = :name WHERE id = :id', ['name' => self::PAYLOAD, 'id' => PlayerFixture::PLAYER_ADMIN]);
        $connection->executeStatement(
            'UPDATE puzzle SET name = :name WHERE id = (SELECT puzzle_id FROM sell_swap_list_item WHERE id = :item)',
            ['name' => 'Puzzle ' . self::PAYLOAD, 'item' => SellSwapListItemFixture::SELLSWAP_01],
        );

        $bus = $container->get(MessageBusInterface::class);
        // A general request and a marketplace one (the seller of SELLSWAP_01 is PLAYER_WITH_STRIPE)
        $bus->dispatch(new StartConversation(
            initiatorId: PlayerFixture::PLAYER_ADMIN,
            recipientId: PlayerFixture::PLAYER_WITH_FAVORITES,
            initialMessage: 'Hello',
        ));
        $bus->dispatch(new StartConversation(
            initiatorId: PlayerFixture::PLAYER_ADMIN,
            recipientId: PlayerFixture::PLAYER_WITH_STRIPE,
            initialMessage: 'Is it still available?',
            sellSwapListItemId: SellSwapListItemFixture::SELLSWAP_01,
        ));

        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_WITH_FAVORITES);
        $browser->request('GET', '/en/notifications');
        self::assertResponseIsSuccessful();
        $this->assertEscaped((string) $browser->getResponse()->getContent(), 'general conversation request');

        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_WITH_STRIPE);
        $browser->request('GET', '/en/notifications');
        self::assertResponseIsSuccessful();
        $content = (string) $browser->getResponse()->getContent();
        $this->assertEscaped($content, 'marketplace conversation request');
        self::assertStringContainsString('Puzzle ' . self::ESCAPED, $content, 'The marketplace request does not name its puzzle - no canary.');
    }

    /**
     * The e-mail notices of every page (_text_with_email.html.twig): the address, with a place to break after its @
     */
    public function testASentenceWithAnEmailAddress(): void
    {
        self::createClient();

        $sentence = self::getContainer()->get(Environment::class)->render('_text_with_email.html.twig', [
            'text' => 'Sent to %email%.',
            'email' => self::PAYLOAD . '@example.com',
        ]);

        self::assertSame('Sent to ' . self::ESCAPED . '@<wbr>example.com.', trim($sentence));
    }

    /**
     * The bell row of an approved change of a box: the box's name, and the name that went in inside a translated sentence
     */
    public function testBellRowOfAnApprovedChangeOfABox(): void
    {
        $browser = self::createClient();
        $bus = self::getContainer()->get(MessageBusInterface::class);
        $places = [new PuzzleBoxPlace(PuzzleFixture::PUZZLE_500_01), new PuzzleBoxPlace(PuzzleFixture::PUZZLE_500_02)];
        $boxId = PuzzleBoxSeeding::box($bus, $places);
        $id = Uuid::uuid7();
        $bus->dispatch(new SubmitPuzzleBoxChangeRequest($id, $boxId, PlayerFixture::PLAYER_WITH_FAVORITES, names: new PuzzleBoxNames('Box ' . self::PAYLOAD), puzzlesCount: 3));
        $bus->dispatch(new ApprovePuzzleBoxChangeRequest($id->toString(), PlayerFixture::PLAYER_ADMIN, 'Box ' . self::PAYLOAD, $places, 4, [], [PuzzleFixture::PUZZLE_500_01, PuzzleFixture::PUZZLE_500_02]));

        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_WITH_FAVORITES);
        $browser->request('GET', '/en/notifications');
        self::assertResponseIsSuccessful();
        $html = (string) $browser->getResponse()->getContent();
        $this->assertEscaped($html, 'approved change of a box');
        self::assertStringContainsString('the name “Box ' . self::ESCAPED, $html);
    }

    /**
     * "{puzzle} from your wishlist is for sale" (docs/features/quiet-notices.md): the puzzle's name
     */
    public function testBellRowOfAnOfferFromTheWishlist(): void
    {
        $browser = self::createClient();
        $connection = self::getContainer()->get(Connection::class);
        $connection->executeStatement(
            'UPDATE puzzle SET name = :name WHERE id = (SELECT puzzle_id FROM sell_swap_list_item WHERE id = :listing)',
            ['name' => self::PAYLOAD, 'listing' => SellSwapListItemFixture::SELLSWAP_08],
        );
        $connection->executeStatement('UPDATE player SET country = NULL WHERE id = ?', [PlayerFixture::PLAYER_REGULAR]);
        self::seedToldOffer(PlayerFixture::PLAYER_REGULAR, SellSwapListItemFixture::SELLSWAP_08);

        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);
        $row = $browser->request('GET', '/en/notifications')->filter('[data-testid="wishlist-offers-notification"]');
        self::assertCount(1, $row);
        $this->assertEscaped($row->outerHtml(), 'an offer from the wishlist');
    }

    /**
     * "On 10 June 2025 you finished {puzzle}" (docs/features/quiet-notices.md): the puzzle's name
     */
    public function testBellRowOfAPuzzleAYearAgo(): void
    {
        $browser = self::createClient();
        $connection = self::getContainer()->get(Connection::class);
        $connection->executeStatement('UPDATE puzzle SET name = :name WHERE id = (SELECT puzzle_id FROM puzzle_solving_time WHERE id = :time)', ['name' => self::PAYLOAD, 'time' => PuzzleSolvingTimeFixture::TIME_01]);
        $connection->insert('notification', [
            'id' => Uuid::uuid7()->toString(),
            'player_id' => PlayerFixture::PLAYER_REGULAR,
            'type' => NotificationType::YearAgo->value,
            'notified_at' => TestClock::now()->format('Y-m-d H:i:s'),
            'target_solving_time_id' => PuzzleSolvingTimeFixture::TIME_01,
        ]);

        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);
        $row = $browser->request('GET', '/en/notifications')->filter('[data-testid="year-ago-notification"]');
        self::assertCount(1, $row);
        $this->assertEscaped($row->outerHtml(), 'a puzzle a year ago');
    }

    /**
     * The organiser's bell row "New community photos at {event}" (docs/features/galleries.md §4.8, E3): the event's name
     */
    public function testBellRowOfNewCommunityPhotos(): void
    {
        $browser = self::createClient();
        $connection = self::getContainer()->get(Connection::class);
        $event = \SpeedPuzzling\Web\Tests\DataFixtures\OfficialResultsFixture::COMPETITION_RESULTS_CUP;
        $connection->executeStatement('UPDATE competition SET name = :name WHERE id = :id', ['name' => self::PAYLOAD, 'id' => $event]);
        $connection->executeStatement(
            "INSERT INTO notification (id, player_id, type, notified_at, target_competition_id) VALUES (:id, :player, 'EventCommunityPhotosAdded', " . \SpeedPuzzling\Web\Tests\TestClock::SQL_NOW . ", :event)",
            ['id' => \Ramsey\Uuid\Uuid::uuid7()->toString(), 'player' => PlayerFixture::PLAYER_WITH_STRIPE, 'event' => $event],
        );

        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_WITH_STRIPE);
        $browser->request('GET', '/en/notifications');
        self::assertResponseIsSuccessful();
        $this->assertEscaped((string) $browser->getResponse()->getContent(), 'new community photos');
    }

    /**
     * Comments (docs/features/home-feed/phase-4-comments.md "Text"): the comment's text in the thread, the bell row
     * (printed with raw - escaped by hand) and "Your comments"; the commenter's name and the puzzle's in the bell row
     */
    public function testCommentsInTheThreadTheBellRowAndYourComments(): void
    {
        $browser = self::createClient();
        $connection = self::getContainer()->get(Connection::class);
        $connection->executeStatement('UPDATE player SET name = :name WHERE id = :id', ['name' => self::PAYLOAD, 'id' => PlayerFixture::PLAYER_REGULAR]);

        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);
        $browser->request('POST', '/en/result/' . PuzzleSolvingTimeFixture::TIME_18 . '/comments', ['_token' => 'csrf-token', 'text' => self::PAYLOAD], server: ['HTTP_ACCEPT' => 'text/vnd.turbo-stream.html', 'HTTP_ORIGIN' => 'http://localhost']);
        self::assertResponseIsSuccessful();
        $this->assertEscaped((string) $browser->getResponse()->getContent(), 'the comment stream answer');

        $browser->request('GET', '/en/my-comments');
        $this->assertEscaped((string) $browser->getResponse()->getContent(), 'Your comments');

        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_WITH_FAVORITES);
        $browser->request('GET', '/en/result/' . PuzzleSolvingTimeFixture::TIME_18);
        $this->assertEscaped((string) $browser->getResponse()->getContent(), 'the thread');

        // The puzzle's name only for the bell row: the result detail's picture carries it in an alt attribute
        $connection->executeStatement(
            'UPDATE puzzle SET name = :name WHERE id = (SELECT puzzle_id FROM puzzle_solving_time WHERE id = :time)',
            ['name' => 'Puzzle ' . self::PAYLOAD, 'time' => PuzzleSolvingTimeFixture::TIME_18],
        );
        $browser->request('GET', '/en/notifications');
        self::assertResponseIsSuccessful();
        $content = (string) $browser->getResponse()->getContent();
        self::assertStringContainsString('data-notification-kind="comments"', $content, 'No comments row - no canary.');
        $this->assertEscaped($content, 'the comments bell row');
        self::assertStringContainsString('Puzzle ' . self::ESCAPED, $content, 'The comments row does not name its puzzle - no canary.');
    }

    /**
     * Puzzle Q&A (docs/features/home-feed/phase-5-puzzle-qa.md "Text"): a question, an answer and a tip on the puzzle
     * page, the question page, the stream answers; the bell rows (printed with raw - escaped by hand) name the asker /
     * answerer and the puzzle and quote the text
     */
    public function testPuzzleQuestionsAnswersTipsAndTheirBellRows(): void
    {
        $this->overrideFeatureFlagEnv('FEED_QA', true);

        try {
            $browser = self::createClient();
            $connection = self::getContainer()->get(Connection::class);
            $puzzleId = '018d0003-0000-0000-0000-000000000007';
            $connection->executeStatement('UPDATE player SET name = :name WHERE id IN (:regular, :stripe)', ['name' => self::PAYLOAD, 'regular' => PlayerFixture::PLAYER_REGULAR, 'stripe' => PlayerFixture::PLAYER_WITH_STRIPE]);
            $stream = ['HTTP_ACCEPT' => 'text/vnd.turbo-stream.html', 'HTTP_ORIGIN' => 'http://localhost'];
            // The ask and tip forms answer with a stream from the site modal only
            $modal = [...$stream, 'HTTP_TURBO_FRAME' => 'modal-frame'];

            // A question by PLAYER_REGULAR (routed to PLAYER_WITH_STRIPE, who solved the puzzle) and a tip
            TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);
            $browser->request('POST', '/en/puzzle/' . $puzzleId . '/questions/ask', ['_token' => 'csrf-token', 'text' => self::PAYLOAD, 'language' => 'en'], server: $modal);
            self::assertResponseIsSuccessful();
            $this->assertEscaped((string) $browser->getResponse()->getContent(), 'the ask stream answer');
            $browser->request('POST', '/en/puzzle/' . $puzzleId . '/tip', ['_token' => 'csrf-token', 'text' => self::PAYLOAD, 'language' => 'en'], server: $modal);
            self::assertResponseIsSuccessful();
            $this->assertEscaped((string) $browser->getResponse()->getContent(), 'the tip stream answer');

            $questionId = self::asText($connection->fetchOne("SELECT id::text FROM puzzle_qa_entry WHERE kind = 'question'"));

            // The puzzle page before its name carries the payload (the box picture's alt prints it, escaped)
            TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_WITH_STRIPE);
            $browser->request('GET', '/en/puzzle/' . $puzzleId);
            $this->assertEscaped((string) $browser->getResponse()->getContent(), 'the puzzle page section');

            // The routed solver: the bell row names the asker and quotes the question, then answers
            $connection->executeStatement('UPDATE puzzle SET name = :name WHERE id = :id', ['name' => 'Puzzle ' . self::PAYLOAD, 'id' => $puzzleId]);
            TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_WITH_STRIPE);
            $browser->request('GET', '/en/notifications');
            $content = (string) $browser->getResponse()->getContent();
            self::assertStringContainsString('data-notification-kind="puzzle-qa"', $content, 'No Q&A row - no canary.');
            $this->assertEscaped($content, 'the "asked" bell row');
            self::assertStringContainsString('Puzzle ' . self::ESCAPED, $content, 'The row does not name its puzzle - no canary.');

            // The question card on Home quotes the question and names the puzzle
            $crawler = $browser->request('GET', '/en/hub');
            self::assertCount(1, $crawler->filter('#feed-question-' . $questionId), 'No question card on Home - no canary.');
            $this->assertEscaped((string) $browser->getResponse()->getContent(), 'the Home question card');
            self::assertStringContainsString('Puzzle ' . self::ESCAPED, (string) $browser->getResponse()->getContent(), 'The card does not name its puzzle - no canary.');

            // "Your questions and tips": the routed solver's "Asked to you" names the asker and the puzzle and quotes the
            // question
            $crawler = $browser->request('GET', '/en/my-questions');
            self::assertCount(1, $crawler->filter('#qa-asked-' . $questionId), 'Nothing asked on /my-questions - no canary.');
            $this->assertEscaped((string) $browser->getResponse()->getContent(), '"Asked to you"');
            self::assertStringContainsString('Puzzle ' . self::ESCAPED, (string) $browser->getResponse()->getContent(), '"Asked to you" does not name its puzzle - no canary.');

            // The Q&A list page, both panes
            foreach (['questions', 'tips'] as $pane) {
                $browser->request('GET', '/en/puzzle/' . $puzzleId . '/tips-and-questions?kind=' . $pane);
                self::assertResponseIsSuccessful();
                $this->assertEscaped((string) $browser->getResponse()->getContent(), "the Q&A list ({$pane})");
            }

            $browser->request('POST', '/en/puzzle-qa/' . $questionId . '/answer', ['_token' => 'csrf-token', 'text' => self::PAYLOAD], server: $stream);
            self::assertResponseIsSuccessful();
            $this->assertEscaped((string) $browser->getResponse()->getContent(), 'the answer stream answer');

            $browser->request('GET', '/en/puzzle/' . $puzzleId . '/questions/' . $questionId);
            $this->assertEscaped((string) $browser->getResponse()->getContent(), 'the question page');

            // A guest reads the answered question, the tip and the answer anonymously ("As built: the guest view") - with
            // a plain puzzle name meanwhile, since the box picture's alt prints the name inside an <img> (escaped, but the
            // pattern below would read it as a stored XSS)
            $connection->executeStatement('UPDATE puzzle SET name = :name WHERE id = :id', ['name' => 'Plain puzzle', 'id' => $puzzleId]);
            $browser->restart();
            foreach (
                [
                'the guest puzzle page' => '/en/puzzle/' . $puzzleId,
                'the guest tips pane' => '/en/puzzle/' . $puzzleId . '/tips-and-questions?kind=tips',
                'the guest questions pane' => '/en/puzzle/' . $puzzleId . '/tips-and-questions?kind=questions',
                'the guest question page' => '/en/puzzle/' . $puzzleId . '/questions/' . $questionId,
                ] as $where => $url
            ) {
                $browser->request('GET', $url);
                self::assertResponseIsSuccessful($where);
                $this->assertEscaped((string) $browser->getResponse()->getContent(), $where);
            }

            $connection->executeStatement('UPDATE puzzle SET name = :name WHERE id = :id', ['name' => 'Puzzle ' . self::PAYLOAD, 'id' => $puzzleId]);

            // The asker's "answered" row names the answerer and quotes the answer
            TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);
            $browser->request('GET', '/en/notifications');
            $content = (string) $browser->getResponse()->getContent();
            self::assertStringContainsString('answered your question about', $content, 'No "answered" row - no canary.');
            $this->assertEscaped($content, 'the "answered" bell row');

            // The asker's own question and tip on "Your questions and tips", with the puzzle's name
            $crawler = $browser->request('GET', '/en/my-questions');
            self::assertCount(2, $crawler->filter('.qa-mine-own'), 'No own entries on /my-questions - no canary.');
            $this->assertEscaped((string) $browser->getResponse()->getContent(), 'own entries on "Your questions and tips"');

            // The asker marks the answer "This helped": the answerer's "helpful" row, and the routed solver's "asked" row
            // turns into its "has answers" variant - both name the asker and the puzzle
            $answerId = self::asText($connection->fetchOne("SELECT id::text FROM puzzle_qa_entry WHERE kind = 'answer'"));
            $browser->request('POST', '/en/puzzle-qa/' . $answerId . '/helpful', ['_token' => 'csrf-token', 'on' => '1'], server: ['HTTP_ORIGIN' => 'http://localhost']);
            self::assertSame(1, (int) self::asText($connection->fetchOne('SELECT COUNT(*)::text FROM puzzle_qa_helpful WHERE entry_id = :id', ['id' => $answerId])), 'Not marked - no canary.');
            TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_WITH_STRIPE);
            $browser->request('GET', '/en/notifications');
            $content = (string) $browser->getResponse()->getContent();
            self::assertStringContainsString('found your answer about', $content, 'No "helpful" row - no canary.');
            self::assertStringContainsString('has answers', $content, 'No "has answers" row - no canary.');
            $this->assertEscaped($content, 'the "helpful" and "has answers" bell rows');
        } finally {
            $this->restoreFeatureFlagEnv();
        }
    }

    /**
     * Puzzle Q&A's pushes and its report e-mail (docs/features/home-feed/phase-5-puzzle-qa.md "Read-side rules"):
     * - a push is plain text, built from the bell row's own words: the typed name, puzzle, question and answer arrive
     *   verbatim - never entity-escaped (the lock screen would show "&lt;"), never with the bell's markup (`<b>`);
     * - the moderation e-mail of a reported answer quotes its text, the question, the reporter's words and the author's
     *   name - escaped
     */
    public function testPuzzleQaPushBodiesAndTheReportEmail(): void
    {
        $this->overrideFeatureFlagEnv('FEED_QA', true);

        try {
            self::bootKernel();
            $container = self::getContainer();
            $connection = $container->get(Connection::class);
            $puzzleId = '018d0003-0000-0000-0000-000000000007';
            $connection->executeStatement('UPDATE player SET name = :name WHERE id IN (:regular, :stripe)', ['name' => self::PAYLOAD, 'regular' => PlayerFixture::PLAYER_REGULAR, 'stripe' => PlayerFixture::PLAYER_WITH_STRIPE]);
            $connection->executeStatement('UPDATE puzzle SET name = :name WHERE id = :id', ['name' => 'Puzzle ' . self::PAYLOAD, 'id' => $puzzleId]);

            // PLAYER_REGULAR asks (routed to PLAYER_WITH_STRIPE), PLAYER_WITH_STRIPE answers
            $question = self::asText($connection->fetchOne(
                "INSERT INTO puzzle_qa_entry (id, kind, puzzle_id, player_id, language, content, created_at, routed_at) VALUES (gen_uuid_v7(), 'question', :puzzle, :player, 'en', :text, " . TestClock::SQL_NOW . " - INTERVAL '1 hour', " . TestClock::SQL_NOW . ') RETURNING id::text',
                ['puzzle' => $puzzleId, 'player' => PlayerFixture::PLAYER_REGULAR, 'text' => 'Question ' . self::PAYLOAD],
            ));
            $answer = self::asText($connection->fetchOne(
                "INSERT INTO puzzle_qa_entry (id, kind, puzzle_id, player_id, question_id, language, content, created_at) VALUES (gen_uuid_v7(), 'answer', :puzzle, :player, :question, 'en', :text, " . TestClock::SQL_NOW . ') RETURNING id::text',
                ['puzzle' => $puzzleId, 'player' => PlayerFixture::PLAYER_WITH_STRIPE, 'question' => $question, 'text' => 'Answer ' . self::PAYLOAD],
            ));

            $rows = [
                'asked' => [PlayerFixture::PLAYER_WITH_STRIPE, 'PuzzleQuestionAsked', 'Question ' . self::PAYLOAD, 'Can you help ' . self::PAYLOAD],
                'answered' => [PlayerFixture::PLAYER_REGULAR, 'PuzzleQuestionAnswered', 'Answer ' . self::PAYLOAD, self::PAYLOAD . ' answered your question about Puzzle ' . self::PAYLOAD],
            ];

            foreach ($rows as $what => [$receiver, $type, $quoted, $named]) {
                $notificationId = self::asText($connection->fetchOne(
                    'INSERT INTO notification (id, player_id, type, notified_at, target_puzzle_qa_entry_id) VALUES (gen_uuid_v7(), :p, :type, ' . TestClock::SQL_NOW . ', :q) RETURNING id::text',
                    ['p' => $receiver, 'type' => $type, 'q' => $question],
                ));

                // The push worker has no viewer
                TestingViewer::signOut($container);
                $notification = $container->get(\SpeedPuzzling\Web\Query\GetNotifications::class)->oneForPlayer($receiver, $notificationId);
                self::assertNotNull($notification, "No {$what} row for the push - no canary.");
                $push = $container->get(\SpeedPuzzling\Web\Services\Push\PushComposer::class)->forNotification($notification, $notificationId, 'en');
                self::assertNotNull($push, "No {$what} push - no canary.");

                self::assertSame('Puzzle ' . self::PAYLOAD, $push->title, "the {$what} push is titled by the puzzle, verbatim");
                // The named person (the asker; the answer's author) and the quoted text, verbatim
                self::assertStringContainsString($named, $push->body, "the {$what} push names its person");
                self::assertStringContainsString($quoted, $push->body, "the {$what} push quotes the text verbatim");
                foreach (['&lt;', '&gt;', '&amp;', '<b>', '</b>', '<strong>'] as $markup) {
                    self::assertStringNotContainsString($markup, $push->title . $push->body, "the {$what} push carries {$markup}");
                }
            }

            // PLAYER_WITH_FAVORITES reports the answer with their own words
            $container->get(MessageBusInterface::class)->dispatch(new \SpeedPuzzling\Web\Message\ReportContent(
                PlayerFixture::PLAYER_WITH_FAVORITES,
                \SpeedPuzzling\Web\Value\ReportedContentType::PuzzleQaEntry,
                $answer,
                \SpeedPuzzling\Web\Value\ContentReportReason::Offensive,
                'Details ' . self::PAYLOAD,
            ));
            $emails = array_values(array_filter(
                self::getMailerMessages(),
                static fn (object $message): bool => $message instanceof \Symfony\Component\Mime\Email && str_contains((string) $message->getSubject(), 'puzzle_qa_entry'),
            ));
            self::assertCount(1, $emails, 'No report e-mail - no canary.');
            $html = (string) $emails[0]->getHtmlBody();
            $this->assertEscaped($html, 'the Q&A report e-mail');
            foreach (['Answer ' . self::ESCAPED, 'Question ' . self::ESCAPED, 'Details ' . self::ESCAPED, 'Puzzle ' . self::ESCAPED] as $field) {
                self::assertStringContainsString($field, $html, "the report e-mail does not quote {$field} escaped");
            }
        } finally {
            $this->restoreFeatureFlagEnv();
        }
    }

    /**
     * The puzzle database's starting view (docs/features/puzzle-overview/popular-puzzles.md): a puzzle's name on its
     * row (next to "N pieces", a raw translation) and its Trending tile, an event's name and place on its card
     */
    /**
     * The two bell rows of phase 3 (docs/features/home-feed/phase-3-reactions-share.md): "Anna applauded your finish of
     * …" names the applauder and the puzzle, "Anna was faster than you on …" the finisher and the puzzle
     */
    public function testBellRowsOfReactionsAndFasterThanYou(): void
    {
        $browser = self::createClient();
        $container = self::getContainer();
        $connection = $container->get(Connection::class);
        $connection->executeStatement('UPDATE player SET name = :name WHERE id = :id', ['name' => self::PAYLOAD, 'id' => PlayerFixture::PLAYER_REGULAR]);

        // Applause on PLAYER_WITH_FAVORITES's solo time, whose puzzle gets the payload too
        $connection->executeStatement(
            'UPDATE puzzle SET name = :name WHERE id = (SELECT puzzle_id FROM puzzle_solving_time WHERE id = :time)',
            ['name' => 'Puzzle ' . self::PAYLOAD, 'time' => PuzzleSolvingTimeFixture::TIME_18],
        );
        $container->get('limiter.reaction_notify_per_reactor')->create(strtolower(PlayerFixture::PLAYER_REGULAR) . '|' . PuzzleSolvingTimeFixture::TIME_18)->reset();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);
        $browser->request('POST', '/en/result/' . PuzzleSolvingTimeFixture::TIME_18 . '/react', ['_token' => 'csrf-token', 'kind' => 'applause', 'on' => '1'], server: ['HTTP_ACCEPT' => 'text/vnd.turbo-stream.html', 'HTTP_ORIGIN' => 'http://localhost']);
        self::assertResponseIsSuccessful();

        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_WITH_FAVORITES);
        $browser->request('GET', '/en/notifications');
        self::assertResponseIsSuccessful();
        $content = (string) $browser->getResponse()->getContent();
        self::assertStringContainsString('data-notification-kind="reactions"', $content, 'No reactions row - no canary.');
        $this->assertEscaped($content, 'the reactions bell row');
        self::assertStringContainsString('Puzzle ' . self::ESCAPED, $content, 'The reactions row does not name its puzzle - no canary.');
        self::assertStringNotContainsString('want this puzzle', $content, 'The reactions row mentions the wants.');
        self::assertStringNotContainsString('wants this puzzle', $content, 'The reactions row mentions the wants.');

        // A time PLAYER_REGULAR (payload-named) added with the reader, and the bell's line with their face
        foreach (['TimeAddedWithYou', 'SubscribedPlayerAddedTime'] as $type) {
            $connection->executeStatement(
                'INSERT INTO notification (id, type, notified_at, player_id, target_solving_time_id) VALUES (:id, :type, ' . TestClock::SQL_NOW . ', :player, :time)',
                ['id' => Uuid::uuid7()->toString(), 'type' => $type, 'player' => PlayerFixture::PLAYER_WITH_FAVORITES, 'time' => PuzzleSolvingTimeFixture::TIME_01],
            );
        }
        $connection->executeStatement(
            'UPDATE puzzle SET name = :name WHERE id = (SELECT puzzle_id FROM puzzle_solving_time WHERE id = :time)',
            ['name' => 'Puzzle ' . self::PAYLOAD, 'time' => PuzzleSolvingTimeFixture::TIME_01],
        );
        $crawler = $browser->request('GET', '/en/notifications');
        self::assertCount(1, $crawler->filter('.ntf-row[data-type="TimeAddedWithYou"]'), 'No row of the added time - no canary.');
        self::assertGreaterThan(0, $crawler->filter('.ntf-times-line .lb-avatar')->count(), 'No line with a face - no canary.');
        $this->assertEscaped((string) $browser->getResponse()->getContent(), 'the added time and the line for the times');

        // The same row while the puzzle is secret: a sentence of its own, with the name alone
        $hidePuzzle = 'UPDATE puzzle SET hide_until = CAST(:until AS timestamp) WHERE id = (SELECT puzzle_id FROM puzzle_solving_time WHERE id = :time)';
        $connection->executeStatement($hidePuzzle, ['until' => TestClock::now()->modify('+2 days')->format('Y-m-d H:i:s'), 'time' => PuzzleSolvingTimeFixture::TIME_01]);
        $row = $browser->request('GET', '/en/notifications')->filter('.ntf-row[data-type="TimeAddedWithYou"]');
        self::assertStringContainsString(self::PAYLOAD . ' added a result with you.', $row->text(), 'No name in the secret puzzle\'s row - no canary.');
        $this->assertEscaped((string) $browser->getResponse()->getContent(), 'the added time of a secret puzzle');
        $connection->executeStatement($hidePuzzle, ['until' => null, 'time' => PuzzleSolvingTimeFixture::TIME_01]);

        // "Faster than you": PLAYER_REGULAR's (payload-named) finish beats PLAYER_WITH_STRIPE's earlier best
        /** @var string $puzzle */
        $puzzle = $connection->fetchOne('SELECT id FROM puzzle p WHERE NOT EXISTS (SELECT 1 FROM puzzle_solving_time t WHERE t.puzzle_id = p.id) AND p.hide_until IS NULL ORDER BY id LIMIT 1');
        $connection->executeStatement('UPDATE puzzle SET name = :name WHERE id = :id', ['name' => 'Puzzle ' . self::PAYLOAD, 'id' => $puzzle]);
        $this->insertTime($connection, PlayerFixture::PLAYER_WITH_STRIPE, $puzzle, 3000, 60 * 24 * 3);
        $finish = $this->insertTime($connection, PlayerFixture::PLAYER_REGULAR, $puzzle, 2500, 30);
        $connection->executeStatement(
            "INSERT INTO notification (id, type, notified_at, player_id, target_solving_time_id, actor_player_id) VALUES (:id, 'FasterThanYou', " . TestClock::SQL_NOW . ', :player, :time, :actor)',
            ['id' => Uuid::uuid7()->toString(), 'player' => PlayerFixture::PLAYER_WITH_STRIPE, 'time' => $finish, 'actor' => PlayerFixture::PLAYER_REGULAR],
        );

        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_WITH_STRIPE);
        $browser->request('GET', '/en/notifications');
        self::assertResponseIsSuccessful();
        $content = (string) $browser->getResponse()->getContent();
        self::assertStringContainsString('data-notification-kind="faster"', $content, 'No "faster than you" row - no canary.');
        $this->assertEscaped($content, 'the "faster than you" bell row');
        self::assertStringContainsString('Puzzle ' . self::ESCAPED, $content, 'The "faster than you" row does not name its puzzle - no canary.');
    }

    /**
     * Applause and "faster than you" of several finishes in one row (docs/features/notifications.md "Folding"): the
     * sentence with the names, the puzzles' names under it and the finishes inside
     */
    public function testBellRowsThatFoldApplauseAndFasterThanYou(): void
    {
        $browser = self::createClient();
        $connection = self::getContainer()->get(Connection::class);
        $reader = PlayerFixture::PLAYER_WITH_STRIPE;
        $connection->executeStatement('UPDATE player SET name = :name WHERE id = :id', ['name' => self::PAYLOAD, 'id' => PlayerFixture::PLAYER_REGULAR]);
        /** @var list<string> $puzzles */
        $puzzles = $connection->fetchFirstColumn('SELECT id FROM puzzle p WHERE NOT EXISTS (SELECT 1 FROM puzzle_solving_time t WHERE t.puzzle_id = p.id) AND p.hide_until IS NULL ORDER BY id LIMIT 2');
        self::assertCount(2, $puzzles);

        foreach ($puzzles as $puzzle) {
            $connection->executeStatement('UPDATE puzzle SET name = :name WHERE id = :id', ['name' => 'Puzzle ' . self::PAYLOAD, 'id' => $puzzle]);
            $mine = $this->insertTime($connection, $reader, $puzzle, 3000, 60 * 24 * 3);
            $theirs = $this->insertTime($connection, PlayerFixture::PLAYER_REGULAR, $puzzle, 2500, 30);
            $connection->executeStatement(
                "INSERT INTO result_reaction (id, solving_time_id, player_id, kind, created_at) VALUES (:id, :time, :player, 'applause', " . TestClock::SQL_NOW . ')',
                ['id' => Uuid::uuid7()->toString(), 'time' => $mine, 'player' => PlayerFixture::PLAYER_REGULAR],
            );

            foreach (['ResultReactions' => $mine, 'FasterThanYou' => $theirs] as $type => $time) {
                $connection->executeStatement(
                    'INSERT INTO notification (id, type, notified_at, player_id, target_solving_time_id, actor_player_id) VALUES (:id, :type, ' . TestClock::SQL_NOW . ', :player, :time, :actor)',
                    ['id' => Uuid::uuid7()->toString(), 'type' => $type, 'player' => $reader, 'time' => $time, 'actor' => $type === 'FasterThanYou' ? PlayerFixture::PLAYER_REGULAR : null],
                );
            }
        }

        TestingLogin::asPlayer($browser, $reader);
        $list = $browser->request('GET', '/en/notifications');
        self::assertResponseIsSuccessful();

        foreach (['applause', 'faster'] as $kind) {
            $fold = $list->filter('[data-fold^="' . $kind . '-you-"]');
            self::assertCount(1, $fold, $kind . ': no fold - no canary.');
            self::assertStringContainsString(self::PAYLOAD, $fold->filter('.ntf-fold-line')->text(), $kind . ' does not name the player - no canary.');
            self::assertStringContainsString('Puzzle ' . self::PAYLOAD, $fold->text(), $kind . ' does not name its puzzles - no canary.');
        }

        $this->assertEscaped((string) $browser->getResponse()->getContent(), 'the folded rows');
    }

    public function testPuzzleDatabaseStartingView(): void
    {
        $browser = self::createClient();
        self::quietFixtures();
        self::clearPopularCache();
        $players = self::seedPopularPlayers(30);

        try {
            $eventId = self::seedPopularEvent('Event ' . self::PAYLOAD);
            self::getContainer()->get(Connection::class)->executeStatement(
                'UPDATE competition SET location = :location WHERE id = :id',
                ['location' => 'Town ' . self::PAYLOAD, 'id' => $eventId],
            );

            // The first 10 rows, then 4 more Trending shows: the typed name on a row (through its event) and on a tile
            self::seedPopularResults(self::seedPopularPuzzle('Puzzle ' . self::PAYLOAD), array_slice($players, 0, 30), competitionId: $eventId);
            foreach (range(1, 9) as $i) {
                self::seedPopularResults(self::seedPopularPuzzle("Crowd {$i}"), array_slice($players, 0, 25));
            }
            foreach (range(1, 4) as $i) {
                self::seedPopularResults(self::seedPopularPuzzle("Tile {$i}" . ($i === 1 ? ' ' . self::PAYLOAD : '')), array_slice($players, 0, 12));
            }

            self::getContainer()->get(PopularPuzzles::class)->refresh();

            $browser->request('GET', '/en/puzzle');
            self::assertResponseIsSuccessful();
            $content = (string) $browser->getResponse()->getContent();
            $this->assertEscaped($content, 'the starting view');
            self::assertStringContainsString('>Puzzle ' . self::ESCAPED . '</a>', $content, 'The row does not name its puzzle - no canary.');
            self::assertStringContainsString('Tile 1 ' . self::ESCAPED, $content, 'Trending does not name its puzzle - no canary.');
            self::assertStringContainsString('Event ' . self::ESCAPED, $content, 'The events card does not name its event - no canary.');
            self::assertStringContainsString('Town ' . self::ESCAPED, $content, 'The events card does not show its place - no canary.');
        } finally {
            self::clearPopularCache();
        }
    }

    /**
     * "Most solved: {puzzle} (12 puzzlers)" of "Your week": a translation printed raw around the puzzle's link
     */
    public function testTheMostSolvedPuzzleOfYourWeek(): void
    {
        $browser = self::createClient();
        $puzzleId = self::seedPopularPuzzle('Puzzle ' . self::PAYLOAD);
        self::seedPopularResults($puzzleId, self::seedPopularPlayers(30), trackedAgo: '-0 seconds', finishedAgo: '-0 seconds');
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);

        $crawler = $browser->request('GET', '/en/my/activity');
        self::assertResponseIsSuccessful();
        $this->assertEscaped((string) $browser->getResponse()->getContent(), 'the most solved puzzle');

        // Only the name is the link
        $sentence = $crawler->filter('#community p');
        self::assertSame('Most solved: Puzzle ' . self::PAYLOAD . ' (30 puzzlers)', $sentence->text());
        self::assertSame('Puzzle ' . self::PAYLOAD, $sentence->filter('a[href="/en/puzzle/' . $puzzleId . '"]')->text());
    }

    /**
     * "Bringing to {event} · {days}" on the marketplace's cards: a translation printed raw around the event's name
     */
    public function testEventOnTheMarketplaceCards(): void
    {
        $browser = self::createClient();
        self::getContainer()->get(Connection::class)->executeStatement(
            'UPDATE competition SET name = :name, shortcut = NULL WHERE id = :id',
            ['name' => 'Swap Fair ' . self::PAYLOAD, 'id' => MarketplaceEventFixture::COMPETITION_SWAP_FAIR],
        );

        $browser->request('GET', '/en/marketplace');
        self::assertResponseIsSuccessful();
        $content = (string) $browser->getResponse()->getContent();
        self::assertStringContainsString('<span class="offer-event-name">Swap Fair ' . self::ESCAPED . '</span>', $content, 'no card names the event - no canary');
        $this->assertEscaped($content, 'event on the marketplace cards');
    }

    /**
     * The site search (docs/features/site-search.md): the typed text inside "No matches for …" (a translation), a
     * player's name and an organizer's name in the results - on the fragment (overlay, native screen) and the page
     */
    public function testSiteSearch(): void
    {
        $browser = self::createClient();
        $connection = self::getContainer()->get(Connection::class);

        foreach (['/en/search/results?q=', '/en/search?q='] as $url) {
            $browser->request('GET', $url . rawurlencode(self::PAYLOAD));
            self::assertResponseIsSuccessful();
            $this->assertEscaped((string) $browser->getResponse()->getContent(), "site search no-match text ({$url})");
        }

        $connection->executeStatement('UPDATE player SET name = :name WHERE id = :id', ['name' => 'Zyxwvut ' . self::PAYLOAD, 'id' => PlayerFixture::PLAYER_ADMIN]);
        $connection->executeStatement('UPDATE organization SET name = :name WHERE id = :id', ['name' => 'Zyxwvut Club ' . self::PAYLOAD, 'id' => OrganizationFixture::ORGANIZATION_RIVERBEND]);

        foreach (['/en/search/results?q=zyxwvut', '/en/search?q=zyxwvut'] as $url) {
            $browser->request('GET', $url);
            self::assertResponseIsSuccessful();
            $content = (string) $browser->getResponse()->getContent();
            self::assertStringContainsString('Zyxwvut</span> ' . self::ESCAPED, $content, "{$url}: the player is not found - no canary");
            self::assertStringContainsString('Zyxwvut</span> Club ' . self::ESCAPED, $content, "{$url}: the organizer is not found - no canary");
            $this->assertEscaped($content, "site search results ({$url})");
        }
    }

    /**
     * An artist found by one of its other names (docs/features/artists/other-names.md): "Matched: …" in the site search
     * is a translation printed raw, the other name inside it is typed text (a merge keeps a player's typed name)
     */
    public function testArtistOtherNameInTheSiteSearch(): void
    {
        $browser = self::createClient();
        self::getContainer()->get(Connection::class)->executeStatement(
            'UPDATE artist SET other_names = :names, other_name_keys = :keys WHERE id = :id',
            ['names' => json_encode(['Qwzrtk ' . self::PAYLOAD]), 'keys' => "\nqwzrtk " . strtolower(self::PAYLOAD) . "\n", 'id' => ArtistFixture::ARTIST_CLARA],
        );

        foreach (['/en/search/results?q=qwzrtk', '/en/search?q=qwzrtk'] as $url) {
            $browser->request('GET', $url);
            self::assertResponseIsSuccessful();
            $content = (string) $browser->getResponse()->getContent();
            self::assertStringContainsString(ArtistFixture::ARTIST_CLARA_NAME, $content, "{$url}: the artist is not found - no canary");
            $this->assertEscaped($content, "site search artist other name ({$url})");
        }
    }

    /**
     * The newsletter landing pages print the address from the signed link inside a translation
     */
    public function testNewsletterUnsubscribePage(): void
    {
        $browser = self::createClient();
        $email = 'x' . self::PAYLOAD . '@example.com';
        $token = self::getContainer()->get(NewsletterTokenSigner::class)
            ->generateUnsubscribeToken(NewsletterAudience::Player, PlayerFixture::PLAYER_REGULAR, $email);

        $browser->request('GET', '/en/newsletter/unsubscribe/' . $token);

        self::assertResponseIsSuccessful();
        $this->assertEscaped((string) $browser->getResponse()->getContent(), 'newsletter unsubscribe');
    }

    public function testEmailPreferencesPage(): void
    {
        $browser = self::createClient();
        $email = 'x' . self::PAYLOAD . '@example.com';
        self::getContainer()->get(Connection::class)->executeStatement(
            'UPDATE user_account SET email = :email WHERE user_id = (SELECT user_id FROM player WHERE id = :id)',
            ['email' => $email, 'id' => PlayerFixture::PLAYER_REGULAR],
        );
        $token = self::getContainer()->get(NewsletterTokenSigner::class)
            ->generatePreferencesToken(NewsletterAudience::Player, PlayerFixture::PLAYER_REGULAR, $email);

        $browser->request('GET', '/en/email-preferences/' . $token);

        self::assertResponseIsSuccessful();
        $this->assertEscaped((string) $browser->getResponse()->getContent(), 'e-mail preferences');
    }

    /**
     * An organization's name in the events page's "by …" (series lines and one-time event rows, raw-printed translations)
     * and on its organizer card (docs/features/events-page/README.md "Organizers")
     */
    /**
     * A pair's/team's name and its members' names typed by the organiser (docs/features/online-competitions/
     * join-link.md §3.3): a member's personal page (top bar, welcome card) and the organiser's personal links page
     */
    public function testOnlineTeamAndMemberNames(): void
    {
        $browser = self::createClient();
        $team = $this->seedTeam(RoundCategory::Team, ['Member ' . self::PAYLOAD, 'Second Member'], 'Team ' . self::PAYLOAD);

        $browser->request('GET', '/en/compete/' . $team['members'][1]['token']);
        self::assertResponseIsSuccessful();
        $this->assertEscaped((string) $browser->getResponse()->getContent(), 'compete page of a team member');

        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_ADMIN);
        $browser->request('GET', '/en/online-competitions/' . $team['competitionId'] . '/links');
        self::assertResponseIsSuccessful();
        $this->assertEscaped((string) $browser->getResponse()->getContent(), 'online personal links page');
    }

    /**
     * Messages of an online round (venue-parts.md §2): a name and a text typed by a puzzler and a host's message, in the
     * control room's box and its list part - on the puzzler's phone the panel sets them with textContent
     * (tests/online-messages-panel-harness.mjs)
     */
    public function testOnlineRoundMessagesForTheHosts(): void
    {
        $browser = self::createClient();
        $connection = self::getContainer()->get(Connection::class);
        $connection->executeStatement('UPDATE competition_participant SET name = :name WHERE id = :id', ['name' => 'Arthur ' . self::PAYLOAD, 'id' => OnlineRoundsFixture::PARTICIPANT_ANONYMOUS]);
        $connection->executeStatement(
            "INSERT INTO online_message (id, competition_id, round_id, channel, kind, participant_id, author_id, text, received_at, seq)
             VALUES (gen_uuid_v7(), :competition, :round, 'to_hosts', 'text', :participant, NULL, :text, " . TestClock::SQL_NOW . ", NULL),
                    (gen_uuid_v7(), :competition, :round, 'to_all', 'text', NULL, NULL, :text, " . TestClock::SQL_NOW . ', 1)',
            ['competition' => OnlineRoundsFixture::COMPETITION_ONLINE_TEST_CUP, 'round' => OnlineRoundsFixture::ROUND_ONLINE_SOLO, 'participant' => OnlineRoundsFixture::PARTICIPANT_ANONYMOUS, 'text' => 'Help ' . self::PAYLOAD],
        );
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_ADMIN);

        foreach (['/control' => 'control room', '/messages' => 'messages list'] as $page => $surface) {
            $browser->request('GET', '/en/online-rounds/' . OnlineRoundsFixture::ROUND_ONLINE_SOLO . $page);
            self::assertResponseIsSuccessful();
            $content = (string) $browser->getResponse()->getContent();
            self::assertStringContainsString('Arthur ', $content, 'No message listed - no canary: ' . $surface);
            $this->assertEscaped($content, $surface);
        }
    }

    /**
     * The lounge's moderation page (venue-parts.md §4): a chat line and a report typed by a puzzler, their name, a host's
     * line - on the puzzler's phone the lounge panel sets them with textContent (tests/online-lounge-panel-harness.mjs)
     */
    public function testTheLoungesModerationPage(): void
    {
        $browser = self::createClient();
        $connection = self::getContainer()->get(Connection::class);
        $connection->executeStatement('UPDATE competition_participant SET name = :name WHERE id = :id', ['name' => 'Arthur ' . self::PAYLOAD, 'id' => OnlineRoundsFixture::PARTICIPANT_ANONYMOUS]);
        $round = self::getContainer()->get(\SpeedPuzzling\Web\Repository\CompetitionRoundRepository::class)->get(OnlineRoundsFixture::ROUND_ONLINE_SOLO);
        $scope = \SpeedPuzzling\Web\Value\LiveVideoScope::hall($round)->value;
        $line = Uuid::uuid7()->toString();
        $connection->executeStatement(
            "INSERT INTO online_message (id, competition_id, round_id, channel, kind, participant_id, author_id, text, received_at, seq, scope, scope_seq)
             VALUES (:line, :competition, :round, 'lounge', 'text', :participant, NULL, :text, " . TestClock::SQL_NOW . ", NULL, :scope, 1),
                    (gen_uuid_v7(), :competition, :round, 'lounge', 'text', NULL, :host, :text, " . TestClock::SQL_NOW . ', NULL, :scope, 2)',
            ['line' => $line, 'competition' => OnlineRoundsFixture::COMPETITION_ONLINE_TEST_CUP, 'round' => OnlineRoundsFixture::ROUND_ONLINE_SOLO, 'participant' => OnlineRoundsFixture::PARTICIPANT_ANONYMOUS, 'host' => PlayerFixture::PLAYER_ADMIN, 'text' => 'Rude ' . self::PAYLOAD, 'scope' => $scope],
        );
        $connection->executeStatement(
            'INSERT INTO online_message_report (id, message_id, reporter_id, text, reported_at) VALUES (gen_uuid_v7(), :line, :reporter, :text, ' . TestClock::SQL_NOW . ')',
            ['line' => $line, 'reporter' => OnlineRoundsFixture::PARTICIPANT_CONNECTED, 'text' => 'Rude ' . self::PAYLOAD],
        );
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_ADMIN);

        foreach (['' => 'moderation page', '/list' => 'moderation lists'] as $part => $surface) {
            $browser->request('GET', '/en/online-competitions/' . OnlineRoundsFixture::COMPETITION_ONLINE_TEST_CUP . '/moderation' . $part);
            self::assertResponseIsSuccessful($surface);
            $content = (string) $browser->getResponse()->getContent();
            self::assertStringContainsString('Rude ', $content, 'No line listed - no canary: ' . $surface);
            $this->assertEscaped($content, $surface);
        }
    }

    /**
     * A lounge table (F3, venue-parts.md §4 "Tables") on the hosts' moderation lists: its name and a line of its chat are a
     * puzzler's text (on the puzzler's phone lounge_tables.js sets both with textContent - tests/online-lounge-panel-harness.mjs)
     */
    public function testALoungeTableOnTheModerationPage(): void
    {
        $browser = self::createClient();
        $connection = self::getContainer()->get(Connection::class);
        $connection->executeStatement("UPDATE competition_round SET starts_at = '2026-10-14 11:30:00', stopwatch_status = 'stopped', stopwatch_started_at = '2026-10-14 11:30:00', stopwatch_stopped_at = '2026-10-14 11:40:00' WHERE id = :id", ['id' => OnlineRoundsFixture::ROUND_ONLINE_SOLO]);
        $connection->executeStatement("UPDATE competition_round SET starts_at = '2026-10-01 10:00:00' WHERE competition_id = :competition AND id <> :id", ['competition' => OnlineRoundsFixture::COMPETITION_ONLINE_TEST_CUP, 'id' => OnlineRoundsFixture::ROUND_ONLINE_SOLO]);
        $round = self::getContainer()->get(\SpeedPuzzling\Web\Repository\CompetitionRoundRepository::class)->get(OnlineRoundsFixture::ROUND_ONLINE_SOLO);
        $scope = \SpeedPuzzling\Web\Value\LiveVideoScope::hall($round)->value;
        $bus = self::getContainer()->get(MessageBusInterface::class);
        $tableId = Uuid::uuid7()->toString();
        $bus->dispatch(new \SpeedPuzzling\Web\Message\OpenOnlineTable($tableId, OnlineRoundsFixture::COMPETITION_ONLINE_TEST_CUP, $scope, OnlineRoundsFixture::ROUND_ONLINE_SOLO, OnlineRoundsFixture::PARTICIPANT_ANONYMOUS, 'T ' . self::PAYLOAD, false));
        $bus->dispatch(new \SpeedPuzzling\Web\Message\SendLoungeMessage(Uuid::uuid7()->toString(), OnlineRoundsFixture::COMPETITION_ONLINE_TEST_CUP, $scope, OnlineRoundsFixture::ROUND_ONLINE_SOLO, OnlineRoundsFixture::PARTICIPANT_ANONYMOUS, null, 'Rude at the table ' . self::PAYLOAD, $tableId));
        // The host visits it: the table's chat is shown on the lists
        $bus->dispatch(new \SpeedPuzzling\Web\Message\VisitOnlineTable(OnlineRoundsFixture::COMPETITION_ONLINE_TEST_CUP, $scope, $tableId, PlayerFixture::PLAYER_ADMIN));
        self::getContainer()->get(\SpeedPuzzling\Web\Services\Lounge\LoungeVenue::class)->forget($scope);
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_ADMIN);

        $browser->request('GET', '/en/online-competitions/' . OnlineRoundsFixture::COMPETITION_ONLINE_TEST_CUP . '/moderation/list');
        self::assertResponseIsSuccessful();
        $content = (string) $browser->getResponse()->getContent();
        self::assertStringContainsString('data-moderation-visiting="' . $tableId . '"', $content, 'The visit is not shown - no canary.');
        self::assertStringContainsString('Rude at the table ', $content, 'The table\'s line is not listed - no canary.');
        self::assertStringContainsString('T ' . self::ESCAPED, $content, 'The table\'s name is not listed - no canary.');
        $this->assertEscaped($content, 'moderation lists with a table');
    }

    /**
     * The join link's pages (join-link.md §3.4): the event's and the round's names on the form, the joiner's and their
     * partner's and team's names on "You're in"
     */
    public function testOnlineJoinPages(): void
    {
        $browser = self::createClient(server: ['HTTPS' => 'on', 'HTTP_ORIGIN' => 'https://localhost']);
        $connection = self::getContainer()->get(Connection::class);
        $competitionId = OnlineRoundsFixture::COMPETITION_ONLINE_TEST_CUP;
        $connection->executeStatement('UPDATE competition SET name = :name WHERE id = :id', ['name' => 'Cup ' . self::PAYLOAD, 'id' => $competitionId]);
        $connection->executeStatement('UPDATE competition_round SET name = :name WHERE id = :id', ['name' => 'Round ' . self::PAYLOAD, 'id' => OnlineRoundsFixture::ROUND_ONLINE_SOLO]);
        self::getContainer()->get(MessageBusInterface::class)->dispatch(new EnableOnlineJoin($competitionId));
        $token = $connection->fetchOne('SELECT online_join_token FROM competition WHERE id = :id', ['id' => $competitionId]);
        self::assertIsString($token);

        $browser->request('GET', '/en/join/' . $token);
        self::assertResponseIsSuccessful();
        $this->assertEscaped((string) $browser->getResponse()->getContent(), 'join page');

        $browser->request('POST', '/en/join/' . $token, [
            '_token' => 'csrf-token',
            'action' => 'join',
            'round' => OnlineRoundsFixture::ROUND_ONLINE_SOLO,
            'name' => 'Anna ' . self::PAYLOAD,
            'cf-turnstile-response' => TurnstileHttpMock::PASSING_JOIN_TOKEN,
        ]);
        self::assertResponseStatusCodeSame(303);
        $browser->followRedirect();
        self::assertResponseIsSuccessful();
        $this->assertEscaped((string) $browser->getResponse()->getContent(), 'join page "You\'re in"');
    }

    /**
     * The organiser's own questions of a registration (registration.md "Own questions"): their words, the round's name in a
     * ready-made question and what people answered - on the form, a refused one and "Your registration", to change and to read
     */
    public function testTheOrganisersOwnQuestionsOfARegistration(): void
    {
        $browser = self::createClient();
        $browser->disableReboot();
        $connection = self::getContainer()->get(Connection::class);
        $event = CompetitionFixture::COMPETITION_CZECH_NATIONALS_2024;
        $round = CompetitionRoundFixture::ROUND_CZECH_FINAL;
        $connection->executeStatement("UPDATE competition SET name = ?, registration_managed = true, registration_opens_at = NULL, registration_closes_at = NULL, date_from = '2026-12-13', date_to = NULL WHERE id = ?", ['Cup ' . self::PAYLOAD, $event]);
        $connection->executeStatement("UPDATE competition_round SET name = ?, category = 'duo' WHERE id = ?", ['Pairs ' . self::PAYLOAD, $round]);
        $draft = static fn (string $what): RegistrationQuestionDraft => new RegistrationQuestionDraft($what . ' ' . self::PAYLOAD, 'Help ' . self::PAYLOAD, options: [new RegistrationQuestionOptionDraft('One ' . self::PAYLOAD), new RegistrationQuestionOptionDraft('Two')], maxPeople: 5);
        $questions = [];

        foreach ([RegistrationQuestionKind::ShortText, RegistrationQuestionKind::LongText, RegistrationQuestionKind::OneOfList, RegistrationQuestionKind::SeveralOfList, RegistrationQuestionKind::People, RegistrationQuestionKind::Number] as $kind) {
            $questions[$kind->value] = Uuid::uuid7();
            self::getContainer()->get(MessageBusInterface::class)->dispatch(new AddRegistrationQuestion($event, $questions[$kind->value], $kind, $draft($kind->value)));
        }

        $questions['pair'] = Uuid::uuid7();
        self::getContainer()->get(MessageBusInterface::class)->dispatch(new AddRegistrationQuestion($event, $questions['pair'], RegistrationQuestionKind::PairOrTeam, new RegistrationQuestionDraft(asksTeamName: true, asksPeople: true, roundIds: [$round])));
        self::getContainer()->get(EntityManagerInterface::class)->clear();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_ADMIN);

        foreach (['', '/questions/preview', '/questions/' . $questions['short_text']] as $page) {
            $browser->request('GET', '/en/manage-event-registration/' . $event . $page);
            self::assertResponseIsSuccessful();
            $this->assertEscaped((string) $browser->getResponse()->getContent(), 'organiser\'s own questions ' . $page);
        }

        $own = [];

        foreach (['short_text', 'long_text', 'people', 'pair'] as $kind) {
            $own[$questions[$kind]->toString()] = ['asked' => '1', 'text' => 'Typed ' . self::PAYLOAD, 'people' => ['Kim ' . self::PAYLOAD]];
        }

        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_ADMIN);
        $crawler = $browser->request('GET', '/en/join-event/' . $event);
        self::assertCount(7, $crawler->filter('[data-registration-question]'), 'No questions - no canary');
        $this->assertEscaped((string) $browser->getResponse()->getContent(), 'join page with own questions');

        $token = $crawler->filter('[data-registration-confirm] input[name="_token"]')->attr('value');
        $browser->request('POST', '/en/join-event/' . $event, ['self_join' => '1', '_token' => $token, 'own' => [...$own, $questions['number']->toString() => ['asked' => '1', 'text' => self::PAYLOAD]]]);
        self::assertResponseStatusCodeSame(422);
        self::assertSelectorExists('[data-registration-mistakes="1"]');
        $this->assertEscaped((string) $browser->getResponse()->getContent(), 'join page refused for an own question');

        $browser->request('POST', '/en/join-event/' . $event, ['self_join' => '1', '_token' => $token, 'own' => $own]);
        self::assertResponseRedirects();
        $browser->request('GET', '/en/my-registration/' . $event);
        self::assertSelectorExists('[data-own-answers="answered"] [data-registration-question="pair_or_team"]');
        $this->assertEscaped((string) $browser->getResponse()->getContent(), 'your registration');

        // Whom to write to: the organisation's page, else the event's own address
        $connection->executeStatement('UPDATE competition SET link = ? WHERE id = ?', ['https://example.com/?' . self::PAYLOAD, $event]);
        self::getContainer()->get(EntityManagerInterface::class)->clear();
        $browser->request('GET', '/en/my-registration/' . $event);
        self::assertSelectorExists('[data-registration-contact] a[href^="https://example.com/?"]');
        $this->assertEscaped((string) $browser->getResponse()->getContent(), 'your registration with the event\'s address');
        $connection->executeStatement('UPDATE organization SET name = ? WHERE id = ?', ['Club ' . self::PAYLOAD, OrganizationFixture::ORGANIZATION_RIVERBEND]);
        $connection->executeStatement('UPDATE competition SET organization_id = ? WHERE id = ?', [OrganizationFixture::ORGANIZATION_RIVERBEND, $event]);
        self::getContainer()->get(EntityManagerInterface::class)->clear();
        $browser->request('GET', '/en/my-registration/' . $event);
        self::assertSelectorExists('[data-registration-contact] a[href$="' . OrganizationFixture::ORGANIZATION_RIVERBEND_SLUG . '"]');
        $this->assertEscaped((string) $browser->getResponse()->getContent(), 'your registration with an organisation');

        // In a pair the organisers put together, its name typed by somebody in it
        $pair = Uuid::uuid7()->toString();
        $connection->insert('competition_team', ['id' => $pair, 'round_id' => $round, 'name' => 'Team ' . self::PAYLOAD]);
        $connection->executeStatement('INSERT INTO competition_participant_round (id, participant_id, round_id, team_id) SELECT ?, id, ?, ? FROM competition_participant WHERE competition_id = ? AND player_id = ?', [Uuid::uuid7()->toString(), $round, $pair, $event, PlayerFixture::PLAYER_ADMIN]);
        $browser->request('GET', '/en/my-registration/' . $event);
        self::assertSelectorExists('[data-registration-question="pair_or_team"] .own-question-mates');
        $this->assertEscaped((string) $browser->getResponse()->getContent(), 'your registration in a pair');

        $connection->executeStatement("UPDATE competition SET registration_answers_until = '2026-10-13' WHERE id = ?", [$event]);
        self::getContainer()->get(EntityManagerInterface::class)->clear();
        $browser->request('GET', '/en/my-registration/' . $event);
        self::assertSelectorExists('.own-answers [data-own-answer="people"]');
        $this->assertEscaped((string) $browser->getResponse()->getContent(), 'your registration after the last day');

        // Whoever they named as a teammate: the line in the bell and the page it opens
        $connection->executeStatement('UPDATE competition_participant SET name = ? WHERE competition_id = ? AND player_id = ?', ['Kim ' . self::PAYLOAD, $event, PlayerFixture::PLAYER_ADMIN]);
        $connection->executeStatement('UPDATE competition_registration_named_puzzler SET player_id = ?', [PlayerFixture::PLAYER_REGULAR]);
        self::getContainer()->get(EntityManagerInterface::class)->clear();
        self::getContainer()->get(MessageBusInterface::class)->dispatch(new Envelope(new RegistrationPlacesChanged($event), [new ReceivedStamp('async')]));
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);
        $browser->request('GET', '/en/notifications');
        self::assertSelectorExists('[data-type="NamedAsTeammate"]');
        $this->assertEscaped((string) $browser->getResponse()->getContent(), 'named as a teammate in the bell');
        $browser->request('GET', '/en/my-registration/' . $event);
        self::assertSelectorExists('[data-named-as-teammate]');
        $this->assertEscaped((string) $browser->getResponse()->getContent(), 'named as a teammate on your registration');
    }

    /**
     * The online venue (venue.md §3): the event's name on the guest's form, the typed name and the matched names in the
     * hosts' attendance view
     */
    public function testOnlineVenuePages(): void
    {
        $browser = self::createClient(server: ['HTTPS' => 'on', 'HTTP_ORIGIN' => 'https://localhost']);
        $connection = self::getContainer()->get(Connection::class);
        OnlineVenueScene::build($connection, self::getContainer()->get(MessageBusInterface::class));
        $connection->executeStatement('UPDATE competition SET name = :name WHERE id = :id', ['name' => 'Cup ' . self::PAYLOAD, 'id' => OnlineVenueScene::COMPETITION]);
        $pairs = OnlineVenueScene::addTeamRound($connection, self::getContainer()->get(MessageBusInterface::class), 'Pairs ' . self::PAYLOAD);
        OnlineVenueScene::enter($connection, $pairs, [OnlineVenueScene::addParticipant($connection, 'Pal ' . self::PAYLOAD), OnlineVenueScene::addParticipant($connection, 'Mate ' . self::PAYLOAD)], together: true);
        OnlineVenueScene::addParticipant($connection, 'Twin ' . self::PAYLOAD);
        OnlineVenueScene::addParticipant($connection, 'Twin ' . self::PAYLOAD);

        $browser->request('GET', '/en/play/' . OnlineVenueScene::SLUG);
        self::assertResponseIsSuccessful();
        $this->assertEscaped((string) $browser->getResponse()->getContent(), 'online venue page');

        // "Who is your partner?" - the server's answer to the check-in step (venue-parts.md §9), with the round's name
        $crawler = $browser->request('POST', '/en/play/' . OnlineVenueScene::SLUG, [
            '_token' => 'csrf-token',
            'act' => 'check_in',
            'passcode' => OnlineVenueScene::PASSCODE,
            'name' => 'Newcomer ' . self::PAYLOAD,
            'cf-turnstile-response' => TurnstileHttpMock::PASSING_VENUE_TOKEN,
        ]);
        self::assertResponseStatusCodeSame(422);
        self::assertCount(1, $crawler->filter('[data-venue-partner-step] [data-venue-team="' . $pairs . '"]'), 'No partner step - no canary');
        $this->assertEscaped((string) $browser->getResponse()->getContent(), 'online venue partner step');
        $browser->getCookieJar()->clear();

        $browser->request('POST', '/en/play/' . OnlineVenueScene::SLUG, [
            '_token' => 'csrf-token',
            'action' => 'check_in',
            'passcode' => OnlineVenueScene::PASSCODE,
            'name' => 'Twin ' . self::PAYLOAD,
            'instead_of' => '',
            'teams' => [$pairs => ['members' => [['name' => 'Pal ' . self::PAYLOAD]], 'name' => 'Team ' . self::PAYLOAD]],
            'cf-turnstile-response' => TurnstileHttpMock::PASSING_VENUE_TOKEN,
        ]);
        self::assertResponseStatusCodeSame(303);
        $crawler = $browser->followRedirect();
        self::assertCount(1, $crawler->filter('[data-venue-typed-partners]'), 'The waiting page does not say the partner - no canary');
        $this->assertEscaped((string) $browser->getResponse()->getContent(), 'online venue waiting page');

        // In at once, the partner waits for a host: what they typed stands on their competition page
        $browser->getCookieJar()->clear();
        OnlineVenueScene::addParticipant($connection, 'Solo Walker');
        $browser->request('POST', '/en/play/' . OnlineVenueScene::SLUG, [
            '_token' => 'csrf-token',
            'act' => 'check_in',
            'passcode' => OnlineVenueScene::PASSCODE,
            'name' => 'Solo Walker',
            'teams' => [$pairs => ['members' => [['name' => 'Twin ' . self::PAYLOAD]], 'name' => 'Team ' . self::PAYLOAD]],
            'cf-turnstile-response' => TurnstileHttpMock::PASSING_VENUE_TOKEN,
        ]);
        self::assertResponseStatusCodeSame(303);
        $lines = (string) $browser->followRedirect()->filter('[data-compete-panel="partners"]')->attr('data-compete-partners');
        self::assertStringContainsString('to_confirm', $lines, 'The competition page does not say the partner - no canary');
        $this->assertEscaped((string) $browser->getResponse()->getContent(), 'compete page with a partner to confirm');

        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_ADMIN);
        $crawler = $browser->request('GET', '/en/online-competitions/' . OnlineVenueScene::COMPETITION . '/attendance');
        self::assertCount(1, $crawler->filter('[data-venue-team-answer]'), 'The hosts are not asked about the partner - no canary');
        self::assertCount(1, $crawler->filter('[data-venue-confirm]'), 'No pair to confirm - no canary');
        self::assertResponseIsSuccessful();
        $this->assertEscaped((string) $browser->getResponse()->getContent(), 'online venue attendance');

        // The door (venue.md §3 "As built: the door"): the event's own door page, and the venue page of a host
        $browser->request('GET', '/en/online-competitions/' . OnlineVenueScene::COMPETITION . '/door');
        self::assertResponseIsSuccessful();
        $this->assertEscaped((string) $browser->getResponse()->getContent(), 'online event door');

        $crawler = $browser->request('GET', '/en/play/' . OnlineVenueScene::SLUG);
        self::assertCount(1, $crawler->filter('[data-venue-state="host"]'), 'A host does not get the host card - no canary');
        $this->assertEscaped((string) $browser->getResponse()->getContent(), 'online venue host card');
    }

    /**
     * Unofficial results (venue-parts.md §5): the names a guest typed on the round's results page and on the results
     * desk (with the note), the event's and round's names on "Send your time" and the sender's own list
     */
    public function testUnofficialResults(): void
    {
        $browser = self::createClient(server: ['HTTPS' => 'on', 'HTTP_ORIGIN' => 'https://localhost']);
        $connection = self::getContainer()->get(Connection::class);
        OnlineVenueScene::build($connection, self::getContainer()->get(MessageBusInterface::class));
        UnofficialResultsScene::ended($connection);
        $connection->executeStatement('UPDATE competition_round SET name = :name WHERE id = :id', ['name' => 'Round ' . self::PAYLOAD, 'id' => OnlineVenueScene::SOLO]);
        UnofficialResultsScene::seed($connection, ['Zoe ' . self::PAYLOAD], note: 'Note ' . self::PAYLOAD);

        $browser->request('GET', '/en/events/online-test-cup/results/online-round');
        self::assertResponseIsSuccessful();
        $this->assertEscaped((string) $browser->getResponse()->getContent(), 'unofficial results on the round page');

        $browser->request('GET', '/en/play/' . OnlineVenueScene::SLUG . '/send-your-time');
        self::assertResponseIsSuccessful();
        $this->assertEscaped((string) $browser->getResponse()->getContent(), 'send your time');

        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_ADMIN);
        $browser->request('GET', '/en/manage-round-results/' . OnlineVenueScene::SOLO);
        self::assertResponseIsSuccessful();
        $this->assertEscaped((string) $browser->getResponse()->getContent(), 'unofficial results on the results desk');
    }

    /**
     * The team's bell row of an ask to borrow from its organization's collection ("… from {organization}",
     * docs/features/collections/organization-collections.md O13): the organization's name inside a |raw translation
     */
    public function testBellRowOfAnAskToTheOrganization(): void
    {
        $browser = self::createClient();
        $connection = self::getContainer()->get(Connection::class);
        $connection->executeStatement(
            'UPDATE organization SET name = :name WHERE id = :id',
            ['name' => 'Riverbend ' . self::PAYLOAD, 'id' => OrganizationFixture::ORGANIZATION_RIVERBEND],
        );
        $connection->executeStatement(
            'UPDATE collection SET organization_id = :org WHERE id = :id',
            ['org' => OrganizationFixture::ORGANIZATION_RIVERBEND, 'id' => CollectionFixture::COLLECTION_STRIPE_TREFL],
        );
        self::getContainer()->get(MessageBusInterface::class)->dispatch(new AskToBorrowPuzzles(
            sendId: Uuid::uuid7()->toString(),
            askerId: PlayerFixture::PLAYER_REGULAR,
            puzzlesByOwner: [],
            puzzlesByOrganization: [OrganizationFixture::ORGANIZATION_RIVERBEND => [PuzzleFixture::PUZZLE_1000_04]],
        ));

        // PLAYER_WITH_FAVORITES is on Riverbend's team
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_WITH_FAVORITES);
        $browser->request('GET', '/en/notifications');
        self::assertResponseIsSuccessful();
        $content = (string) $browser->getResponse()->getContent();
        $this->assertEscaped($content, 'ask to an organization');
        self::assertStringContainsString('from Riverbend ' . self::ESCAPED, $content, 'The ask does not name the organization - no canary.');
    }

    /**
     * "In the collection of {organization}" on a follower's wishlist (organization-collections.md O29): the name is a link
     * inside a |raw translation
     */
    public function testOrganizationNameOnAFollowersWishlist(): void
    {
        $browser = self::createClient();
        $connection = self::getContainer()->get(Connection::class);
        $organization = OrganizationFixture::ORGANIZATION_RIVERBEND;
        $connection->update('organization', ['name' => 'Riverbend ' . self::PAYLOAD], ['id' => $organization]);
        $connection->update('collection', ['organization_id' => $organization, 'visibility' => 'public', 'shown_to_followers' => 'true'], ['id' => CollectionFixture::COLLECTION_STRIPE_TREFL]);
        $follower = PlayerFixture::PLAYER_REGULAR;
        $connection->delete('followed_competition', ['player_id' => $follower]);
        $connection->insert('followed_competition', ['id' => Uuid::uuid7()->toString(), 'player_id' => $follower, 'organization_id' => $organization, 'created_at' => TestClock::sqlParameter()]);
        $connection->delete('wish_list_item', ['player_id' => $follower]);
        $connection->delete('collection_item', ['player_id' => $follower, 'puzzle_id' => PuzzleFixture::PUZZLE_1000_04]);
        $connection->insert('wish_list_item', ['id' => Uuid::uuid7()->toString(), 'player_id' => $follower, 'puzzle_id' => PuzzleFixture::PUZZLE_1000_04, 'added_at' => TestClock::sqlParameter()]);

        TestingLogin::asPlayer($browser, $follower);
        $browser->request('GET', '/en/wish-list/' . $follower);
        self::assertResponseIsSuccessful();
        $content = (string) $browser->getResponse()->getContent();
        $this->assertEscaped($content, 'organization on a wishlist');
        self::assertStringContainsString('In the collection of Riverbend ' . self::ESCAPED . '</span>', $content, 'The wishlist does not name the organization - no canary.');
    }

    public function testOrganizationNameOnTheEventsPage(): void
    {
        $browser = self::createClient();
        self::getContainer()->get(Connection::class)->executeStatement(
            'UPDATE organization SET name = :name WHERE id = :id',
            ['name' => 'Riverbend ' . self::PAYLOAD, 'id' => OrganizationFixture::ORGANIZATION_RIVERBEND],
        );

        $browser->request('GET', '/en/events');

        self::assertResponseIsSuccessful();
        $content = (string) $browser->getResponse()->getContent();
        $this->assertEscaped($content, 'events page');
        self::assertStringContainsString('data-ev-row-by', $content, 'No one-time event row says "by …" - no canary.');
    }

    /**
     * Insights' pairs & teams frame (InsightsPairsFrameController): the takeaway prints the pair's name inside a
     * translation with |raw ("Your best match is <b>…</b>"), the rows of "How you do together" print it plainly - a shared team name, and without one each partner's name
     * (insights/frames/_group_name.html.twig, escaped by Twig before it reaches the raw translation)
     */
    public function testInsightsPairsFrameTakeaway(): void
    {
        try {
            $viewer = PlayerFixture::PLAYER_WITH_STRIPE; // a member: the takeaway names pairs only for members
            $url = '/en/insights/pairs-and-teams?period=all';

            // The shared team name
            $browser = self::createClient();
            TestingLogin::asPlayer($browser, $viewer);
            // The pair/team model fitted: the takeaway names the best match it measures
            $this->joinInsightsLadder($browser, $viewer, 'Team ' . self::PAYLOAD, fitGroupModel: true);
            $crawler = $browser->request('GET', $url, server: ['HTTP_TURBO_FRAME' => 'insights-frame']);
            self::assertResponseIsSuccessful();
            $takeaway = $crawler->filter('[data-testid="insights-pairs-takeaway"]');
            self::assertCount(1, $takeaway);
            $this->assertEscaped((string) $takeaway->html(), 'Insights pairs takeaway (team name)');
            $this->assertEscaped((string) $browser->getResponse()->getContent(), 'Insights pairs frame (team name)');

            // No team name: the partner's own name
            self::getContainer()->get(Connection::class)->executeStatement('UPDATE puzzling_team SET name = NULL');
            self::getContainer()->get(Connection::class)->executeStatement('UPDATE player SET name = :name WHERE id = :id', ['name' => self::PAYLOAD, 'id' => self::ladderPlayer(2)]);
            $crawler = $browser->request('GET', $url, server: ['HTTP_TURBO_FRAME' => 'insights-frame']);
            self::assertResponseIsSuccessful();
            $this->assertEscaped((string) $crawler->filter('[data-testid="insights-pairs-takeaway"]')->html(), 'Insights pairs takeaway (partner name)');
            $this->assertEscaped((string) $browser->getResponse()->getContent(), 'Insights pairs frame (partner name)');
        } finally {
            $this->restoreFeatureFlagEnv();
        }
    }

    /**
     * The puzzle's name on the page of one step with it: a link inside the sentence ("Pass <puzzle> to another player"),
     * or the quiet line under the title (`facts` of _page_head.html.twig)
     */
    public function testPuzzleNameOnThePageOfOneStepWithIt(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_WITH_STRIPE);
        self::getContainer()->get(Connection::class)->executeStatement(
            'UPDATE puzzle SET name = :name WHERE id = (SELECT puzzle_id FROM lent_puzzle WHERE id = :lent)',
            ['name' => self::PAYLOAD, 'lent' => LentPuzzleFixture::LENT_02],
        );

        $crawler = $browser->request('GET', '/en/pass-puzzle/' . LentPuzzleFixture::LENT_02);
        self::assertResponseIsSuccessful();
        self::assertSame(self::PAYLOAD, $crawler->filter('.page-intro a')->text());
        $this->assertEscaped((string) $browser->getResponse()->getContent(), 'The page of passing a puzzle on');

        $puzzleId = self::getContainer()->get(Connection::class)->fetchOne('SELECT puzzle_id FROM lent_puzzle WHERE id = :lent', ['lent' => LentPuzzleFixture::LENT_02]);
        self::assertIsString($puzzleId);
        $crawler = $browser->request('GET', '/en/collections/' . $puzzleId . '/add');
        self::assertResponseIsSuccessful();
        self::assertSame(self::PAYLOAD, $crawler->filter('.page-head-facts a')->text());
        $this->assertEscaped((string) $browser->getResponse()->getContent(), 'The page of adding a puzzle to a collection');
    }

    /**
     * A gallery's title and description (docs/features/galleries.md G2): the page by its link (title, og:title, the
     * description with its line breaks), the owner's page, My galleries and the "Add to gallery" modal
     */
    public function testGalleryTitleAndDescription(): void
    {
        $browser = self::createClient();
        $galleryId = Uuid::uuid7()->toString();
        $connection = self::getContainer()->get(Connection::class);
        $connection->executeStatement('UPDATE puzzle_solving_time SET finished_puzzle_photo = :path WHERE id = :id', ['path' => 'players/p/x.jpg', 'id' => PuzzleSolvingTimeFixture::TIME_08]);
        self::getContainer()->get(MessageBusInterface::class)->dispatch(new CreateGallery($galleryId, PlayerFixture::PLAYER_REGULAR, 'Holidays ' . self::PAYLOAD, "Line\n" . self::PAYLOAD, GalleryVisibility::Link));
        $token = $connection->fetchOne('SELECT share_token FROM gallery WHERE id = :id', ['id' => $galleryId]);
        self::assertIsString($token);

        $browser->request('GET', '/en/gallery/' . $token);
        self::assertResponseIsSuccessful();
        $this->assertEscaped((string) $browser->getResponse()->getContent(), 'gallery page');

        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);

        foreach (['/en/my-galleries/' . $galleryId, '/en/my-galleries', '/en/add-to-gallery?results=' . PuzzleSolvingTimeFixture::TIME_08] as $url) {
            $browser->request('GET', $url);
            self::assertResponseIsSuccessful($url);
            $this->assertEscaped((string) $browser->getResponse()->getContent(), $url);
        }
    }

    /**
     * Galleries G3: a gallery's title in its new places - the profile's galleries row and `player_galleries` (an album
     * "On my profile"), "Shared with you" (chosen), the people's page ("Who can see …"), the report form's admin
     * dashboard (the report's copy) - and a chosen person's name in "X won't see it"
     */
    public function testGalleryTitleOnTheProfileInSharedWithYouAndInReports(): void
    {
        $browser = self::createClient();
        $browser->disableReboot();
        $connection = self::getContainer()->get(Connection::class);
        $bus = self::getContainer()->get(MessageBusInterface::class);
        $connection->executeStatement('UPDATE puzzle_solving_time SET finished_puzzle_photo = :path WHERE id = :id', ['path' => 'players/p/x.jpg', 'id' => PuzzleSolvingTimeFixture::TIME_08]);
        $connection->executeStatement('INSERT INTO result_media (puzzle_solving_time_id, photos_public, updated_at) VALUES (:id, true, ' . \SpeedPuzzling\Web\Tests\TestClock::SQL_NOW . ') ON CONFLICT (puzzle_solving_time_id) DO UPDATE SET photos_public = true', ['id' => PuzzleSolvingTimeFixture::TIME_08]);
        $profileAlbum = Uuid::uuid7()->toString();
        $bus->dispatch(new CreateGallery($profileAlbum, PlayerFixture::PLAYER_REGULAR, 'Profile ' . self::PAYLOAD, "Line\n" . self::PAYLOAD, GalleryVisibility::Profile, resultIds: [PuzzleSolvingTimeFixture::TIME_08]));
        $chosenAlbum = Uuid::uuid7()->toString();
        $bus->dispatch(new CreateGallery($chosenAlbum, PlayerFixture::PLAYER_REGULAR, 'Chosen ' . self::PAYLOAD, null, GalleryVisibility::Chosen, resultIds: [PuzzleSolvingTimeFixture::TIME_08]));
        $bus->dispatch(new \SpeedPuzzling\Web\Message\ShareGalleryWith($chosenAlbum, PlayerFixture::PLAYER_REGULAR, PlayerFixture::PLAYER_WITH_FAVORITES));
        $connection->executeStatement('UPDATE player SET name = :name WHERE id = :id', ['name' => 'Mike ' . self::PAYLOAD, 'id' => PlayerFixture::PLAYER_WITH_FAVORITES]);
        $bus->dispatch(new \SpeedPuzzling\Web\Message\ReportContent(PlayerFixture::PLAYER_WITH_FAVORITES, \SpeedPuzzling\Web\Value\ReportedContentType::Gallery, $chosenAlbum, \SpeedPuzzling\Web\Value\ContentReportReason::Offensive, self::PAYLOAD));

        foreach (['/en/player-profile/' . PlayerFixture::PLAYER_REGULAR, '/en/player-profile/' . PlayerFixture::PLAYER_REGULAR . '/galleries'] as $url) {
            $browser->request('GET', $url);
            self::assertResponseIsSuccessful($url);
            self::assertStringContainsString('Profile ', (string) $browser->getResponse()->getContent(), 'No canary: ' . $url);
            $this->assertEscaped((string) $browser->getResponse()->getContent(), $url);
        }

        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_WITH_FAVORITES);
        $browser->request('GET', '/en/my-galleries');
        self::assertStringContainsString('Chosen ', (string) $browser->getResponse()->getContent(), 'No canary: Shared with you');
        $this->assertEscaped((string) $browser->getResponse()->getContent(), 'Shared with you');

        $connection->executeStatement('UPDATE player SET is_private = true WHERE id = :id', ['id' => PlayerFixture::PLAYER_REGULAR]);
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);
        $browser->request('GET', '/en/my-galleries/' . $chosenAlbum . '/people');
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('data-testid="gallery-sharing-wont-see"', (string) $browser->getResponse()->getContent(), 'No canary: "won\'t see it"');
        $this->assertEscaped((string) $browser->getResponse()->getContent(), 'the people\'s page');

        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_ADMIN);
        $browser->request('GET', '/admin/moderation');
        self::assertResponseIsSuccessful();
        $this->assertEscaped((string) $browser->getResponse()->getContent(), 'the moderation dashboard');
    }

    /**
     * @param array<string, mixed> $context
     */
    #[DataProvider('provideEmails')]
    public function testEmail(string $template, array $context): void
    {
        self::bootKernel();
        $container = self::getContainer();
        $container->get(TranslatorInterface::class)->setLocale('en');

        $html = $container->get(Environment::class)->render($template, $context);

        $this->assertEscaped($html, $template);
    }

    /**
     * @return iterable<string, array{string, array<string, mixed>}>
     */
    public static function provideEmails(): iterable
    {
        $featureRequest = [
            'featureRequestId' => '018d0010-0000-0000-0000-000000000001',
            'featureRequestTitle' => self::PAYLOAD,
            'githubUrl' => 'https://github.com/example/repo/pull/1',
            'adminComment' => "Shipped.\n" . self::PAYLOAD,
            'settingsUrl' => 'https://example.com/settings-link',
            'unsubscribeUrl' => 'https://example.com/unsubscribe-link',
        ];

        foreach (['completed', 'declined'] as $status) {
            foreach (['' => 'author', '_upvoter' => 'upvoter', '_follower' => 'follower'] as $suffix => $reason) {
                yield "feature request $status $reason" => [
                    "emails/feature_request_$status$suffix.html.twig",
                    $featureRequest + ['optOutKey' => 'feature_request_emails.opt_out.' . $reason],
                ];
            }
        }

        // Each user-typed field on its own, so one escaped field cannot hide a raw one
        foreach (['playerName', 'competitionName', 'location'] as $field) {
            yield "competition submitted - $field" => ['emails/competition_submitted.html.twig', [$field => self::PAYLOAD] + [
                'playerName' => 'Player',
                'competitionName' => 'Event',
                'location' => 'Prague',
                'adminUrl' => 'https://example.com/admin',
            ]];
        }

        yield 'competition approved' => ['emails/competition_approved.html.twig', [
            'competitionName' => self::PAYLOAD,
            'eventUrl' => 'https://example.com/event',
        ]];

        foreach (['competitionName', 'reason'] as $field) {
            yield "competition rejected - $field" => ['emails/competition_rejected.html.twig', [$field => self::PAYLOAD] + [
                'competitionName' => 'Event',
                'reason' => 'Duplicate',
            ]];
        }

        foreach (['playerName', 'clientName', 'purpose'] as $field) {
            yield "oauth2 client request - $field" => ['emails/oauth2_client_request.html.twig', [$field => self::PAYLOAD] + [
                'playerName' => 'Player',
                'clientName' => 'My app',
                'purpose' => 'Stats',
                'adminUrl' => 'https://example.com/admin',
            ]];
        }

        yield 'oauth2 client approved' => ['emails/oauth2_client_approved.html.twig', [
            'clientName' => self::PAYLOAD,
            'claimUrl' => 'https://example.com/claim',
        ]];

        foreach (['clientName', 'reason'] as $field) {
            yield "oauth2 client rejected - $field" => ['emails/oauth2_client_rejected.html.twig', [$field => self::PAYLOAD] + [
                'clientName' => 'My app',
                'reason' => 'No',
            ]];
        }

        // The join link (docs/features/online-competitions/join-link.md D5, D7): the event's, the round's, the joiner's
        // and the team's names, each on its own
        foreach (['participantName', 'eventName', 'roundName'] as $field) {
            yield "online join link - $field" => ['emails/online_join_link.html.twig', [$field => self::PAYLOAD] + [
                'locale' => 'en',
                'participantName' => 'Anna',
                'eventName' => 'Cup',
                'roundName' => 'Round 1',
                'roundStartsAt' => new \DateTimeImmutable('2027-01-15 18:00:00'),
                'roundTimezone' => 'Europe/Prague',
                'competeUrl' => 'https://example.com/compete/x',
            ]];
        }

        foreach (['receiverName', 'senderName', 'eventName', 'roundName', 'teamName'] as $field) {
            yield "competition join invite - $field" => ['emails/competition_join_invite.html.twig', [$field => self::PAYLOAD] + [
                'locale' => 'en',
                'receiverName' => 'Sarah',
                'senderName' => 'Michael',
                'eventName' => 'Cup',
                'roundName' => 'Pairs',
                'teamName' => 'Duo',
                'answerUrl' => 'https://example.com/team-invite/x',
                'settingsUrl' => 'https://example.com/settings-link',
                'unsubscribeUrl' => 'https://example.com/unsubscribe-link',
            ]];
        }

        // People choose their rounds (competitions-management/registration.md "Per round"): the organiser's texts
        foreach (['', '_promoted', '_paid'] as $kind) {
            foreach (['competitionName', 'round', 'entryFeeText', 'paymentInstructions'] as $field) {
                if ($kind === '_paid' && in_array($field, ['entryFeeText', 'paymentInstructions'], true)) {
                    continue; // Nothing to pay any more
                }

                $payload = static fn (string $name, string $plain): string => $name === $field ? self::PAYLOAD : $plain;

                yield "registration by rounds$kind - $field" => ["emails/competition_registration_rounds$kind.html.twig", [
                    'competitionName' => $payload('competitionName', 'Cup'),
                    'rounds' => [new RegistrationEmailRound($payload('round', 'Evening'), new \DateTimeImmutable('2027-01-15 18:00:00'), 'Europe/Prague', true, true, null)],
                    'onlyWaiting' => false,
                    'keepsOthers' => $field !== 'entryFeeText',
                    'withPayment' => true,
                    'eventUrl' => 'https://example.com/event',
                    'entryFeeText' => $payload('entryFeeText', '10 EUR'),
                    'paymentInstructions' => $payload('paymentInstructions', 'At the door'),
                ]];
            }
        }

        // The organiser's own words about the data (registration.md "Who gets my data?"), a link that is none included
        foreach (['reserved', 'waitlisted', 'rounds'] as $kind) {
            foreach (['text' => self::PAYLOAD, 'link' => 'https://example.com/' . self::PAYLOAD, 'sentence' => self::PAYLOAD . ' at https://example.com/' . self::PAYLOAD . '.'] as $what => $words) {
                yield "registration, privacy $what - $kind" => ["emails/competition_registration_$kind.html.twig", [
                    'competitionName' => 'Cup',
                    'rounds' => [new RegistrationEmailRound('Evening', new \DateTimeImmutable('2027-01-15 18:00:00'), 'Europe/Prague', true, true, null)],
                    'onlyWaiting' => false,
                    'keepsOthers' => false,
                    'withPayment' => false,
                    'waitlistPosition' => null,
                    'eventUrl' => 'https://example.com/event',
                    'entryFeeText' => null,
                    'paymentInstructions' => null,
                    'privacyQuestions' => new RegistrationQuestions($words),
                ]];
            }
        }

        // A registration without an account (registration.md "Without an account"): the event's and rounds' names
        foreach (['eventName', 'round'] as $field) {
            yield "guest registration, confirm - $field" => ['emails/guest_registration_confirm.html.twig', [
                'locale' => 'en',
                'eventName' => $field === 'eventName' ? self::PAYLOAD : 'Cup',
                'linkUrl' => 'https://example.com/registration/x',
                'eventUrl' => 'https://example.com/events/cup',
                'hours' => 24,
                'rounds' => [new RegistrationEmailRound($field === 'round' ? self::PAYLOAD : 'Evening', new \DateTimeImmutable('2027-01-15 18:00:00'), 'Europe/Prague', true, true, null)],
            ]];
        }

        foreach (['eventName', 'eventName, more rounds', 'round'] as $field) {
            yield "guest registration, already - $field" => ['emails/guest_registration_already.html.twig', [
                'locale' => 'en',
                'eventName' => $field === 'round' ? 'Cup' : self::PAYLOAD,
                'linkUrl' => 'https://example.com/registration/x',
                'rounds' => $field === 'eventName' ? [] : [new RegistrationEmailRound($field === 'round' ? self::PAYLOAD : 'Evening', new \DateTimeImmutable('2027-01-15 18:00:00'), 'Europe/Prague', true, true, null)],
            ]];
        }

        foreach (['two_factor_on', 'two_factor_off'] as $key) {
            yield $key => ['emails/two_factor_changed.html.twig', [
                'key' => $key,
                'accountEmail' => self::PAYLOAD,
                'changedAt' => '01.10.2026 10:00 UTC',
                'manageUrl' => 'https://example.com/settings',
                'resetPasswordUrl' => 'https://example.com/reset',
            ]];
        }

        foreach (['email_changed', 'email_changed_back'] as $key) {
            foreach (['previousEmail', 'newEmail'] as $field) {
                yield "$key - $field" => ['emails/email_changed.html.twig', [$field => 'x' . self::PAYLOAD . '@example.com'] + [
                    'key' => $key,
                    'previousEmail' => 'old@example.com',
                    'newEmail' => 'new@example.com',
                    'changedAt' => '01.10.2026 10:00 UTC',
                    'undoableUntil' => '08.10.2026 10:00 UTC',
                    'undoUrl' => $key === 'email_changed' ? 'https://example.com/undo' : null,
                    'contactUrl' => 'https://example.com/contact',
                ]];
            }
        }

        yield 'account deletion' => ['emails/account_deletion.html.twig', [
            'confirmUrl' => 'https://example.com/confirm',
            'exportUrl' => 'https://example.com/export',
            'accountEmail' => 'x' . self::PAYLOAD . '@example.com',
            'expiresInMinutes' => 30,
        ]];
    }

    /**
     * A copy of any finished solo fixture result with the given player, puzzle and time
     */
    private function insertTime(Connection $connection, string $playerId, string $puzzleId, int $seconds, int $minutesAgo): string
    {
        $id = Uuid::uuid7()->toString();
        $connection->executeStatement('CREATE TEMP TABLE IF NOT EXISTS escaping_time_seed AS SELECT * FROM puzzle_solving_time WITH NO DATA');
        $connection->executeStatement('TRUNCATE escaping_time_seed');
        $connection->executeStatement("INSERT INTO escaping_time_seed SELECT * FROM puzzle_solving_time WHERE puzzling_type = 'solo' AND team IS NULL AND seconds_to_solve IS NOT NULL AND pieces_placed IS NULL AND relay_result_id IS NULL ORDER BY id LIMIT 1");
        $connection->executeStatement(
            'UPDATE escaping_time_seed SET id = :id, player_id = :player, puzzle_id = :puzzle, seconds_to_solve = :seconds, suspicious = false, tracked_at = ' . TestClock::SQL_NOW . ' - make_interval(mins => :minutes), competition_id = NULL, competition_round_id = NULL',
            ['id' => $id, 'player' => $playerId, 'puzzle' => $puzzleId, 'seconds' => $seconds, 'minutes' => $minutesAgo],
        );
        $connection->executeStatement('INSERT INTO puzzle_solving_time SELECT * FROM escaping_time_seed');

        return $id;
    }

    /**
     * The lending and the sold history: somebody without an account is the name the player typed, in the table and inside the
     * sentence of a row (a translation printed raw around the names)
     */
    public function testTheNamesInTheHistories(): void
    {
        $browser = self::createClient();
        $database = self::getContainer()->get(Connection::class);
        $me = PlayerFixture::PLAYER_WITH_FAVORITES;
        $database->insert('lent_puzzle_transfer', ['id' => Uuid::uuid7()->toString(), 'transferred_at' => TestClock::sqlParameter(), 'transfer_type' => 'pass', 'from_player_name' => 'From ' . self::PAYLOAD, 'to_player_name' => 'To ' . self::PAYLOAD, 'owner_player_id' => $me, 'puzzle_id' => PuzzleFixture::PUZZLE_9000]);
        $database->insert('lent_puzzle_transfer', ['id' => Uuid::uuid7()->toString(), 'transferred_at' => TestClock::sqlParameter(), 'transfer_type' => 'pass', 'from_player_name' => 'Noah', 'to_player_id' => $me, 'owner_name' => 'Owner ' . self::PAYLOAD, 'puzzle_id' => PuzzleFixture::PUZZLE_9000]);
        $database->insert('sold_swapped_item', ['id' => Uuid::uuid7()->toString(), 'listing_type' => 'sell', 'price' => 5, 'currency' => 'Money ' . self::PAYLOAD, 'sold_at' => TestClock::sqlParameter(), 'seller_id' => $me, 'buyer_name' => 'Buyer ' . self::PAYLOAD, 'puzzle_id' => PuzzleFixture::PUZZLE_9000]);
        TestingLogin::asPlayer($browser, $me);

        foreach (['/en/lend-borrow-history/' => ['From', 'To', 'Owner'], '/en/sold-swapped-history/' => ['Buyer', 'Money']] as $url => $people) {
            $rows = $browser->request('GET', $url . $me)->filter('[data-testid="history-rows"]')->html();
            $html = (string) $browser->getResponse()->getContent();
            $this->assertEscaped($html, $url);

            foreach ($people as $who) {
                self::assertSame(2, substr_count($html, $who . ' ' . self::ESCAPED), "{$url}: {$who} in the table and in the row");
                self::assertStringContainsString($who . ' &lt;img', $rows);
            }
        }
    }

    private function assertEscaped(string $html, string $surface): void
    {
        self::assertStringContainsString(self::ESCAPED, $html, "$surface does not print the typed text at all - it is no canary.");
        // A pattern, not the literal payload: the e-mails' CSS inliner re-serialises markup (`<img src="x" onerror="…">`)
        self::assertFalse(self::printsAnImageWithOnerror($html), "$surface prints typed text as markup (stored XSS).");
    }

    /**
     * What assertEscaped() is made of catches the payload in every shape it can reach a page in
     */
    #[DataProvider('provideMarkup')]
    public function testTheCanarySeesThePayloadAndOnlyThePayload(string $html, bool $isMarkup): void
    {
        self::assertSame($isMarkup, self::printsAnImageWithOnerror($html));
        // The same far down a long page, behind pictures with long values, and behind a very long tag
        $page = str_repeat('<p>&lt;img onerror&gt;</p><img srcset="' . str_repeat('/a.webp 2x, ', 200) . '" alt="onerror">', 300);
        self::assertSame($isMarkup, self::printsAnImageWithOnerror($page . $html . $page));
        self::assertSame($isMarkup, self::printsAnImageWithOnerror('<img ' . str_repeat('a b="c" ', 50_000) . '>' . $html));
    }

    /**
     * @return iterable<string, array{string, bool}>
     */
    public static function provideMarkup(): iterable
    {
        yield 'as typed' => [self::PAYLOAD, true];
        yield 'as the e-mails\' CSS inliner writes it' => ['<img src="x" onerror="alert(1)">', true];
        yield 'raw inside a quoted attribute' => ['<img src="/a.webp" alt="' . self::PAYLOAD . '">', true];
        yield 'an attribute broken open' => ['<img src="/a.webp" alt="a" onerror="alert(1)">', true];
        yield 'broken open without a space' => ['<img src="/a.webp" alt="a"onerror="alert(1)">', true];
        yield 'single quotes, broken open' => ["<img alt='a' onerror='alert(1)'>", true];
        yield 'behind a value with >' => ['<img alt="a > b" onerror="alert(1)">', true];
        yield 'behind a stray apostrophe' => ["<img src=x title=it's onerror=alert(1) alt='a'>", true];
        yield 'behind a quote inside an unquoted value' => ['<img src=a="b onerror=alert(1) alt="c">', true];
        yield 'as typed, behind a quote that never closes' => ['<img alt="a ' . self::PAYLOAD, true];
        yield 'on several lines, in capitals' => ["<IMG SRC=x\n  ONERROR = alert(1)>", true];
        yield 'escaped text' => ['<p>' . self::ESCAPED . '</p>', false];
        yield 'escaped inside an alt' => ['<img src="/a.webp" alt="Puzzle ' . self::ESCAPED . '" width="48">', false];
        yield 'escaped inside an alt in single quotes' => ["<img alt = 'Puzzle " . self::ESCAPED . "' width='48'>", false];
        yield 'a picture, then escaped text' => ['<img src="/a.webp" alt=""> ' . self::ESCAPED, false];
    }

    private static function printsAnImageWithOnerror(string $html): bool
    {
        $found = preg_match(self::IMG_WITH_ONERROR, $html);
        // A pattern that gave up says nothing about the page
        self::assertSame(PREG_NO_ERROR, preg_last_error(), preg_last_error_msg());

        return $found === 1;
    }

    private static function asText(mixed $value): string
    {
        self::assertIsString($value);

        return $value;
    }

    /**
     * A ranking over time (leagues/ranking.md): names, events and notes typed or imported, its own name and description -
     * on the public page, the opened lines, the embed and the organiser's pages (one event from two sources, who is who).
     */
    public function testARankingOverTime(): void
    {
        $browser = self::createClient();
        $browser->disableReboot();
        $data = $this->rankingData();
        // The same event published here as well: asked about on the points page, a candidate of its own on "Who is who?"
        $data->event(self::PAYLOAD, '2026-03-07 10:00:00', [self::PAYLOAD . ' A' => ['seconds' => 1800, 'country' => 'cz']]);
        $ranking = $data->ranking(name: self::PAYLOAD);
        $data->database->executeStatement('UPDATE league SET description = :text WHERE id = :id', ['text' => self::PAYLOAD . ' https://example.com/' . self::PAYLOAD, 'id' => $ranking]);
        $line = static fn (string $name, string $event, string $day, null|string $country): RankingImportedLine => new RankingImportedLine($name, $event, $day, 500, place: 1, fieldSize: 3, note: self::PAYLOAD, country: $country);
        $data->import($ranking, [$line(self::PAYLOAD . ' A', self::PAYLOAD, '2026-03-07', 'cz'), $line(self::PAYLOAD . ' A', self::PAYLOAD . ' 2', '2026-06-07', 'pl')]);
        $page = $data->published($ranking);
        $crawler = $browser->request('GET', $page);
        $this->assertEscaped((string) $browser->getResponse()->getContent(), 'A ranking');
        $lines = (string) $crawler->filter('turbo-frame')->attr('src');
        $person = $data->database->fetchOne('SELECT id FROM league_ranking_person WHERE league_id = :id LIMIT 1', ['id' => $ranking]);
        self::assertGreaterThan(0, $data->database->fetchOne('SELECT COUNT(*) FROM league_ranking_event_pair WHERE league_id = :id', ['id' => $ranking]), 'No canary: no event twice');
        self::assertIsString($person);
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_ADMIN);
        $manage = '/en/manage-ranking/' . $ranking;

        foreach ([$lines, '/embed/league/' . $ranking, $manage, $manage . '/settings', $manage . '/people', $manage . '/people?merge=' . $person, $manage . '/people/' . $person, $manage . '/who-is-who', $manage . '/points'] as $url) {
            $browser->request('GET', $url);
            self::assertResponseIsSuccessful($url);
            $this->assertEscaped((string) $browser->getResponse()->getContent(), $url);
        }
    }

    /**
     * Giveaways (venue-parts.md §6): a title, a prize and a winner's name typed by people - on the public list, the hosts'
     * page and the venue's card - always as text
     */
    public function testOnlineGiveaways(): void
    {
        $browser = self::createClient();
        $database = self::getContainer()->get(Connection::class);
        $participant = OnlineGiveawaysScene::person($database, 'Zoe ' . self::PAYLOAD);
        OnlineGiveawaysScene::seed($database, participantId: $participant, title: 'Giveaway ' . self::PAYLOAD, prize: 'Prize ' . self::PAYLOAD);

        foreach ([OnlineGiveawaysScene::EVENT_PAGE, OnlineGiveawaysScene::RESULTS_PAGE] as $page) {
            $browser->request('GET', $page);
            self::assertResponseIsSuccessful();
            $html = (string) $browser->getResponse()->getContent();
            $this->assertEscaped($html, $page);
            self::assertStringContainsString('Giveaway ' . self::ESCAPED, $html);
            self::assertStringContainsString('Prize ' . self::ESCAPED, $html);
        }

        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_ADMIN);
        $browser->request('GET', OnlineGiveawaysScene::HOSTS_PAGE);
        self::assertResponseIsSuccessful();
        $this->assertEscaped((string) $browser->getResponse()->getContent(), 'the hosts\' giveaways page');
    }

    /**
     * "Online timing for all dates" (venue-parts.md "As built: season"): the names of a series, its date and its rounds,
     * also inside the labels of the ticks
     */
    public function testOnlineTimingForAllDatesOfASeries(): void
    {
        $browser = self::createClient();
        $database = self::getContainer()->get(Connection::class);
        $database->executeStatement('UPDATE competition_series SET name = :name WHERE id = :id', ['name' => 'Series ' . self::PAYLOAD, 'id' => CompetitionSeriesFixture::SERIES_EJJ]);
        $database->executeStatement('UPDATE competition SET name = :name WHERE id = :id', ['name' => 'Date ' . self::PAYLOAD, 'id' => CompetitionSeriesFixture::EDITION_EJJ_69]);
        $database->executeStatement('UPDATE competition_round SET name = :name WHERE id = :id', ['name' => 'Round ' . self::PAYLOAD, 'id' => CompetitionSeriesFixture::ROUND_EJJ_69]);
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_ADMIN);

        $browser->request('GET', '/en/online-series/' . CompetitionSeriesFixture::SERIES_EJJ . '/timing');

        self::assertResponseIsSuccessful();
        $html = (string) $browser->getResponse()->getContent();
        $this->assertEscaped($html, 'online timing for all dates');
        self::assertStringContainsString('Date ' . self::ESCAPED, $html);
        self::assertStringContainsString('Round ' . self::ESCAPED, $html);
    }

    /**
     * "Watch the stage" (venue-parts.md §3 "As built: S"): the event's typed name on the page anybody opens (bar, title,
     * description) and on its closed page - always as text; the round's name and the people come in its JSON state
     */
    public function testWatchTheStage(): void
    {
        $browser = self::createClient();
        $browser->disableReboot();
        $container = self::getContainer();
        StageWatchScene::open($container, PlayerFixture::PLAYER_ADMIN);
        $database = $container->get(Connection::class);
        $database->executeStatement('UPDATE competition SET name = :name WHERE id = :id', ['name' => 'Cup ' . self::PAYLOAD, 'id' => StageWatchScene::COMPETITION]);
        $database->executeStatement('UPDATE competition_round SET name = :name WHERE id = :id', ['name' => 'Round ' . self::PAYLOAD, 'id' => OnlineRoundsFixture::ROUND_ONLINE_SOLO]);

        foreach (['the page' => true, 'the closed page' => false] as $page => $allowed) {
            StageWatchScene::allow($container, $allowed);
            $browser->request('GET', StageWatchScene::PAGE);
            self::assertResponseStatusCodeSame($allowed ? 200 : 404, $page);
            $html = (string) $browser->getResponse()->getContent();
            $this->assertEscaped($html, $page);
            self::assertStringContainsString('Cup ' . self::ESCAPED, $html, $page);
        }

        StageWatchScene::allow($container, true);
        $browser->request('GET', StageWatchScene::STATE);
        self::assertResponseIsSuccessful();
        self::assertStringNotContainsString('<', (string) $browser->getResponse()->getContent(), 'the state is JSON, its text escaped');
    }

    /**
     * "Watch the broadcast" (venue-parts.md §3 "As built: B"): the event's and the round's typed names and a typed
     * participant name in its live results, on the page anybody opens and on its closed page - always as text
     */
    public function testWatchTheBroadcast(): void
    {
        $browser = self::createClient();
        $browser->disableReboot();
        $container = self::getContainer();
        BroadcastWatchScene::open($container, PlayerFixture::PLAYER_ADMIN);
        OnlineStageScene::live($container, PlayerFixture::PLAYER_ADMIN, PlayerFixture::PLAYER_ADMIN);
        $database = $container->get(Connection::class);
        $database->executeStatement('UPDATE competition SET name = :name WHERE id = :id', ['name' => 'Cup ' . self::PAYLOAD, 'id' => BroadcastWatchScene::COMPETITION]);
        $database->executeStatement('UPDATE competition_round SET name = :name WHERE id = :id', ['name' => 'Round ' . self::PAYLOAD, 'id' => OnlineRoundsFixture::ROUND_ONLINE_SOLO]);
        $database->executeStatement('UPDATE competition_participant SET name = :name, player_id = NULL WHERE id = :id', ['name' => 'Olivia ' . self::PAYLOAD, 'id' => OnlineRoundsFixture::PARTICIPANT_CONNECTED]);

        foreach (['the page' => BroadcastWatchScene::LINK, 'the closed page' => null] as $page => $link) {
            BroadcastWatchScene::stream($container, true, $link);
            $browser->request('GET', BroadcastWatchScene::PAGE);
            self::assertResponseStatusCodeSame($link !== null ? 200 : 404, $page);
            $html = (string) $browser->getResponse()->getContent();
            $this->assertEscaped($html, $page);
            self::assertStringContainsString('Cup ' . self::ESCAPED, $html, $page);

            if ($link !== null) {
                self::assertStringContainsString('Round ' . self::ESCAPED, $html, 'the round on the clock');
                self::assertStringContainsString('Olivia ' . self::ESCAPED, $html, 'a typed name in the results');
            }
        }

        BroadcastWatchScene::stream($container, true, BroadcastWatchScene::LINK);
        $browser->request('GET', BroadcastWatchScene::STATE);
        self::assertResponseIsSuccessful();
        self::assertStringNotContainsString('<', (string) $browser->getResponse()->getContent(), 'the state is JSON, its text escaped');
    }

    /**
     * "We are checking whether this is the same puzzle as …" on both forms of "Suggest a change" (printed with raw)
     */
    public function testThePuzzleReportedAsTheSameOneOnTheFormsOfSuggestAChange(): void
    {
        $browser = self::createClient();
        self::getContainer()->get(Connection::class)->executeStatement(
            'UPDATE puzzle SET name = :name WHERE id = :id',
            ['name' => 'Puzzle ' . self::PAYLOAD, 'id' => PuzzleFixture::PUZZLE_500_01],
        );
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);

        $crawler = $browser->request('GET', '/en/puzzle/' . PuzzleFixture::PUZZLE_500_02 . '/suggest-change');
        self::assertResponseIsSuccessful();
        self::assertCount(2, $crawler->filter('[data-testid="reported-same"]'), 'The forms do not name the other puzzle - no canary.');
        $content = (string) $browser->getResponse()->getContent();
        $this->assertEscaped($content, 'the forms of "Suggest a change"');
        self::assertStringContainsString('Puzzle ' . self::ESCAPED, $content);
    }

    /**
     * The people of a stopwatch: a guest's name in the list, in the name of the button that takes them off, and among those offered
     */
    public function testThePeopleOfAStopwatch(): void
    {
        $this->overrideFeatureFlagEnvValue('STOPWATCH_TOGETHER', 'everybody');

        try {
            $browser = self::createClient();
            $stopwatchId = Uuid::uuid7();
            self::getContainer()->get(MessageBusInterface::class)->dispatch(new PrepareStopwatch($stopwatchId, PlayerFixture::PLAYER_REGULAR_USER_ID, null, ['Zoe ' . self::PAYLOAD]));
            TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);

            $browser->request('GET', '/en/stopwatch-people/' . $stopwatchId->toString());
            $content = (string) $browser->getResponse()->getContent();
            $this->assertEscaped($content, 'the people of a stopwatch');
            self::assertSame(2, substr_count($content, 'Zoe ' . self::ESCAPED), 'Name and button do not say who - no canary.');

            // Not taken, so the name comes back ticked
            $browser->request('POST', '/en/stopwatch-people/new', ['_token' => 'wrong', 'people' => ['Zoe ' . self::PAYLOAD]]);
            $content = (string) $browser->getResponse()->getContent();
            $this->assertEscaped($content, 'the window of a stopwatch');
            self::assertStringContainsString('Zoe ' . self::ESCAPED, $content);
        } finally {
            $this->restoreFeatureFlagEnv();
        }
    }

    /**
     * Somebody else's stopwatch says who starts it
     */
    public function testAStopwatchToJoin(): void
    {
        $this->overrideFeatureFlagEnvValue('STOPWATCH_TOGETHER', 'everybody');

        try {
            $browser = self::createClient();
            $browser->disableReboot();
            self::getContainer()->get(Connection::class)->executeStatement('UPDATE player SET name = ? WHERE id = ?', ['Zoe ' . self::PAYLOAD, PlayerFixture::PLAYER_REGULAR]);
            [, $code] = $this->stopwatchToJoin(PlayerFixture::PLAYER_REGULAR);
            TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_WITH_STRIPE);

            foreach (['before joining' => 'GET', 'waiting' => 'POST'] as $when => $method) {
                $browser->request($method, '/s/' . $code, $method === 'POST' ? ['_token' => 'csrf-token'] : [], server: ['HTTP_ORIGIN' => 'http://localhost']);

                if ($method === 'POST') {
                    $browser->followRedirect();
                }

                $content = (string) $browser->getResponse()->getContent();
                $this->assertEscaped($content, 'a stopwatch, ' . $when);
                self::assertStringContainsString('Zoe ' . self::ESCAPED . ' starts for everybody', $content, $when);
            }
        } finally {
            $this->restoreFeatureFlagEnv();
        }
    }

    /**
     * Everybody at their own pace: the names in the row, in the window and on the button that stops a guest
     */
    public function testTheOthersAtTheirPace(): void
    {
        $this->overrideFeatureFlagEnvValue('STOPWATCH_TOGETHER', 'everybody');

        try {
            $browser = self::createClient();
            $browser->disableReboot();
            self::getContainer()->get(Connection::class)->executeStatement('UPDATE player SET name = ? WHERE id = ?', ['Zoe ' . self::PAYLOAD, PlayerFixture::PLAYER_WITH_STRIPE]);
            $id = $this->stopwatchForEach(PlayerFixture::PLAYER_REGULAR, [PlayerFixture::PLAYER_WITH_STRIPE], ['Ida ' . self::PAYLOAD]);
            TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);

            $content = $this->othersOnTheirPace($browser, $id);
            $this->assertEscaped($content, 'the others at their pace');
            self::assertStringContainsString('Zoe ' . self::ESCAPED, $content);
            self::assertStringContainsString('Ida ' . self::ESCAPED . ' is done', $content);
        } finally {
            $this->restoreFeatureFlagEnv();
        }
    }

    /**
     * "Eva wants to puzzle with you", in the bell and on the shelf
     */
    public function testAnInvitationToAStopwatch(): void
    {
        $this->overrideFeatureFlagEnvValue('STOPWATCH_TOGETHER', 'everybody');

        try {
            $browser = self::createClient();
            $browser->disableReboot();
            $database = self::getContainer()->get(Connection::class);
            $database->executeStatement('UPDATE player SET name = ? WHERE id = ?', ['Zoe ' . self::PAYLOAD, PlayerFixture::PLAYER_REGULAR]);
            $database->executeStatement('UPDATE puzzle SET name = ? WHERE id = ?', ['Lake ' . self::PAYLOAD, PuzzleFixture::PUZZLE_500_02]);
            $code = $database->fetchOne('SELECT code FROM player WHERE id = ?', [PlayerFixture::PLAYER_WITH_STRIPE]);
            self::assertIsString($code);
            $this->stopwatchToJoin(PlayerFixture::PLAYER_REGULAR, ['#' . $code], PuzzleFixture::PUZZLE_500_02);
            $this->sendInvitations();
            TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_WITH_STRIPE);

            foreach (['/en/notifications', '/en/stopwatch?new=1'] as $address) {
                $browser->request('GET', $address);
                $content = (string) $browser->getResponse()->getContent();
                $this->assertEscaped($content, $address);
                self::assertStringContainsString('Zoe ' . self::ESCAPED . ' wants to puzzle with you', $content, $address);
                self::assertStringContainsString('Lake ' . self::ESCAPED, $content, $address);
            }
        } finally {
            $this->restoreFeatureFlagEnv();
        }
    }
}
