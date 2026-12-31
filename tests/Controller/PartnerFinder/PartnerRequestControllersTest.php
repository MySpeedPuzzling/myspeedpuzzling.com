<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller\PartnerFinder;

use SpeedPuzzling\Web\Tests\TestClock;
use Doctrine\DBAL\Connection;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Tests\DataFixtures\ConversationFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PartnerFinderFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\TestingLogin;
use SpeedPuzzling\Web\Tests\UsedUpLimits;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\Session\FlashBagAwareSessionInterface;

/**
 * "I'd like to puzzle with you" over the web (docs/features/partner-finder.md D6): the send route answers a block
 * exactly like a sent request, the reply page shows the request to the listing's owner only and its POST leads into
 * the chat, the notifications list offers Reply.
 */
final class PartnerRequestControllersTest extends WebTestCase
{
    use UsedUpLimits;

    private const string SAME_ORIGIN = 'http://localhost';
    private const string RETURN_PATH = '/en/events/partner-finder-open';

    public function testABlockedSenderGetsTheSameAnswerAsAnyOther(): void
    {
        $browser = self::createClient();

        // PLAYER_REGULAR blocks PLAYER_PRIVATE - her request is silently not sent
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_PRIVATE);
        $this->send($browser);
        $this->assertResponseRedirects(self::RETURN_PATH, 303);
        $blockedFlash = $this->flashes($browser);

        // PLAYER_ADMIN's goes
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_ADMIN);
        $this->send($browser);
        $this->assertResponseRedirects(self::RETURN_PATH, 303);
        $sentFlash = $this->flashes($browser);

        self::assertSame($sentFlash, $blockedFlash);
        self::assertArrayHasKey('success', $sentFlash);

        $connection = $browser->getContainer()->get(Connection::class);
        self::assertSame(1, $connection->fetchOne('SELECT COUNT(*) FROM partner_request WHERE from_player_id = :id', ['id' => PlayerFixture::PLAYER_ADMIN]));
        self::assertSame(0, $connection->fetchOne('SELECT COUNT(*) FROM partner_request WHERE from_player_id = :id', ['id' => PlayerFixture::PLAYER_PRIVATE]));
    }

    /**
     * The row is a frame: a redirect drew it anew, without the note, and the sentence on the page around it was never seen.
     */
    public function testOverTheDailyLimitTheNoteStaysInItsRow(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_ADMIN);
        $this->useUp('limiter.partner_request', PlayerFixture::PLAYER_ADMIN);
        $listing = PartnerFinderFixture::LISTING_REGULAR_PAIR;

        $row = $browser->request('GET', self::RETURN_PATH . '/partners')->filter('turbo-frame#partner-listing-' . $listing);
        self::assertCount(1, $row->filter('form > #partner-refused-' . $listing));

        $this->send($browser, ['HTTP_TURBO_FRAME' => 'partner-listing-' . $listing]);
        $this->assertResponseStatusCodeSame(422);
        $stream = (string) $browser->getResponse()->getContent();
        self::assertStringContainsString('action="update" target="partner-refused-' . $listing . '"', $stream);
        self::assertStringContainsString('role="alert"', $stream);
        self::assertStringContainsString('try again tomorrow', $stream);
        self::assertSame([], $this->flashes($browser), 'Said in the row, not once more on the next page');

        // Without scripts there is no frame: the page says it
        $this->send($browser);
        $this->assertResponseRedirects(self::RETURN_PATH, 303);
        self::assertArrayHasKey('warning', $this->flashes($browser));
    }

    /**
     * The refusal is read in the row now: it says nothing about the person, and somebody they blocked reads the same words
     */
    public function testARefusalNeverTellsABlock(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_ADMIN);
        $connection = $browser->getContainer()->get(Connection::class);
        $frame = ['HTTP_TURBO_FRAME' => 'partner-listing-' . PartnerFinderFixture::LISTING_REGULAR_PAIR];
        $answers = [];

        foreach (['not blocked', 'blocked'] as $sender) {
            if ($sender === 'blocked') {
                $connection->executeStatement(
                    'INSERT INTO user_block (id, blocked_at, blocker_id, blocked_id) VALUES (:id, ' . TestClock::SQL_NOW . ', :blocker, :blocked)',
                    ['id' => Uuid::uuid7()->toString(), 'blocker' => PlayerFixture::PLAYER_REGULAR, 'blocked' => PlayerFixture::PLAYER_ADMIN],
                );
            }

            foreach (['closed' => TestClock::SQL_NOW, 'over the limit' => 'NULL'] as $reason => $closedAt) {
                $connection->executeStatement("UPDATE partner_listing SET closed_at = {$closedAt} WHERE id = :id", ['id' => PartnerFinderFixture::LISTING_REGULAR_PAIR]);

                if ($reason === 'over the limit') {
                    $this->useUp('limiter.partner_request', PlayerFixture::PLAYER_ADMIN);
                }

                $this->send($browser, $frame);
                $this->assertResponseStatusCodeSame(422, $sender . ', ' . $reason);
                $answers[$sender][$reason] = (string) $browser->getResponse()->getContent();
            }
        }

        self::assertSame($answers['not blocked'], $answers['blocked']);
        self::assertStringContainsString('may have been closed', $answers['blocked']['closed']);
        self::assertStringContainsString('try again tomorrow', $answers['blocked']['over the limit']);

        // Closed is for good: the button goes, the note stays to be copied. Tomorrow it can be sent
        $noButton = 'action="remove" target="partner-send-' . PartnerFinderFixture::LISTING_REGULAR_PAIR . '"';
        self::assertStringContainsString($noButton, $answers['blocked']['closed']);
        self::assertStringNotContainsString($noButton, $answers['blocked']['over the limit']);
        $connection->executeStatement('DELETE FROM user_block WHERE blocked_id = :id', ['id' => PlayerFixture::PLAYER_ADMIN]);
        $page = $browser->request('GET', self::RETURN_PATH . '/partners');
        self::assertCount(1, $page->filter('button#partner-send-' . PartnerFinderFixture::LISTING_REGULAR_PAIR), 'It is on the page under this id');
        self::assertCount(1, $page->filter('#pf-note-' . PartnerFinderFixture::LISTING_REGULAR_PAIR . '-help'));
    }

    /**
     * Whatever is stored, the row the form stands in answers everybody the same
     */
    public function testWhatWasSentIsConfirmedInItsRow(): void
    {
        $browser = self::createClient();
        $browser->followRedirects();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_ADMIN);
        $connection = $browser->getContainer()->get(Connection::class);
        $connection->executeStatement(
            'INSERT INTO user_block (id, blocked_at, blocker_id, blocked_id) VALUES (:id, ' . TestClock::SQL_NOW . ', :blocker, :blocked)',
            ['id' => Uuid::uuid7()->toString(), 'blocker' => PlayerFixture::PLAYER_REGULAR, 'blocked' => PlayerFixture::PLAYER_ADMIN],
        );
        $answers = [];

        foreach (['blocked' => 0, 'not blocked' => 1] as $sender => $stored) {
            if ($sender === 'not blocked') {
                $connection->executeStatement('DELETE FROM user_block WHERE blocked_id = :id', ['id' => PlayerFixture::PLAYER_ADMIN]);
            }

            $this->send($browser, ['HTTP_TURBO_FRAME' => 'partner-listing-' . PartnerFinderFixture::LISTING_REGULAR_PAIR]);
            $this->assertResponseIsSuccessful();
            $answers[$sender] = (string) $browser->getResponse()->getContent();
            self::assertStringContainsString(PartnerFinderFixture::LISTING_REGULAR_PAIR, $answers[$sender], 'The row is answered: ' . $sender);
            self::assertStringContainsString('class="pf-sent"', $answers[$sender]);
            self::assertSame($stored, $connection->fetchOne('SELECT COUNT(*) FROM partner_request WHERE from_player_id = :id', ['id' => PlayerFixture::PLAYER_ADMIN]));
        }

        self::assertSame($answers['not blocked'], $answers['blocked']);
        self::assertSame([], $this->flashes($browser), 'Said in the row, not once more on the next page');
    }

    public function testOnlyTheListingsOwnerSeesTheReplyPage(): void
    {
        $browser = self::createClient();
        $url = '/en/partners/request/' . PartnerFinderFixture::REQUEST_STRIPE_TO_REGULAR . '/reply';

        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_ADMIN);
        $browser->request('GET', $url);
        $this->assertResponseStatusCodeSame(404);

        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);
        $crawler = $browser->request('GET', $url);
        $this->assertResponseIsSuccessful();
        self::assertStringContainsString(PlayerFixture::PLAYER_WITH_STRIPE_NAME, $crawler->filter('h1')->text());
        self::assertStringContainsString('Hi John, I would love to pair up!', (string) $browser->getResponse()->getContent());
        self::assertCount(1, $crawler->filter('[data-testid="partner-request-reply-form"]'));
    }

    public function testReplyLeadsIntoTheChat(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);

        // CONVERSATION_PENDING (PLAYER_WITH_STRIPE → PLAYER_REGULAR) becomes the chat
        $browser->request(
            'POST',
            '/en/partners/request/' . PartnerFinderFixture::REQUEST_STRIPE_TO_REGULAR . '/reply',
            ['_token' => 'csrf-token'],
            server: ['HTTP_ORIGIN' => self::SAME_ORIGIN],
        );

        $this->assertResponseRedirects('/en/messages/' . ConversationFixture::CONVERSATION_PENDING, 303);
    }

    public function testAReplyToAnAskerWhoBlocksTheOwnerSinceOpensNoChatAndSaysNothingMore(): void
    {
        $browser = self::createClient();
        $connection = $browser->getContainer()->get(Connection::class);

        // PLAYER_WITH_STRIPE asked, then blocked the listed puzzler
        $connection->executeStatement(
            "INSERT INTO user_block (id, blocker_id, blocked_id, blocked_at, source) VALUES (:id, :blocker, :blocked, " . TestClock::SQL_NOW . ", 'self')",
            ['id' => Uuid::uuid7()->toString(), 'blocker' => PlayerFixture::PLAYER_WITH_STRIPE, 'blocked' => PlayerFixture::PLAYER_REGULAR],
        );

        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);
        $url = '/en/partners/request/' . PartnerFinderFixture::REQUEST_STRIPE_TO_REGULAR . '/reply';
        $browser->request('POST', $url, ['_token' => 'csrf-token'], server: ['HTTP_ORIGIN' => self::SAME_ORIGIN]);

        $this->assertResponseRedirects($url, 303);
        self::assertSame(['warning' => ["This request can't be answered with a chat any more."]], $this->flashes($browser));
        self::assertSame('pending', $connection->fetchOne('SELECT status FROM conversation WHERE id = :id', ['id' => ConversationFixture::CONVERSATION_PENDING]));
        self::assertNull($connection->fetchOne('SELECT replied_at FROM partner_request WHERE id = :id', ['id' => PartnerFinderFixture::REQUEST_STRIPE_TO_REGULAR]));
    }

    public function testAFailedCsrfCheckChangesNothing(): void
    {
        $browser = self::createClient();
        $connection = $browser->getContainer()->get(Connection::class);
        // Sec-Fetch-Site decides alone - an Origin header would lose to the Referer the test browser sends along
        $crossOrigin = ['HTTP_SEC_FETCH_SITE' => 'cross-site', 'HTTP_ORIGIN' => 'https://evil.example'];

        // Send
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_ADMIN);
        $browser->request('POST', '/en/partners/listing/' . PartnerFinderFixture::LISTING_REGULAR_PAIR . '/request', [
            '_token' => 'csrf-token',
            'kind' => 'pair',
            'return' => self::RETURN_PATH,
        ], server: $crossOrigin);
        $this->assertResponseRedirects(self::RETURN_PATH, 303);
        self::assertSame(0, $connection->fetchOne('SELECT COUNT(*) FROM partner_request WHERE from_player_id = :id', ['id' => PlayerFixture::PLAYER_ADMIN]));
        self::assertSame(0, $connection->fetchOne(
            'SELECT COUNT(*) FROM competition_participant WHERE competition_id = :competition AND player_id = :player',
            ['competition' => PartnerFinderFixture::COMPETITION_PARTNER_FINDER_OPEN, 'player' => PlayerFixture::PLAYER_ADMIN],
        ));

        // Close
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);
        $browser->request('POST', '/en/partners/listing/' . PartnerFinderFixture::LISTING_REGULAR_PAIR . '/close', [
            '_token' => 'csrf-token',
            'reason' => 'found',
            'return' => self::RETURN_PATH,
        ], server: $crossOrigin);
        $this->assertResponseRedirects(self::RETURN_PATH, 303);
        self::assertNull($connection->fetchOne('SELECT closed_at FROM partner_listing WHERE id = :id', ['id' => PartnerFinderFixture::LISTING_REGULAR_PAIR]));

        // Reply
        $browser->request('POST', '/en/partners/request/' . PartnerFinderFixture::REQUEST_STRIPE_TO_REGULAR . '/reply', ['_token' => 'csrf-token'], server: $crossOrigin);
        $this->assertResponseRedirects('/en/partners/request/' . PartnerFinderFixture::REQUEST_STRIPE_TO_REGULAR . '/reply', 303);
        self::assertSame('pending', $connection->fetchOne('SELECT status FROM conversation WHERE id = :id', ['id' => ConversationFixture::CONVERSATION_PENDING]));
        self::assertNull($connection->fetchOne('SELECT replied_at FROM partner_request WHERE id = :id', ['id' => PartnerFinderFixture::REQUEST_STRIPE_TO_REGULAR]));
    }

    public function testTheNotificationsListOffersReply(): void
    {
        $browser = self::createClient();

        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_ADMIN);
        $this->send($browser);

        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);
        $crawler = $browser->request('GET', '/en/notifications');
        $this->assertResponseIsSuccessful();

        self::assertStringContainsString('would like to puzzle with you as a pair at Partner Finder Open', $crawler->filter('.ntf-list')->text());
        self::assertGreaterThan(0, $crawler->filter('form[action*="/partners/request/"][action$="/reply"]')->count());
    }

    /**
     * @param array<string, string> $server
     */
    private function send(KernelBrowser $browser, array $server = []): void
    {
        $browser->request(
            'POST',
            '/en/partners/listing/' . PartnerFinderFixture::LISTING_REGULAR_PAIR . '/request',
            ['_token' => 'csrf-token', 'kind' => 'pair', 'note' => 'Hello!', 'return' => self::RETURN_PATH],
            server: ['HTTP_ORIGIN' => self::SAME_ORIGIN, ...$server],
        );
    }

    /**
     * The flash messages the answer left, each once (the test's session keeps earlier ones)
     *
     * @return array<string, list<string>>
     */
    private function flashes(KernelBrowser $browser): array
    {
        $session = $browser->getRequest()->getSession();
        self::assertInstanceOf(FlashBagAwareSessionInterface::class, $session);

        /** @var array<string, list<string>> $flashes */
        $flashes = $session->getFlashBag()->peekAll();

        return array_map(static fn (array $messages): array => array_values(array_unique($messages)), $flashes);
    }
}
