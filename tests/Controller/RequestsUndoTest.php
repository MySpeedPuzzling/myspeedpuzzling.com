<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller;

use Doctrine\DBAL\Connection;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Message\AnswerBorrowRequest;
use SpeedPuzzling\Web\Message\AskToBorrowPuzzles;
use SpeedPuzzling\Web\Message\BlockUser;
use SpeedPuzzling\Web\Tests\BorrowSeeding;
use SpeedPuzzling\Web\Tests\DataFixtures\PartnerFinderFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\ListingRequestSeeding;
use SpeedPuzzling\Web\Tests\TestClock;
use SpeedPuzzling\Web\Tests\TestingLogin;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * A request, a partner listing and a pair without results go at once and the message brings them back; a request with a yes asks
 * first (docs/features/undo.md "Requests, pairs and listings").
 */
final class RequestsUndoTest extends WebTestCase
{
    use BorrowSeeding;
    use ListingRequestSeeding;

    private const string UNDO = '.floating-message form[data-undo]';

    private KernelBrowser $browser;
    private Connection $database;

    protected function setUp(): void
    {
        $this->browser = self::createClient();
        $this->database = self::getContainer()->get(Connection::class);
    }

    public function testABorrowRequestWithoutAnAnswerComesBack(): void
    {
        [$asker, $owner, $puzzles, $url] = $this->borrowRequest();
        $before = $this->rows('borrow_request_item');

        $page = $this->browser->request('GET', $url);
        $form = $page->selectButton('Withdraw request')->closest('form');
        self::assertNotNull($form);
        self::assertNull($form->attr('data-turbo-confirm'), 'At once');
        self::assertStringContainsString('a chat opens', $page->filter('main')->text());

        $page = $this->submit($form);
        self::assertStringNotContainsString('a chat opens', $page->filter('main')->text(), 'Nobody is asked any more');
        self::assertSame(['withdrawn', 'withdrawn'], array_column($this->rows('borrow_request_item'), 'status'));
        self::assertSame('Request withdrawn.', $this->said($page));

        $undo = $page->filter(self::UNDO);
        self::assertSame('Your request is open again.', $this->said($this->submit($undo)));
        self::assertSame($before, $this->rows('borrow_request_item'));

        // Tapped twice
        $this->submit($undo);
        self::assertSame($before, $this->rows('borrow_request_item'));

        // One puzzle of it: Undo brings back this one
        $one = $this->browser->request('GET', $url)->selectButton('Withdraw')->closest('form');
        self::assertNotNull($one);
        $undo = $this->submit($one)->filter(self::UNDO);
        self::assertCount(1, $undo->filter('input[name="items[]"], input[name^="items["]'));

        // Asked for once more in the meantime: there are not two of them
        $this->bus()->dispatch(new AskToBorrowPuzzles(Uuid::uuid7()->toString(), $asker, [$owner => $puzzles]));
        $this->assertRefused($undo, 'borrow_request_item');
    }

    public function testABorrowRequestWithAYesAsksFirstAndAnOldPageTakesNothing(): void
    {
        [, $owner, , $url, $requestId] = $this->borrowRequest();
        $oldPage = $this->browser->request('GET', $url)->selectButton('Withdraw request')->closest('form');
        self::assertNotNull($oldPage);

        $itemId = $this->database->fetchOne('SELECT id FROM borrow_request_item WHERE request_id = :id LIMIT 1', ['id' => $requestId]);
        self::assertIsString($itemId);
        $this->bus()->dispatch(new AnswerBorrowRequest($requestId, $owner, [$itemId => 'yes']));
        $answered = $this->rows('borrow_request_item');

        $page = $this->submit($oldPage);
        self::assertSame($answered, $this->rows('borrow_request_item'));
        self::assertSame('There is an answer now. Please look at it before you withdraw your request.', trim($page->filter('main [data-flash]')->text()));

        $form = $page->selectButton('Withdraw request')->closest('form');
        self::assertNotNull($form);
        self::assertSame('Withdraw your request? Anna has already said yes. You would have to ask again.', $form->attr('data-turbo-confirm'));
        self::assertCount(1, $page->filter('form[data-turbo-confirm] input[name="itemId"]'), 'Only the puzzle with the yes asks');
        self::assertStringContainsString("I've got it", $page->filter('main')->text(), 'What to do once the puzzle is here');

        $page = $this->submit($form);
        self::assertSame(['withdrawn', 'withdrawn'], array_column($this->rows('borrow_request_item'), 'status'));
        self::assertCount(0, $page->filter(self::UNDO));
    }

    public function testASellSwapRequestComesBackUnlessTheSellerIsBlockedSince(): void
    {
        [$buyer, $seller, $url] = $this->listingRequest();
        $before = $this->rows('listing_request_item');

        $form = $this->browser->request('GET', $url)->selectButton('Withdraw request')->closest('form');
        self::assertNotNull($form);
        self::assertNull($form->attr('data-turbo-confirm'));

        $undo = $this->submit($form)->filter(self::UNDO);
        self::assertSame('Your request is open again.', $this->said($this->submit($undo)));
        self::assertSame($before, $this->rows('listing_request_item'));

        $undo = $this->submit($form)->filter(self::UNDO);
        $this->bus()->dispatch(new BlockUser($buyer, $seller));
        $this->assertRefused($undo, 'listing_request_item');
    }

    public function testASellSwapRequestWithAYesAsksFirst(): void
    {
        [, $seller, $url, $requestId, $listing] = $this->listingRequest();
        self::assertStringContainsString('a chat opens', $this->browser->request('GET', $url)->filter('main')->text());
        $this->answerRequest($requestId, $seller, [$this->itemIdFor($requestId, $listing) => 'yes']);

        $page = $this->browser->request('GET', $url);
        self::assertStringNotContainsString('a chat opens', $page->filter('main')->text(), 'The answer is here');
        $form = $page->selectButton('Withdraw request')->closest('form');
        self::assertNotNull($form);
        self::assertSame('Withdraw your request? Anna has already said yes. What is reserved for you becomes free again.', $form->attr('data-turbo-confirm'));

        self::assertCount(0, $this->submit($form)->filter(self::UNDO));
        self::assertFalse((bool) $this->database->fetchOne('SELECT reserved FROM sell_swap_list_item WHERE id = :id', ['id' => $listing]));
    }

    public function testAPartnerListingIsOpenAgain(): void
    {
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_REGULAR);
        $listing = fn (): array|false => $this->database->fetchAssociative('SELECT closed_at, closed_reason FROM partner_listing WHERE id = :id', ['id' => PartnerFinderFixture::LISTING_REGULAR_PAIR]);
        $close = ['_token' => 'csrf-token', 'reason' => 'withdrawn'];
        $path = '/en/partners/listing/' . PartnerFinderFixture::LISTING_REGULAR_PAIR . '/close';

        $this->browser->request('POST', $path, $close, server: ['HTTP_ORIGIN' => 'http://localhost']);
        $undo = $this->browser->followRedirect()->filter(self::UNDO);
        self::assertSame('Your listing is open again.', $this->said($this->submit($undo)));
        self::assertSame(['closed_at' => null, 'closed_reason' => null], $listing());

        // Not going there any more
        $this->browser->request('POST', $path, $close, server: ['HTTP_ORIGIN' => 'http://localhost']);
        $undo = $this->browser->followRedirect()->filter(self::UNDO);
        $this->database->executeStatement('UPDATE competition_participant SET deleted_at = ' . TestClock::SQL_NOW . ' WHERE player_id = :player', ['player' => PlayerFixture::PLAYER_REGULAR]);
        $this->assertRefused($undo, 'partner_listing');
    }

    public function testAPairWithoutResultsComesBackWithItsNameAndPeople(): void
    {
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_WITH_STRIPE);
        $page = $this->browser->request('GET', '/en/pairs-and-teams');
        $this->browser->request('POST', '/en/pairs-and-teams/new', [
            '_token' => (string) $page->filter('input[name="_token"]')->attr('value'),
            'group_players' => ['#ADMIN', 'Grandma'],
            'team_name' => 'Knitting circle',
        ]);
        $page = $this->browser->followRedirect();
        $team = fn (): array => $this->database->fetchAllAssociative(
            "SELECT t.id, t.name, t.named_by_id, t.named_at, t.composition_key, m.member_key, m.player_id, m.guest_name, m.position
                FROM puzzling_team t INNER JOIN puzzling_team_member m ON m.team_id = t.id WHERE t.name = 'Knitting circle' ORDER BY m.position",
        );
        $before = $team();
        self::assertCount(3, $before);

        $page = $this->submit($page->filter('form[action$="/delete"]'));
        self::assertSame([], $team());

        $undo = $page->filter(self::UNDO);
        $notifications = $this->rows('notification');
        self::assertStringNotContainsString('Grandma', $undo->outerHtml());
        self::assertSame('It is back.', $this->said($this->submit($undo)));
        self::assertSame($before, $team());
        self::assertSame($notifications, $this->rows('notification'), 'Nobody is told of the name again');

        // Somebody else signed in on this device: not theirs to bring back
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_REGULAR);
        $this->assertRefused($undo, 'puzzling_team');
    }

    /**
     * @return array{string, string, list<string>, string, string} asker, owner, puzzles, page, request
     */
    private function borrowRequest(): array
    {
        $asker = $this->seedPlayer('Jana', userId: 'test|undo-asker');
        $owner = $this->seedPlayer('Anna', userId: 'test|undo-owner');
        $puzzles = [$this->seedPuzzle(1000, 'Lighthouse'), $this->seedPuzzle(500, 'Night Garden')];
        $this->seedFavorite($asker, $owner);
        $this->seedCollectionVisibility($owner, true);

        foreach ($puzzles as $puzzle) {
            $this->seedOwned($owner, $puzzle);
            $this->seedWished($asker, $puzzle);
        }

        $this->bus()->dispatch(new AskToBorrowPuzzles(Uuid::uuid7()->toString(), $asker, [$owner => $puzzles]));
        $requestId = $this->database->fetchOne('SELECT id FROM borrow_request WHERE asker_id = :asker', ['asker' => $asker]);
        self::assertIsString($requestId);
        TestingLogin::asPlayer($this->browser, $asker);

        return [$asker, $owner, $puzzles, '/en/borrow-requests/' . $requestId, $requestId];
    }

    /**
     * @return array{string, string, string, string, string} buyer, seller, page, request, listing
     */
    private function listingRequest(): array
    {
        $buyer = $this->seedPlayer('Jana', userId: 'test|undo-buyer');
        $seller = $this->seedPlayer('Anna', userId: 'test|undo-seller');
        $listing = $this->seedListing($seller, $this->seedPuzzle(1000, 'Lighthouse'));
        $this->askFor($buyer, [$seller => [$listing]]);
        $requestId = $this->requestIdOf($buyer, $seller);
        TestingLogin::asPlayer($this->browser, $buyer);

        return [$buyer, $seller, '/en/sell-swap-requests/' . $requestId, $requestId, $listing];
    }

    private function submit(Crawler $form): Crawler
    {
        self::assertCount(1, $form);
        $this->browser->submit($form->form(), serverParameters: ['HTTP_ORIGIN' => 'http://localhost']);
        self::assertResponseRedirects();

        return $this->browser->followRedirect();
    }

    private function assertRefused(Crawler $undo, string $table): void
    {
        $before = $this->rows($table);
        $this->browser->submit($undo->form(), serverParameters: ['HTTP_ORIGIN' => 'http://localhost']);

        self::assertResponseStatusCodeSame(409);
        self::assertSame('', $this->browser->getResponse()->getContent());
        self::assertSame($before, $this->rows($table));
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function rows(string $table): array
    {
        return $this->database->fetchAllAssociative('SELECT * FROM ' . $table . ' ORDER BY id');
    }

    private function said(Crawler $page): string
    {
        return trim($page->filter('.floating-message[data-flash] .floating-message-text')->text());
    }

    private function bus(): MessageBusInterface
    {
        return self::getContainer()->get(MessageBusInterface::class);
    }
}
