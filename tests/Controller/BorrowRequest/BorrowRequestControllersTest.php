<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller\BorrowRequest;

use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\DataProvider;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Message\AskToBorrowPuzzles;
use SpeedPuzzling\Web\Repository\PlayerRepository;
use SpeedPuzzling\Web\Services\BorrowRequest\BorrowRequestEmailsUnsubscribeUrl;
use SpeedPuzzling\Web\Tests\BorrowSeeding;
use SpeedPuzzling\Web\Tests\OneThingPageAssertions;
use SpeedPuzzling\Web\Tests\TestClock;
use SpeedPuzzling\Web\Tests\TestingLogin;
use SpeedPuzzling\Web\Tests\UsedUpLimits;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * "Ask to borrow" over the web (docs/features/wishlist-availability.md): the wishlist shows offers and favorites who
 * own a puzzle, the sheet asks them, the owner answers on the request page, only the two sides see it.
 */
final class BorrowRequestControllersTest extends WebTestCase
{
    use OneThingPageAssertions;
    use BorrowSeeding;
    use UsedUpLimits;

    private const string SAME_ORIGIN = 'http://localhost';

    private KernelBrowser $browser;
    private string $asker;
    private string $owner;
    private string $lighthouse;

    protected function setUp(): void
    {
        $this->browser = self::createClient();

        $this->asker = $this->seedPlayer('Jana', country: 'cz', userId: 'test|borrow-asker');
        $this->owner = $this->seedPlayer('Anna', userId: 'test|borrow-owner');
        $this->lighthouse = $this->seedPuzzle(1000, 'Lighthouse at Dusk');

        $this->seedFavorite($this->asker, $this->owner);
        $this->seedCollectionVisibility($this->owner, true);
        $this->seedOwned($this->owner, $this->lighthouse);
        $this->seedWished($this->asker, $this->lighthouse);
        $this->seedListing($this->seedPlayer('Seller'), $this->lighthouse, shipsTo: ['cz']);
        $this->borrowDatabase()->executeStatement("UPDATE player SET wish_list_visibility = 'public' WHERE id = :id", ['id' => $this->asker]);
    }

    public function testTheOwnerOfTheWishlistSeesOffersAndWhoCouldLendIt(): void
    {
        TestingLogin::asPlayer($this->browser, $this->asker);
        // The offers are a quiet line and asking is a button: both stay beside "Confirm your e-mail"
        $crawler = $this->browser->request('GET', '/en/wish-list/' . $this->asker);
        self::assertSame(['Confirm your e-mail'], $crawler->filter('.notice-title')->each(static fn (Crawler $title): string => $title->text()));
        self::assertCount(1, $crawler->filter('.notice'));
        self::assertCount(1, $crawler->filter('[data-testid="ask-to-borrow"]'));
        self::assertCount(1, $crawler->filter('[data-testid="wishlist-offers"]'));

        $this->borrowDatabase()->executeStatement('UPDATE user_account SET email_verified_at = registered_at WHERE user_id = :user', ['user' => 'test|borrow-asker']);
        $crawler = $this->browser->request('GET', '/en/wish-list/' . $this->asker);

        $this->assertResponseIsSuccessful();
        self::assertCount(0, $crawler->filter('.notice'));
        $content = (string) $this->browser->getResponse()->getContent();
        self::assertStringContainsString('1 offer', $content);
        self::assertStringContainsString('Ships to you', $content);
        self::assertStringContainsString('Anna has it', $content);
        self::assertSame('1 is on the marketplace, 1 ships to you. See it', $crawler->filter('[data-testid="wishlist-offers"]')->text());
        self::assertSame('/en/marketplace?onMyWishlist=1&shipToMyCountry=1', $crawler->filter('[data-testid="wishlist-offers"] a')->attr('href'));
        // The first button of the page; the list is public, so Edit gave up its place beside Share and is behind ⋯
        $ask = $crawler->filter('.page-head-buttons > :first-child');
        self::assertSame('Ask to borrow 1', $ask->filter('.d-sm-inline')->text() . ' ' . $ask->filter('.page-head-count')->text());
        self::assertSame(json_encode([$this->lighthouse]), $ask->attr('data-collection-selection-puzzles-param'));
        self::assertSame('People you follow could lend you 1 puzzle from this list.', $ask->attr('title'));
        self::assertSame(['Edit', 'My borrow requests'], $crawler->filter('.page-head-buttons .dropdown-menu .dropdown-item')->each(static fn (Crawler $item): string => $item->text()));
        // Asking is free: a player without a membership gets the selection with "Ask to borrow"
        self::assertCount(1, $crawler->filter('button[formaction="/en/borrow-requests/ask"]'));
    }

    public function testTheLineOfTheOffersSaysOnlyWhatIsKnown(): void
    {
        TestingLogin::asPlayer($this->browser, $this->asker);
        $line = fn (): Crawler => $this->browser->request('GET', '/en/wish-list/' . $this->asker)->filter('[data-testid="wishlist-offers"]');

        $this->borrowDatabase()->executeStatement("UPDATE player SET country = 'jp' WHERE id = :id", ['id' => $this->asker]);
        self::assertSame('1 is on the marketplace, none ships to you. See it', $line()->text());
        self::assertSame('/en/marketplace?onMyWishlist=1', $line()->filter('a')->attr('href'));

        $this->borrowDatabase()->executeStatement('UPDATE player SET country = NULL WHERE id = :id', ['id' => $this->asker]);
        self::assertSame('1 is on the marketplace. See it', $line()->text());

        $this->borrowDatabase()->executeStatement('UPDATE sell_swap_list_item SET published_on_marketplace = false WHERE puzzle_id = :puzzle', ['puzzle' => $this->lighthouse]);
        self::assertCount(0, $line());
    }

    public function testAVisitorSeesTheOffersOnly(): void
    {
        TestingLogin::asPlayer($this->browser, $this->owner);
        $this->browser->request('GET', '/en/wish-list/' . $this->asker);

        $this->assertResponseIsSuccessful();
        $content = (string) $this->browser->getResponse()->getContent();
        self::assertStringContainsString('1 offer', $content);
        self::assertStringNotContainsString('wishlist-offers', $content);
        self::assertStringNotContainsString('has it', $content);
        self::assertStringNotContainsString('/en/borrow-requests/ask', $content);
    }

    public function testTheSheetAsksTheOwnerAndTheOwnerAnswersOnTheRequestPage(): void
    {
        TestingLogin::asPlayer($this->browser, $this->asker);

        $crawler = $this->browser->request('POST', '/en/borrow-requests/ask', [
            '_token' => 'csrf-token',
            'puzzleIds' => [$this->lighthouse],
        ], server: ['HTTP_ORIGIN' => self::SAME_ORIGIN, 'HTTP_TURBO_FRAME' => 'modal-frame']);
        $this->assertResponseIsSuccessful();
        self::assertCount(1, $crawler->filter('[data-borrow-ask-sheet-target="chips"] input[name="assignments[' . $this->owner . '][]"][value="' . $this->lighthouse . '"]'));
        self::assertSame('People you follow could lend you this puzzle. Ask the fewest people for the most puzzles.', $crawler->filter('[data-testid="ask-sheet-lead"]')->text());
        self::assertSame('A', $crawler->filter('[data-borrow-ask-sheet-target="group"] .lb-avatar')->text(), 'Anna has neither a photo nor a country');

        $this->browser->request('POST', '/en/borrow-requests/send', [
            '_token' => 'csrf-token',
            'sendId' => Uuid::uuid7()->toString(),
            'assignments' => [$this->owner => [$this->lighthouse]],
            'notes' => [$this->owner => 'Saturday?'],
        ], server: ['HTTP_ORIGIN' => self::SAME_ORIGIN]);
        $this->assertResponseRedirects('/en/wish-list/' . $this->asker);

        $requestId = $this->connection()->fetchOne('SELECT id FROM borrow_request WHERE asker_id = :asker', ['asker' => $this->asker]);
        self::assertIsString($requestId);
        $url = '/en/borrow-requests/' . $requestId;

        // The asker's wishlist now says it is waiting
        $this->browser->request('GET', '/en/wish-list/' . $this->asker);
        self::assertStringContainsString('Asked Anna · waiting', (string) $this->browser->getResponse()->getContent());

        // Nobody else sees the request
        TestingLogin::asPlayer($this->browser, $this->seedPlayer('Stranger', userId: 'test|borrow-stranger'));
        $this->browser->request('GET', $url);
        $this->assertResponseStatusCodeSame(404);

        TestingLogin::asPlayer($this->browser, $this->owner);
        $crawler = $this->browser->request('GET', $url);
        $this->assertResponseIsSuccessful();
        self::assertCount(1, $crawler->filter('[data-testid="borrow-request-answer-form"]'));
        self::assertStringContainsString('Saturday?', (string) $this->browser->getResponse()->getContent());

        $itemId = $this->connection()->fetchOne('SELECT id FROM borrow_request_item WHERE request_id = :id', ['id' => $requestId]);
        self::assertIsString($itemId);
        // The three answers of the page itself, none chosen beforehand
        self::assertSame(['yes', 'not_owned', 'declined'], $crawler->filter('input[type="radio"][name="answers[' . $itemId . ']"]')->extract(['value']));
        self::assertCount(0, $crawler->filter('input[type="radio"][checked]'));
        $form = $crawler->filter('[data-testid="borrow-request-answer-form"]')->form();
        $this->browser->submit($form, ['answers[' . $itemId . ']' => 'yes'], ['HTTP_ORIGIN' => self::SAME_ORIGIN]);

        // A yes leads into the chat with the asker
        $conversationId = $this->connection()->fetchOne('SELECT id FROM conversation WHERE initiator_id = :owner AND recipient_id = :asker', ['owner' => $this->owner, 'asker' => $this->asker]);
        self::assertIsString($conversationId);
        $this->assertResponseRedirects();
        self::assertStringContainsString($conversationId, (string) $this->browser->getResponse()->headers->get('Location'));
        self::assertSame('yes', $this->connection()->fetchOne('SELECT status FROM borrow_request_item WHERE id = :id', ['id' => $itemId]));

        // Both tabs of the list render
        $this->browser->request('GET', '/en/borrow-requests?tab=received');
        $this->assertResponseIsSuccessful();
        self::assertStringContainsString('From Jana', (string) $this->browser->getResponse()->getContent());

        TestingLogin::asPlayer($this->browser, $this->asker);
        $this->browser->request('GET', '/en/borrow-requests');
        $this->assertResponseIsSuccessful();
        self::assertStringContainsString('To Anna', (string) $this->browser->getResponse()->getContent());
    }

    /**
     * The sheet holds a note for each person and who is asked for which puzzle: it stays, only the sentence is put into it.
     */
    public function testOverTheHourlyLimitTheSheetStays(): void
    {
        TestingLogin::asPlayer($this->browser, $this->asker);
        $sheet = $this->browser->request('POST', '/en/borrow-requests/ask', ['_token' => 'csrf-token', 'puzzleIds' => [$this->lighthouse]], server: ['HTTP_ORIGIN' => self::SAME_ORIGIN, 'HTTP_TURBO_FRAME' => 'modal-frame']);
        self::assertCount(1, $sheet->filter('.modal-body > #borrow-ask-refused:first-child'));

        $this->useUp('limiter.borrow_request', $this->asker);
        $this->browser->request('POST', '/en/borrow-requests/send', [
            '_token' => 'csrf-token',
            'sendId' => Uuid::uuid7()->toString(),
            'assignments' => [$this->owner => [$this->lighthouse]],
            'notes' => [$this->owner => 'Saturday?'],
        ], server: ['HTTP_ORIGIN' => self::SAME_ORIGIN, 'HTTP_TURBO_FRAME' => 'modal-frame']);

        $this->assertResponseStatusCodeSame(422);
        $stream = (string) $this->browser->getResponse()->getContent();
        self::assertSame(1, substr_count($stream, '<turbo-stream'), 'Nothing but the sentence: the sheet is neither closed nor drawn anew');
        self::assertStringContainsString('action="update" target="borrow-ask-refused"', $stream);
        self::assertStringContainsString('role="alert"', $stream);
        self::assertStringContainsString('a lot of borrow requests in the last hour', $stream);
        self::assertSame(0, $this->connection()->fetchOne('SELECT COUNT(*) FROM borrow_request WHERE asker_id = :asker', ['asker' => $this->asker]));
    }

    public function testOnlyAPuzzleAnsweredNotOwnedWithItsTickLeavesTheCollection(): void
    {
        $puzzles = [$this->lighthouse];

        foreach (['Night Garden', 'Red Barn', 'Harbour'] as $name) {
            $puzzles[] = $puzzle = $this->seedPuzzle(500, $name);
            $this->seedOwned($this->owner, $puzzle);
            $this->seedWished($this->asker, $puzzle);
        }

        $this->browser->getContainer()->get(MessageBusInterface::class)->dispatch(new AskToBorrowPuzzles(Uuid::uuid7()->toString(), $this->asker, [$this->owner => $puzzles]));
        $requestId = $this->connection()->fetchOne('SELECT id FROM borrow_request WHERE asker_id = :asker', ['asker' => $this->asker]);
        self::assertIsString($requestId);
        /** @var array<string, string> $items puzzle id => item id */
        $items = $this->connection()->fetchAllKeyValue('SELECT puzzle_id, id FROM borrow_request_item WHERE request_id = :id', ['id' => $requestId]);
        [$ticked, $unticked, $declined, $unanswered] = $puzzles;

        TestingLogin::asPlayer($this->browser, $this->owner);
        $page = $this->browser->request('GET', '/en/borrow-requests/' . $requestId);
        $this->assertResponseIsSuccessful();
        // The tick stands right after "I don't have it any more" and shows only with it, ticked as before
        self::assertCount(4, $page->filter('.field-choice:has(input[value="not_owned"]) + .field-inside--chosen input[name="removeFromCollection[]"][checked]'));

        // What a page sends, whether it hides the ticks or, opened before that, shows them all
        $this->browser->request('POST', '/en/borrow-requests/' . $requestId, [
            '_token' => 'csrf-token',
            'answers' => [$items[$ticked] => 'not_owned', $items[$unticked] => 'not_owned', $items[$declined] => 'declined'],
            'removeFromCollection' => [$items[$ticked], $items[$declined], $items[$unanswered]],
        ], server: ['HTTP_ORIGIN' => self::SAME_ORIGIN]);
        $this->assertResponseRedirects('/en/borrow-requests/' . $requestId);

        $left = $this->connection()->fetchFirstColumn('SELECT puzzle_id FROM collection_item WHERE player_id = :owner', ['owner' => $this->owner]);
        self::assertEqualsCanonicalizing([$unticked, $declined, $unanswered], $left);

        // The last answer: nothing on the page asks for one any more
        self::assertStringContainsString('Answer for each puzzle', $page->text());
        $this->browser->request('POST', '/en/borrow-requests/' . $requestId, [
            '_token' => 'csrf-token',
            'answers' => [$items[$unanswered] => 'declined'],
        ], server: ['HTTP_ORIGIN' => self::SAME_ORIGIN]);
        $page = $this->browser->followRedirect();
        self::assertStringNotContainsString('Answer for each puzzle', $page->text());
        self::assertCount(1, $page->filter('.form-end button[name="chat"]'));
        self::assertStringNotContainsString('Send answers', $page->text());
    }

    /**
     * One state, two sides: the word of the asker told the lender the opposite, or spoke of them as of somebody else.
     */
    #[DataProvider('provideStatesOfTwoSides')]
    public function testAStateReadsRightOnBothSides(string $status, string $lendersWord, string $askersWord): void
    {
        $this->browser->getContainer()->get(MessageBusInterface::class)->dispatch(new AskToBorrowPuzzles(Uuid::uuid7()->toString(), $this->asker, [$this->owner => [$this->lighthouse]]));
        $requestId = $this->connection()->fetchOne('SELECT id FROM borrow_request WHERE asker_id = :asker', ['asker' => $this->asker]);
        self::assertIsString($requestId);

        // The hint about a yes: while the puzzle waits, not once there is nothing left to answer or to lend
        TestingLogin::asPlayer($this->browser, $this->owner);
        self::assertStringContainsString('A yes opens a chat', $this->browser->request('GET', '/en/borrow-requests/' . $requestId)->filter('main')->text());
        $this->connection()->executeStatement('UPDATE borrow_request_item SET status = :status, answered_at = ' . TestClock::SQL_NOW . ' WHERE request_id = :id', ['id' => $requestId, 'status' => $status]);
        self::assertStringNotContainsString('A yes opens a chat', $this->browser->request('GET', '/en/borrow-requests/' . $requestId)->filter('main')->text());

        foreach ([[$this->owner, '?tab=received', $lendersWord], [$this->asker, '', $askersWord]] as [$reader, $tab, $word]) {
            TestingLogin::asPlayer($this->browser, $reader);

            foreach (['/en/borrow-requests/' . $requestId, '/en/borrow-requests' . $tab] as $page) {
                $label = $this->browser->request('GET', $page)->filter('main .card .label-pill');
                self::assertResponseIsSuccessful();
                self::assertSame([$word], $label->each(static fn (Crawler $pill): string => $pill->text()), $page);
            }
        }
    }

    /**
     * @return iterable<string, array{string, string, string}>
     */
    public static function provideStatesOfTwoSides(): iterable
    {
        yield 'handed over' => ['lent', 'Lent', 'Borrowed'];
        yield 'not there any more' => ['not_owned', 'No longer have it', "Doesn't have it any more"];
    }

    public function testTheSignedLinkUnsubscribesOnlyOnPost(): void
    {
        $url = $this->browser->getContainer()->get(BorrowRequestEmailsUnsubscribeUrl::class)->forPlayer($this->owner, 'en');

        $this->browser->request('GET', $url);
        $this->assertResponseIsSuccessful();
        self::assertSaysOneThing($this->browser->getCrawler(), null, 'Stop e-mails about borrow requests?', $url);
        self::assertTrue($this->browser->getContainer()->get(PlayerRepository::class)->get($this->owner)->borrowRequestEmails);

        $this->browser->request('POST', $url, ['List-Unsubscribe' => 'One-Click']);
        $this->assertResponseIsSuccessful();
        self::assertFalse($this->connection()->fetchOne('SELECT borrow_request_emails FROM player WHERE id = :id', ['id' => $this->owner]));

        $this->browser->request('POST', '/en/borrow-request-emails/unsubscribe/' . $this->owner);
        $this->assertResponseStatusCodeSame(404);
    }

    private function connection(): Connection
    {
        return $this->browser->getContainer()->get(Connection::class);
    }
}
