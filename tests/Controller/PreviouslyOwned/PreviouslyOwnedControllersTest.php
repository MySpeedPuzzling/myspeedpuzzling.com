<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller\PreviouslyOwned;

use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\CollectionItem;
use SpeedPuzzling\Web\Entity\CopyPhoto;
use SpeedPuzzling\Web\Message\DeleteCopyPhotoObjects;
use SpeedPuzzling\Web\Message\MarkPuzzleAsSoldOrSwapped;
use SpeedPuzzling\Web\Tests\CustomFieldsScenario;
use SpeedPuzzling\Web\Tests\DataFixtures\CollectionItemFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\SellSwapListItemFixture;
use SpeedPuzzling\Web\Tests\QueryCountAssertions;
use SpeedPuzzling\Web\Tests\TestClock;
use SpeedPuzzling\Web\Tests\TestingLogin;
use SpeedPuzzling\Web\Value\CopyPhotoLimits;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Transport\InMemory\InMemoryTransport;

/**
 * My data's tab "Previously owned" (docs/features/collections/home-collection/README.md "Selling and swapping"): the
 * owner's list, the read-only sheet of an entry (their own values, the photos of the copy) and "Delete entry" - nobody
 * else's, never for a guest.
 *
 * Each test sells SELLSWAP_02 (PLAYER_WITH_STRIPE's swap listing of PUZZLE_500_02, owned three times: ITEM_23 in the
 * main collection, ITEM_02 "My Ravensburger Collection", ITEM_18 "My Trefl Collection"), with a value on ITEM_02 and a
 * photo of it.
 */
final class PreviouslyOwnedControllersTest extends WebTestCase
{
    use QueryCountAssertions;

    private const string OWNER = PlayerFixture::PLAYER_WITH_STRIPE;
    private const string LIST_URL = '/en/my-data/previously-owned';
    private const string CAPTION = 'quokka-bent-corner';
    private const array SAME_ORIGIN = ['HTTP_ORIGIN' => 'http://localhost'];

    private KernelBrowser $browser;
    private string $entryId;

    protected function setUp(): void
    {
        $this->browser = self::createClient();

        $scenario = new CustomFieldsScenario(self::getContainer());
        $fieldId = $scenario->field(self::OWNER, 'Shelf', forResults: false, forCollectionItems: true);
        $scenario->setItemValues(CollectionItemFixture::ITEM_02, self::OWNER, [$fieldId => 'Top shelf']);

        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $item = $entityManager->find(CollectionItem::class, CollectionItemFixture::ITEM_02);
        self::assertNotNull($item);
        $path = CopyPhotoLimits::directoryOf(self::OWNER) . bin2hex(random_bytes(16)) . '.jpg';
        $entityManager->persist(new CopyPhoto(Uuid::uuid7(), $item, $path, substr($path, 0, -4) . '-thumb.jpg', 0, self::CAPTION, null, TestClock::now()));
        $entityManager->flush();
        $entityManager->clear();

        self::getContainer()->get(MessageBusInterface::class)->dispatch(new MarkPuzzleAsSoldOrSwapped(SellSwapListItemFixture::SELLSWAP_02, self::OWNER, '#admin'));
        $entityManager->clear();

        $entryId = $this->database()->fetchOne('SELECT id FROM previously_owned_puzzle WHERE player_id = :owner', ['owner' => self::OWNER]);
        self::assertIsString($entryId);
        $this->entryId = $entryId;
    }

    public function testTheOwnerSeesTheirList(): void
    {
        TestingLogin::asPlayer($this->browser, self::OWNER);

        $this->startCountingQueries($this->browser);
        $crawler = $this->browser->request('GET', self::LIST_URL);

        $this->assertResponseIsSuccessful();
        self::assertStringContainsString('no-store', (string) $this->browser->getResponse()->headers->get('Cache-Control'));
        self::assertCount(1, $crawler->filter('[data-testid="previously-owned-row"]'));
        $row = $crawler->filter('[data-testid="previously-owned-row"]')->text();
        self::assertStringContainsString('Swapped', $row);
        self::assertStringContainsString('with ', $row, 'The counterparty as the history words it');
        self::assertStringContainsString('1 photo', $row);
        self::assertSame('page', $crawler->filter('[data-testid="my-data-tab-previously-owned"]')->attr('aria-current'));
        self::assertSame('modal-frame', $crawler->filter('[data-testid="previously-owned-row"] a')->attr('data-turbo-frame'));
        self::assertStringNotContainsString(self::CAPTION, (string) $this->browser->getResponse()->getContent(), 'No photo on the list');
        $this->assertQueryCountAtMost($this->browser, 14, 'the list is one statement on top of the page');
    }

    public function testThePriceStandsWithTheCurrencyOfTheSale(): void
    {
        TestingLogin::asPlayer($this->browser, self::OWNER);
        $price = fn (): string => $this->browser->request('GET', self::LIST_URL)->filter('[data-testid="previously-owned-price"]')->text(normalizeWhitespace: false);

        $this->database()->executeStatement("UPDATE sold_swapped_item SET price = 1250, currency = 'Swiss <b>francs</b>' WHERE id = (SELECT sold_swapped_item_id FROM previously_owned_puzzle WHERE id = :id)", ['id' => $this->entryId]);
        self::assertSame("1250\u{a0}Swiss <b>francs</b>", $price());

        $this->database()->executeStatement("UPDATE sold_swapped_item SET currency = 'CZK' WHERE id = (SELECT sold_swapped_item_id FROM previously_owned_puzzle WHERE id = :id)", ['id' => $this->entryId]);
        self::assertSame("CZK\u{a0}1250", $price());

        $this->database()->executeStatement('UPDATE sold_swapped_item SET currency = NULL WHERE id = (SELECT sold_swapped_item_id FROM previously_owned_puzzle WHERE id = :id)', ['id' => $this->entryId]);
        self::assertSame('1250', $price(), 'none is known: a bare number, although the list has one today');
    }

    public function testSomebodyWithoutEntriesSeesTheEmptyState(): void
    {
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_REGULAR);

        $crawler = $this->browser->request('GET', self::LIST_URL);

        $this->assertResponseIsSuccessful();
        self::assertCount(1, $crawler->filter('[data-testid="previously-owned-empty"]'));
        self::assertCount(0, $crawler->filter('[data-testid="previously-owned-row"]'));
    }

    public function testAGuestIsSentToSignIn(): void
    {
        $this->browser->request('GET', self::LIST_URL);
        self::assertResponseRedirects();

        $this->browser->request('GET', $this->entryUrl());
        self::assertResponseRedirects();
    }

    public function testTheSheetShowsWhatTheCopyKept(): void
    {
        TestingLogin::asPlayer($this->browser, self::OWNER);

        $crawler = $this->browser->request('GET', $this->entryUrl(), server: ['HTTP_TURBO_FRAME' => 'modal-frame']);

        $this->assertResponseIsSuccessful();
        self::assertStringContainsString('no-store', (string) $this->browser->getResponse()->headers->get('Cache-Control'));
        $sheet = $crawler->filter('[data-testid="previously-owned-sheet"]');
        self::assertStringContainsString('Puzzle Collection, My Ravensburger Collection, My Trefl Collection', $sheet->text());
        self::assertStringContainsString('Shelf', $crawler->filter('[data-testid="previously-owned-my-fields"]')->text());
        self::assertStringContainsString('Top shelf', $crawler->filter('[data-testid="previously-owned-my-fields"]')->text());
        self::assertStringContainsString(self::CAPTION, $sheet->text());
        self::assertStringContainsString('X-Amz-Signature', (string) $sheet->filter('img[referrerpolicy="no-referrer"]')->attr('src'));
        self::assertCount(1, $crawler->filter('[data-testid="previously-owned-delete"]'));
        $photo = $sheet->filter('[data-controller="photo-viewer"] a[data-photo-viewer-target="item"][data-action="photo-viewer#open"]');
        self::assertSame(self::CAPTION, $photo->attr('data-alt'), 'The photo opens in the site\'s viewer');
        self::assertSame(self::CAPTION, $photo->attr('data-caption'), 'with its caption under it');

        // A page of its own without the modal
        $this->browser->request('GET', $this->entryUrl());
        $this->assertResponseIsSuccessful();
    }

    public function testNobodyElseOpensTheSheet(): void
    {
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_REGULAR);

        $this->browser->request('GET', $this->entryUrl());
        self::assertResponseStatusCodeSame(404);
        // Not found, not forbidden - an entry of somebody else is never told apart from none

        $this->browser->request('POST', $this->entryUrl() . '/delete', ['_token' => 'csrf-token'], server: self::SAME_ORIGIN);
        self::assertResponseStatusCodeSame(404);
        self::assertSame(1, $this->entries());
    }

    public function testDeletingAnEntryTakesItsPhotosAndKeepsTheSale(): void
    {
        TestingLogin::asPlayer($this->browser, self::OWNER);
        $this->browser->disableReboot();
        $crawler = $this->browser->request('GET', $this->entryUrl(), server: ['HTTP_TURBO_FRAME' => 'modal-frame']);
        $token = $crawler->filter('[data-testid="previously-owned-delete"] input[name="_token"]')->attr('value');
        $path = $this->database()->fetchOne('SELECT path FROM copy_photo WHERE previously_owned_puzzle_id = :id', ['id' => $this->entryId]);

        $this->browser->request('POST', $this->entryUrl() . '/delete', ['_token' => $token], server: [
            ...self::SAME_ORIGIN,
            'HTTP_TURBO_FRAME' => 'modal-frame',
            'HTTP_ACCEPT' => 'text/vnd.turbo-stream.html, text/html',
        ]);

        $this->assertResponseIsSuccessful();
        $stream = (string) $this->browser->getResponse()->getContent();
        // The only entry: the list becomes the empty state
        self::assertStringContainsString('action="update" target="previously-owned-list"', $stream);
        self::assertStringContainsString('data-testid="previously-owned-empty"', $stream);
        self::assertSame(0, $this->entries());
        self::assertSame(0, $this->database()->fetchOne('SELECT COUNT(*) FROM copy_photo WHERE player_id = :owner', ['owner' => self::OWNER]));
        self::assertNotFalse($this->database()->fetchOne('SELECT id FROM sold_swapped_item WHERE seller_id = :owner AND puzzle_id = :puzzle', ['owner' => self::OWNER, 'puzzle' => PuzzleFixture::PUZZLE_500_02]), 'The sale stays');

        $transport = self::getContainer()->get('messenger.transport.async');
        self::assertInstanceOf(InMemoryTransport::class, $transport);
        $queued = [];
        foreach ($transport->getSent() as $envelope) {
            if ($envelope->getMessage() instanceof DeleteCopyPhotoObjects) {
                $queued = [...$queued, ...$envelope->getMessage()->paths];
            }
        }
        self::assertContains($path, $queued, 'The objects go after the commit, when nothing references them');
    }

    public function testAnExpiredTokenDeletesNothing(): void
    {
        TestingLogin::asPlayer($this->browser, self::OWNER);

        $this->browser->request('POST', $this->entryUrl() . '/delete', ['_token' => 'stale']);

        self::assertResponseRedirects(self::LIST_URL);
        self::assertSame(1, $this->entries());
    }

    public function testAnExpiredTokenInTheSheetClosesItWithAWarning(): void
    {
        TestingLogin::asPlayer($this->browser, self::OWNER);

        $this->browser->request('POST', $this->entryUrl() . '/delete', ['_token' => 'stale'], server: [
            ...self::SAME_ORIGIN,
            'HTTP_TURBO_FRAME' => 'modal-frame',
            'HTTP_ACCEPT' => 'text/vnd.turbo-stream.html, text/html',
        ]);

        $this->assertResponseIsSuccessful();
        self::assertStringStartsWith('text/vnd.turbo-stream.html', (string) $this->browser->getResponse()->headers->get('Content-Type'));
        $stream = (string) $this->browser->getResponse()->getContent();
        self::assertStringContainsString('floating-message is-trouble', $stream);
        self::assertStringContainsString('target="toast-container"', $stream);
        self::assertStringNotContainsString('previously-owned-list', $stream);
        self::assertSame(1, $this->entries());
    }

    public function testTheSoldHistoryLinksIt(): void
    {
        TestingLogin::asPlayer($this->browser, self::OWNER);

        $crawler = $this->browser->request('GET', '/en/sold-swapped-history/' . self::OWNER);

        $this->assertResponseIsSuccessful();
        self::assertSame(self::LIST_URL, $crawler->filter('[data-testid="history-previously-owned"]')->attr('href'));
    }

    private function entryUrl(): string
    {
        return self::LIST_URL . '/' . $this->entryId;
    }

    private function entries(): int
    {
        $count = $this->database()->fetchOne('SELECT COUNT(*) FROM previously_owned_puzzle WHERE player_id = :owner', ['owner' => self::OWNER]);
        assert(is_int($count));

        return $count;
    }

    private function database(): Connection
    {
        return self::getContainer()->get(Connection::class);
    }
}
