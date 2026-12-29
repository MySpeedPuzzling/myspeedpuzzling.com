<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller\Messaging;

use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\DataProvider;
use Ramsey\Uuid\Uuid;
use RuntimeException;
use SpeedPuzzling\Web\Exceptions\ConversationRequestAlreadyPending;
use SpeedPuzzling\Web\Exceptions\DirectMessagesDisabled;
use SpeedPuzzling\Web\Exceptions\MessagingMuted;
use SpeedPuzzling\Web\Repository\ConversationRepository;
use SpeedPuzzling\Web\Repository\PlayerRepository;
use SpeedPuzzling\Web\Services\FirstMessageRefusals;
use SpeedPuzzling\Web\Tests\DataFixtures\ConversationFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\SellSwapListItemFixture;
use SpeedPuzzling\Web\Tests\TestClock;
use SpeedPuzzling\Web\Tests\TestingLogin;
use SpeedPuzzling\Web\Value\FirstMessageRefusal;
use stdClass;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\ErrorHandler\BufferingLogger;
use Symfony\Component\HttpFoundation\Session\FlashBagAwareSessionInterface;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Exception\HandlerFailedException;
use Throwable;

/**
 * A first message that cannot be sent, from a player's window, an offer's and the pages of both: the person reads why
 * before they type, or right above what they typed. Nothing closes silently and no words are lost
 * (docs/features/marketplace/02-messaging.md "A first message that cannot be sent").
 *
 * PLAYER_REGULAR writes to PLAYER_WITH_STRIPE; CONVERSATION_PENDING is the one request between them.
 */
final class FirstMessageRefusalTest extends WebTestCase
{
    private const string TO_PLAYER = '/en/messages/new/' . PlayerFixture::PLAYER_WITH_STRIPE;
    private const string TO_OFFER = '/en/messages/new/offer/' . SellSwapListItemFixture::SELLSWAP_01;
    private const string WORDS = 'Is it <complete>, and could you bring it on Sunday?';
    private const array WINDOW = ['HTTP_TURBO_FRAME' => 'modal-frame', 'HTTP_ACCEPT' => 'text/vnd.turbo-stream.html, text/html, application/xhtml+xml'];
    private const string PAUSED = "UPDATE player SET messaging_muted = true WHERE id = '" . PlayerFixture::PLAYER_REGULAR . "'";
    private const string NOTICE = '[data-testid="first-message-refused"]';

    #[DataProvider('provideOpenRequests')]
    public function testAnOpenRequestIsSaidInsteadOfTheForm(string $address, null|string $about, bool $theyWrote, string $sentence): void
    {
        $browser = $this->writer();
        $this->request($browser, $theyWrote, $about);

        foreach (['the page' => [], 'the window' => self::WINDOW] as $where => $server) {
            $answer = $browser->request('GET', $address, server: $server);

            self::assertResponseIsSuccessful($where);
            self::assertCount(0, $answer->filter('textarea[name="message"]'), $where . ': nobody types in vain');
            self::assertStringContainsString($sentence, $answer->filter(self::NOTICE)->text(), $where);
            $this->assertLeadsToTheConversation($answer, $server !== [], $where);
        }
    }

    /**
     * It came while the words were typed, or in a second tab
     */
    #[DataProvider('provideOpenRequests')]
    #[DataProvider('provideTheirRequestInTheSamePlace')]
    public function testARequestThatCameMeanwhileKeepsTheWords(string $address, null|string $about, bool $theyWrote, string $sentence): void
    {
        $browser = $this->writer();
        $this->request($browser, $theyWrote, $about);
        $messages = $this->messages($browser);

        foreach (['the page' => [], 'the window' => self::WINDOW] as $where => $server) {
            $answer = $browser->request('POST', $address, ['message' => self::WORDS], server: $server);

            $this->assertWordsStandInTheForm($browser, $answer, $server !== [], $where);
            self::assertStringContainsString($sentence, $answer->filter('[role="alert"] ' . self::NOTICE)->text(), $where);
            $this->assertLeadsToTheConversation($answer, $server !== [], $where);
            self::assertSame(
                'chat-' . ConversationFixture::CONVERSATION_PENDING,
                $answer->filter('textarea[name="message"]')->attr('data-kept-words-place-value'),
                $where . ': the words wait in the conversation the button leads to',
            );
            self::assertSame($theyWrote, str_contains($answer->filter(self::NOTICE)->text(), 'once you accept the request, you find it in the message field there'), $where);
        }

        self::assertSame($messages, $this->messages($browser), 'Nothing was sent');
    }

    /**
     * What the notice promises about the words: whose request waits, has the field for them at once, also when it
     * was ignored; whoever got one has it after "Accept"
     */
    public function testTheConversationHasTheFieldTheWordsGoTo(): void
    {
        $browser = $this->writer();
        $conversation = '/en/messages/' . ConversationFixture::CONVERSATION_PENDING;
        $field = 'textarea[name="message"][data-kept-words-place-value="chat-' . ConversationFixture::CONVERSATION_PENDING . '"]';

        foreach (['pending', 'ignored'] as $status) {
            $this->request($browser, theyWrote: false, about: null, status: $status);
            self::assertCount(1, $browser->request('GET', $conversation)->filter($field), $status);
        }

        // The entities of the requests before are not read again
        $browser->enableReboot();
        $this->request($browser, theyWrote: true, about: null);
        self::assertCount(0, $browser->request('GET', $conversation)->filter($field), 'control: no field before "Accept"');
        $browser->submitForm('Accept');
        $browser->followRedirect();
        self::assertSelectorCount(1, $field);
    }

    /**
     * An exception nobody expected: the person keeps their words and we hear of it. A reason we know is no news
     */
    public function testOnlyWhatNobodyExpectedIsLogged(): void
    {
        self::bootKernel();
        $players = self::getContainer()->get(PlayerRepository::class);
        $writer = $players->get(PlayerFixture::PLAYER_REGULAR);
        $recipient = $players->get(PlayerFixture::PLAYER_WITH_STRIPE);
        $logger = new BufferingLogger();
        $refusals = new FirstMessageRefusals(self::getContainer()->get(ConversationRepository::class), new MockClock(TestClock::now()), $logger);
        $failed = static fn (Throwable $why): HandlerFailedException => new HandlerFailedException(new Envelope(new stdClass()), [$why]);

        foreach ([new MessagingMuted(), new DirectMessagesDisabled(), new ConversationRequestAlreadyPending()] as $known) {
            self::assertNotSame(FirstMessageRefusal::Failed, $refusals->after($failed($known), $writer, $recipient)->reason);
        }

        self::assertSame([], $logger->cleanLogs());

        $unexpected = $failed(new RuntimeException('Connection lost'));
        self::assertSame(FirstMessageRefusal::Failed, $refusals->after($unexpected, $writer, $recipient)->reason);
        self::assertSame([['warning', 'A first message could not be sent', ['exception' => $unexpected]]], $logger->cleanLogs());
    }

    /**
     * @return iterable<string, array{string, null|string, bool, string}>
     */
    public static function provideOpenRequests(): iterable
    {
        $theirs = 'Sarah Williams has already written to you.';
        $mine = 'Your first message to Sarah Williams is still waiting for an answer.';

        yield 'an offer, they wrote to the player' => [self::TO_OFFER, null, true, $theirs];
        yield 'an offer, the writer asked about another one' => [self::TO_OFFER, SellSwapListItemFixture::SELLSWAP_02, false, $mine];
        yield 'a player, they wrote about an offer' => [self::TO_PLAYER, SellSwapListItemFixture::SELLSWAP_02, true, $theirs];
        yield 'a player, the writer asked about an offer' => [self::TO_PLAYER, SellSwapListItemFixture::SELLSWAP_02, false, $mine];
    }

    /**
     * Opened, the form leads straight to this conversation; it began after that
     *
     * @return iterable<string, array{string, null|string, bool, string}>
     */
    public static function provideTheirRequestInTheSamePlace(): iterable
    {
        yield 'they wrote to the player at the same time' => [self::TO_PLAYER, null, true, 'has already written to you.'];
        yield 'they wrote about the same offer' => [self::TO_OFFER, SellSwapListItemFixture::SELLSWAP_01, true, 'has already written to you.'];
    }

    /**
     * Ignored and blocked look exactly like not answered yet - opened and sent, in the window and on the page
     */
    #[DataProvider('provideAddresses')]
    public function testNothingTellsThatTheRequestWasIgnoredOrTheWriterBlocked(string $address): void
    {
        $browser = $this->writer();
        $database = $this->database($browser);
        $this->request($browser, theyWrote: false, about: SellSwapListItemFixture::SELLSWAP_02);
        $messages = $this->messages($browser);
        $answers = [];

        foreach (['not answered', 'ignored', 'blocked', 'ignored and blocked'] as $state) {
            $database->executeStatement('UPDATE conversation SET status = :status WHERE id = :id', [
                'status' => str_starts_with($state, 'ignored') ? 'ignored' : 'pending',
                'id' => ConversationFixture::CONVERSATION_PENDING,
            ]);
            $database->executeStatement('DELETE FROM user_block WHERE blocked_id = :writer', ['writer' => PlayerFixture::PLAYER_REGULAR]);

            if (str_ends_with($state, 'blocked')) {
                $database->executeStatement(
                    "INSERT INTO user_block (id, blocker_id, blocked_id, blocked_at, source) VALUES (:id, :blocker, :writer, '2026-01-01', 'self')",
                    ['id' => Uuid::uuid7()->toString(), 'blocker' => PlayerFixture::PLAYER_WITH_STRIPE, 'writer' => PlayerFixture::PLAYER_REGULAR],
                );
            }

            foreach (['window' => self::WINDOW, 'page' => []] as $where => $server) {
                foreach (['GET' => [], 'POST' => ['message' => self::WORDS]] as $method => $body) {
                    $answer = $browser->request($method, $address, $body, server: $server);
                    self::assertStringContainsString('is still waiting for an answer.', $answer->filter(self::NOTICE)->text());
                    $answers[$where . ' ' . $method][$state] = $browser->getResponse()->getStatusCode()
                        . ($where === 'window' ? $browser->getResponse()->getContent() : $answer->filter('#main-content')->outerHtml());
                }
            }
        }

        foreach ($answers as $which => $states) {
            self::assertCount(1, array_unique($states), $which);
        }

        self::assertSame($messages, $this->messages($browser));
    }

    /**
     * Who ignored a request knows it, and may write first themselves
     */
    #[DataProvider('provideAddresses')]
    public function testARequestTheWriterIgnoredLeavesTheForm(string $address): void
    {
        $browser = $this->writer();
        $this->request($browser, theyWrote: true, about: SellSwapListItemFixture::SELLSWAP_02, status: 'ignored');

        self::assertCount(1, $browser->request('GET', $address, server: self::WINDOW)->filter('textarea[name="message"]'));
        self::assertSelectorNotExists(self::NOTICE);
    }

    /**
     * People who talk already are not first any more: another offer opens its form as ever
     */
    public function testAnAcceptedConversationLeavesTheFormOfAnotherOffer(): void
    {
        $browser = $this->writer();
        $this->request($browser, theyWrote: false, about: SellSwapListItemFixture::SELLSWAP_02, status: 'accepted');

        self::assertCount(1, $browser->request('GET', self::TO_OFFER, server: self::WINDOW)->filter('textarea[name="message"]'));
        self::assertSelectorNotExists(self::NOTICE);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function provideAddresses(): iterable
    {
        yield 'an offer' => [self::TO_OFFER];
        yield 'a player' => [self::TO_PLAYER];
    }

    #[DataProvider('provideStandingRefusals')]
    public function testWhatStandsInTheWayIsSaidBeforeAndAfterTyping(string $address, string $change, string $sentence): void
    {
        $browser = $this->writer($change);
        $this->withoutRequest($browser);

        foreach (['the page' => [], 'the window' => self::WINDOW] as $where => $server) {
            $opened = $browser->request('GET', $address, server: $server);
            self::assertResponseIsSuccessful($where);
            self::assertCount(0, $opened->filter('textarea[name="message"]'), $where);
            self::assertStringContainsString($sentence, $opened->filter(self::NOTICE)->text(), $where);

            $sent = $browser->request('POST', $address, ['message' => self::WORDS], server: $server);
            $this->assertWordsStandInTheForm($browser, $sent, $server !== [], $where);
            self::assertStringContainsString($sentence, $sent->filter('[role="alert"] ' . self::NOTICE)->text(), $where);
        }
    }

    /**
     * @return iterable<string, array{string, string, string}>
     */
    public static function provideStandingRefusals(): iterable
    {
        $off = "UPDATE player SET allow_direct_messages = false WHERE id = '" . PlayerFixture::PLAYER_WITH_STRIPE . "'";

        yield 'a player, the writer is paused' => [self::TO_PLAYER, self::PAUSED, 'Your messaging is paused'];
        yield 'an offer, the writer is paused' => [self::TO_OFFER, self::PAUSED, 'Your messaging is paused'];
        yield 'a player who takes no direct messages' => [self::TO_PLAYER, $off, 'does not accept direct messages'];
    }

    /**
     * Their conversation began meanwhile, so the words go there - which somebody paused may not do either
     */
    public function testAPausedWriterKeepsTheWordsWhereAConversationBegan(): void
    {
        $browser = $this->writer(self::PAUSED);
        $this->request($browser, theyWrote: false, about: null, status: 'accepted');

        $answer = $browser->request('POST', self::TO_PLAYER, ['message' => self::WORDS], server: self::WINDOW);

        $this->assertWordsStandInTheForm($browser, $answer, true, 'the window');
        self::assertStringContainsString('Your messaging is paused', $answer->filter(self::NOTICE)->text());
    }

    #[DataProvider('provideAddresses')]
    public function testOnlySpacesAreSaidAtTheField(string $address): void
    {
        $browser = $this->writer();
        $this->withoutRequest($browser);

        foreach (['the page' => [], 'the window' => self::WINDOW] as $where => $server) {
            $answer = $browser->request('POST', $address, ['message' => "  \n "], server: $server);

            self::assertResponseStatusCodeSame($server === [] ? 422 : 200, $where);
            self::assertSame('true', $answer->filter('textarea[name="message"].is-invalid')->attr('aria-invalid'), $where);
            self::assertSame('Message cannot be empty.', $answer->filter('#message_error')->text(), $where);
            self::assertSame([], $this->flashes($browser), $where);
        }
    }

    /**
     * Sold or taken back while somebody wrote about it. The offer of a puzzle that is hidden now answers the very same, and
     * so does one that never was
     */
    public function testAnOfferThatIsGoneKeepsTheWordsAndTellsNothingElse(): void
    {
        $browser = $this->writer();
        $this->withoutRequest($browser);
        $database = $this->database($browser);
        $answers = [];

        $ask = function (string $why, string $address) use ($browser, &$answers): void {
            foreach (['window' => self::WINDOW, 'page' => []] as $where => $server) {
                $answer = $browser->request('POST', $address, ['message' => self::WORDS], server: $server);

                self::assertResponseStatusCodeSame($where === 'window' ? 200 : 422, $why);
                self::assertStringContainsString('This offer is no longer there.', $answer->filter('[role="alert"] ' . self::NOTICE)->text(), $why);
                self::assertSame(self::WORDS, $answer->filter('textarea[readonly]')->text(normalizeWhitespace: false), $why);
                self::assertCount(0, $answer->filter('button[type="submit"]:contains("Send message")'), $why . ': there is nobody to send it to');
                self::assertSame([], $this->flashes($browser), $why);
                $answers[$where][$why] = $where === 'window' ? (string) $browser->getResponse()->getContent() : $answer->filter('#main-content')->outerHtml();
            }

            $browser->request('GET', $address);
            self::assertResponseStatusCodeSame(404, $why . ': opened, it is not found as before');
        };

        $ask('it never was', '/en/messages/new/offer/' . Uuid::uuid7()->toString());

        $database->executeStatement("UPDATE puzzle SET hide_until = '2099-01-01' WHERE id = :id", ['id' => PuzzleFixture::PUZZLE_500_01]);
        $ask('its puzzle is hidden', self::TO_OFFER);
        $database->executeStatement('UPDATE puzzle SET hide_until = NULL WHERE id = :id', ['id' => PuzzleFixture::PUZZLE_500_01]);

        $database->executeStatement('UPDATE conversation SET sell_swap_list_item_id = NULL WHERE sell_swap_list_item_id = :id', ['id' => SellSwapListItemFixture::SELLSWAP_01]);
        $database->executeStatement('DELETE FROM sell_swap_list_item WHERE id = :id', ['id' => SellSwapListItemFixture::SELLSWAP_01]);
        $ask('it was sold', self::TO_OFFER);

        self::assertCount(1, array_unique($answers['window']));
        self::assertCount(1, array_unique($answers['page']));
    }

    /**
     * Deleted, or not to be seen by the writer any more: one answer for both
     */
    public function testAPlayerWhoIsGoneKeepsTheWords(): void
    {
        $browser = $this->writer();
        $address = '/en/messages/new/' . Uuid::uuid7()->toString();

        $answer = $browser->request('POST', $address, ['message' => self::WORDS], server: self::WINDOW);
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('This profile is not available.', $answer->filter(self::NOTICE)->text());
        self::assertSame(self::WORDS, $answer->filter('textarea[readonly]')->text(normalizeWhitespace: false));

        $browser->request('GET', $address);
        self::assertResponseStatusCodeSame(404);
    }

    /**
     * A seller writes to the one who has the puzzle reserved, and the reservation is taken back in another tab
     */
    public function testASellerWhoseReservationIsGoneKeepsTheWords(): void
    {
        $browser = self::createClient();
        $browser->disableReboot();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_WITH_STRIPE);

        $answer = $browser->request('POST', self::TO_OFFER, ['message' => self::WORDS], server: self::WINDOW);
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('not reserved for anybody', $answer->filter('[role="alert"] ' . self::NOTICE)->text());
        self::assertSame(self::WORDS, $answer->filter('textarea[readonly]')->text(normalizeWhitespace: false));
    }

    /** @param null|string $change what is different, before the sign-in loads the player */
    private function writer(null|string $change = null): KernelBrowser
    {
        $browser = self::createClient();
        $browser->disableReboot();

        if ($change !== null) {
            $this->database($browser)->executeStatement($change);
        }

        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);

        return $browser;
    }

    private function database(KernelBrowser $browser): Connection
    {
        return $browser->getContainer()->get(Connection::class);
    }

    private function withoutRequest(KernelBrowser $browser): void
    {
        $this->database($browser)->executeStatement('DELETE FROM notification WHERE target_conversation_id = :id', ['id' => ConversationFixture::CONVERSATION_PENDING]);
        $this->database($browser)->executeStatement('DELETE FROM chat_message WHERE conversation_id = :id', ['id' => ConversationFixture::CONVERSATION_PENDING]);
        $this->database($browser)->executeStatement('DELETE FROM conversation WHERE id = :id', ['id' => ConversationFixture::CONVERSATION_PENDING]);
    }

    private function request(KernelBrowser $browser, bool $theyWrote, null|string $about, string $status = 'pending'): void
    {
        [$initiator, $recipient] = $theyWrote
            ? [PlayerFixture::PLAYER_WITH_STRIPE, PlayerFixture::PLAYER_REGULAR]
            : [PlayerFixture::PLAYER_REGULAR, PlayerFixture::PLAYER_WITH_STRIPE];

        $this->database($browser)->executeStatement(
            'UPDATE conversation SET initiator_id = :initiator, recipient_id = :recipient, sell_swap_list_item_id = :about, status = :status WHERE id = :id',
            ['initiator' => $initiator, 'recipient' => $recipient, 'about' => $about, 'status' => $status, 'id' => ConversationFixture::CONVERSATION_PENDING],
        );
    }

    private function messages(KernelBrowser $browser): mixed
    {
        return $this->database($browser)->fetchOne('SELECT COUNT(*) FROM chat_message');
    }

    /**
     * @return array<mixed>
     */
    private function flashes(KernelBrowser $browser): array
    {
        $session = $browser->getRequest()->getSession();
        self::assertInstanceOf(FlashBagAwareSessionInterface::class, $session);

        return $session->getFlashBag()->peekAll();
    }

    private function assertWordsStandInTheForm(KernelBrowser $browser, Crawler $answer, bool $inWindow, string $where): void
    {
        self::assertResponseStatusCodeSame($inWindow ? 200 : 422, $where);
        self::assertCount($inWindow ? 1 : 0, $answer->filter('turbo-frame#modal-frame .modal-body'), $where);
        self::assertSame(self::WORDS, $answer->filter('form textarea[name="message"]')->text(normalizeWhitespace: false), $where);
        self::assertSame([], $this->flashes($browser), $where . ': nothing is said later, on another page');
    }

    private function assertLeadsToTheConversation(Crawler $answer, bool $inWindow, string $where): void
    {
        $button = $answer->filter(self::NOTICE . ' a');

        self::assertCount(1, $button, $where);
        self::assertSame('/en/messages/' . ConversationFixture::CONVERSATION_PENDING, $button->attr('href'), $where);
        // Inside the frame the conversation would answer with an empty one, and the window would close silently again
        self::assertSame($inWindow ? '_top' : null, $button->attr('data-turbo-frame'), $where);
    }
}
