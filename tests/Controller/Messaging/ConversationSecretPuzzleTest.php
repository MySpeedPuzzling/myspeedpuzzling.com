<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller\Messaging;

use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\DataProvider;
use SpeedPuzzling\Web\Tests\DataFixtures\CompetitionSeriesFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\ConversationFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\SellSwapListItemFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\SoldSwappedItemFixture;
use SpeedPuzzling\Web\Tests\TestingLogin;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;

/**
 * Two people write about a listing and a competition keeps the picture of its puzzle secret afterwards: the puzzle stays
 * named, its picture is in none of the answers and nothing leads to its page.
 */
final class ConversationSecretPuzzleTest extends WebTestCase
{
    private const string CONVERSATION = '/en/messages/' . ConversationFixture::CONVERSATION_MARKETPLACE;
    private const string OFFER = '/en/sell-swap/' . SellSwapListItemFixture::SELLSWAP_01;
    private const string NEW_MESSAGE = '/en/messages/new/offer/' . SellSwapListItemFixture::SELLSWAP_01;
    private const string PICTURE = 'secret-box.jpg';
    private const array STREAM = ['HTTP_ACCEPT' => 'text/vnd.turbo-stream.html, text/html', 'HTTP_ORIGIN' => 'http://localhost'];

    #[DataProvider('providePages')]
    public function testThePageNamesThePuzzleWithoutItsPictureOrALink(string $status, string $reader, string $url, string $place, int $links = 1): void
    {
        $browser = self::createClient();
        $database = self::getContainer()->get(Connection::class);
        $database->executeStatement('UPDATE conversation SET status = :status WHERE id = :id', ['status' => $status, 'id' => ConversationFixture::CONVERSATION_MARKETPLACE]);
        $name = $database->fetchOne('SELECT name FROM puzzle WHERE id = :id', ['id' => PuzzleFixture::PUZZLE_500_01]);
        self::assertIsString($name);
        TestingLogin::asPlayer($browser, $reader);

        $this->picture($database, secret: false);
        $page = $browser->request('GET', $url);
        self::assertResponseIsSuccessful();
        self::assertStringContainsString(self::PICTURE, $page->filter($place)->outerHtml());
        self::assertCount($links, $page->filter($place . ' a[href$="/puzzle/' . PuzzleFixture::PUZZLE_500_01 . '"]'));

        $this->picture($database, secret: true);
        $page = $browser->request('GET', $url);
        self::assertResponseIsSuccessful();
        self::assertStringContainsString($name, $page->filter($place)->text());
        self::assertStringNotContainsString(self::PICTURE, (string) $browser->getResponse()->getContent());
        self::assertCount(0, $page->filter($place . ' a[href*="' . PuzzleFixture::PUZZLE_500_01 . '"]'));
        self::assertCount(1, $page->filter($place . ' .puzzle-row-secret'));
    }

    /**
     * @return iterable<string, array{0: string, 1: string, 2: string, 3: string, 4?: int}>
     */
    public static function providePages(): iterable
    {
        $id = ConversationFixture::CONVERSATION_MARKETPLACE;

        yield 'conversation, the seller' => ['accepted', PlayerFixture::PLAYER_WITH_STRIPE, self::CONVERSATION, '.conversation-context'];
        yield 'conversation, the buyer' => ['accepted', PlayerFixture::PLAYER_WITH_FAVORITES, self::CONVERSATION, '.conversation-context'];
        yield 'request' => ['pending', PlayerFixture::PLAYER_WITH_STRIPE, '/en/messages?tab=requests', '#request-' . $id];
        yield 'ignored request' => ['ignored', PlayerFixture::PLAYER_WITH_STRIPE, '/en/messages?tab=ignored', '#ignored-' . $id];
        yield 'writing about the listing' => ['accepted', PlayerFixture::PLAYER_REGULAR, self::NEW_MESSAGE, '#main-content', 0];
    }

    /**
     * What a button in the conversation sends back draws the seller's menus anew, with the puzzle on top of them on a phone.
     *
     * @param callable(KernelBrowser): void $press
     */
    #[DataProvider('provideButtons')]
    public function testAButtonAnswersWithoutThePicture(callable $press): void
    {
        $browser = self::createClient();
        $this->picture(self::getContainer()->get(Connection::class), secret: true);
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_WITH_STRIPE);

        $press($browser);

        self::assertResponseIsSuccessful();
        $content = (string) $browser->getResponse()->getContent();
        self::assertGreaterThan(0, new Crawler($content)->filter('turbo-stream[target^="conversation-"] .action-list')->count());
        self::assertStringNotContainsString(self::PICTURE, $content);
    }

    /**
     * @return iterable<string, array{callable(KernelBrowser): void}>
     */
    public static function provideButtons(): iterable
    {
        $context = ['context' => 'conversation', 'other_player_id' => PlayerFixture::PLAYER_WITH_FAVORITES];

        yield 'reserved for this puzzler' => [static function (KernelBrowser $browser) use ($context): void {
            $browser->request('POST', self::OFFER . '/reserve', [...$context, 'reservedForPlayerId' => PlayerFixture::PLAYER_WITH_FAVORITES], server: self::STREAM);
        }];

        yield 'reserved for somebody else, in the window' => [static function (KernelBrowser $browser) use ($context): void {
            $window = $browser->request('GET', self::OFFER . '/reserve?' . http_build_query($context), server: ['HTTP_TURBO_FRAME' => 'modal-frame']);
            $browser->submit($window->selectButton('Confirm Reservation')->form(), [], [...self::STREAM, 'HTTP_TURBO_FRAME' => 'modal-frame']);
        }];

        yield 'reservation taken back' => [static function (KernelBrowser $browser) use ($context): void {
            $browser->request('POST', self::OFFER . '/unreserve', $context, server: self::STREAM);
        }];

        yield 'brought to an event' => [static function (KernelBrowser $browser) use ($context): void {
            $browser->request('POST', self::OFFER . '/bring-to-event', [
                ...$context,
                'competition_id' => CompetitionSeriesFixture::EDITION_OFFLINE_1,
                '_token' => 'csrf-token',
            ], server: self::STREAM);
        }];
    }

    public function testRatingTheSaleNamesThePuzzleWithoutItsPicture(): void
    {
        $browser = self::createClient();
        $database = self::getContainer()->get(Connection::class);
        $database->executeStatement('UPDATE sold_swapped_item SET puzzle_id = :puzzle WHERE id = :id', ['puzzle' => PuzzleFixture::PUZZLE_500_01, 'id' => SoldSwappedItemFixture::SOLD_RECENT]);
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);

        foreach ([false, true] as $secret) {
            $this->picture($database, $secret);
            $page = $browser->request('GET', '/en/rate-transaction/' . SoldSwappedItemFixture::SOLD_RECENT);
            self::assertResponseIsSuccessful();
            self::assertSame($secret ? 0 : 1, substr_count((string) $browser->getResponse()->getContent(), self::PICTURE));
            self::assertCount(1, $page->filter('#main-content input[name="stars"]')->first());
        }
    }

    #[DataProvider('provideEditing')]
    public function testEditingTheListingNamesThePuzzleWithoutItsPicture(null|string $frame): void
    {
        $browser = self::createClient();
        $database = self::getContainer()->get(Connection::class);
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_WITH_STRIPE);

        foreach ([false, true] as $secret) {
            $this->picture($database, $secret);
            $browser->request('GET', '/en/edit-sell-swap-item/' . SellSwapListItemFixture::SELLSWAP_01, server: $frame !== null ? ['HTTP_TURBO_FRAME' => $frame] : []);
            self::assertResponseIsSuccessful();
            self::assertSame(!$secret, str_contains((string) $browser->getResponse()->getContent(), self::PICTURE));
        }
    }

    /**
     * @return iterable<string, array{null|string}>
     */
    public static function provideEditing(): iterable
    {
        yield 'page' => [null];
        yield 'window' => ['modal-frame'];
    }

    private function picture(Connection $database, bool $secret): void
    {
        $database->executeStatement('UPDATE puzzle SET image = :image, hide_image_until = :until WHERE id = :id', [
            'image' => self::PICTURE,
            'until' => $secret ? '2099-01-01' : null,
            'id' => PuzzleFixture::PUZZLE_500_01,
        ]);
    }
}
