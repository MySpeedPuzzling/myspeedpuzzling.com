<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller\SellSwap;

use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Tests\BoxOfferSeeding;
use SpeedPuzzling\Web\Tests\DataFixtures\CompetitionRoundFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\EventCollectionSeeding;
use SpeedPuzzling\Web\Tests\ListingRequestSeeding;
use SpeedPuzzling\Web\Tests\TestingLogin;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\HttpFoundation\Session\FlashBagAwareSessionInterface;

/**
 * An offer of a whole box on the pages (docs/features/multi-box/README.md "What an offer of a box shows"): its cards, the
 * windows about it, what the pages answer, a request for it. A hidden puzzle in it is never told by a number, a name or by
 * anything in the source of the page.
 */
final class BoxOfferPagesTest extends WebTestCase
{
    use BoxOfferSeeding;
    use ListingRequestSeeding;

    private const string SELLER = PlayerFixture::PLAYER_WITH_STRIPE;
    private const string BUYER = PlayerFixture::PLAYER_REGULAR;
    private const array IN_WINDOW = ['HTTP_ACCEPT' => 'text/vnd.turbo-stream.html, text/html', 'HTTP_TURBO_FRAME' => 'modal-frame', 'HTTP_ORIGIN' => 'http://localhost'];

    private KernelBrowser $browser;
    private string $wombat;
    private string $bilby;
    private string $echidna;

    protected function setUp(): void
    {
        $this->browser = self::createClient();
        $this->wombat = $this->seedPuzzle(1000, 'Wombat Meadow', $this->seedManufacturer('Quokka Puzzles'), image: 'wombat.jpg');
        $this->bilby = $this->seedPuzzle(500, 'Bilby Station', $this->seedManufacturer('Numbat Games'), image: 'bilby.jpg');
        $this->echidna = $this->seedPuzzle(300, 'Echidna Bay', image: 'echidna.jpg');
    }

    public function testTheWindowsAreAboutTheWholeBoxAndASaleTakesEveryPuzzle(): void
    {
        $offer = $this->seedBoxOffer(self::SELLER, [$this->wombat, $this->bilby, $this->echidna], 'Bandicoot Days');
        $this->own($this->wombat, 1);
        $this->own($this->bilby, 3);
        TestingLogin::asPlayer($this->browser, self::SELLER);

        foreach (["/en/sell-swap/{$offer}/reserve", "/en/edit-sell-swap-item/{$offer}", "/en/sell-swap/{$offer}/mark-sold"] as $window) {
            $page = $this->browser->request('GET', $window, server: self::IN_WINDOW);
            self::assertResponseIsSuccessful($window);
            $head = $page->filter('[data-testid="offer-box-head"]')->text();
            self::assertStringContainsString('Bandicoot Days', $head, $window);
            self::assertStringContainsString('3 puzzles', $head, $window);
            self::assertStringContainsString('Wombat Meadow, Bilby Station, Echidna Bay', $head, $window);
        }

        self::assertCount(0, $page->filter('[data-testid="sold-copies-line"]'), 'The switch speaks for all of the box.');
        self::assertStringContainsString('Of a puzzle you have more than once, only one copy goes.', $page->filter('.sold-at-home')->text());
        self::assertDoesNotMatchRegularExpression('/\d/', $page->filter('.sold-at-home')->text(), 'No number: a hidden puzzle can be among them.');
        self::assertCount(1, $page->filter('[data-testid="sold-remove-switch"][checked]'));
        self::assertStringContainsString('Also remove its puzzles', $page->filter('.modal-body')->text());

        // From the page of its second puzzle: it can show the others too, so it is loaded again
        $this->browser->request('POST', "/en/sell-swap/{$offer}/mark-sold", ['context' => 'collection-detail'] + $page->filter('#offer-sold')->form()->getPhpValues(), server: self::IN_WINDOW);
        $this->assertPageLoadsAgain();
        self::assertSame('The box is marked as sold/swapped and its puzzles are out of your collections, only one copy of those you have more of. What you kept about them is in Previously owned (My data).', $this->flash());
        self::assertSame([$this->bilby => 2], $this->copies());
    }

    /**
     * Somebody without an account, for the seller's eyes only, as with an offer of one puzzle (05-reserved-status.md)
     */
    public function testABoxIsReservedForANameWrittenByHand(): void
    {
        $offer = $this->seedBoxOffer(self::SELLER, [$this->wombat, $this->bilby], 'Bandicoot Days');
        $pages = ['/en/sell-swap-list/' . self::SELLER, '/en/marketplace?search=wombat', '/en/puzzle/' . $this->bilby];
        TestingLogin::asPlayer($this->browser, self::SELLER);

        $form = $this->browser->request('GET', "/en/sell-swap/{$offer}/reserve", server: self::IN_WINDOW)->filter('form[name="mark_as_reserved_form"]')->form();
        $this->browser->submit($form, ['mark_as_reserved_form[reservedForInput]' => 'Zdenka from the library'], self::IN_WINDOW);
        self::assertResponseIsSuccessful();

        foreach ($pages as $page) {
            $shown = $this->browser->request('GET', $page);
            self::assertStringContainsString('Zdenka from the library', $shown->filter("form[action='/en/sell-swap/{$offer}/unreserve']")->first()->text(), $page);
            self::assertCount(str_contains($page, '/puzzle/') ? 0 : 1, $shown->filter('div[data-testid="listing-reserved-for"]:contains("Zdenka")'), $page);
        }

        $sold = $this->browser->request('GET', "/en/sell-swap/{$offer}/mark-sold", server: self::IN_WINDOW);
        self::assertSame('Zdenka from the library', $sold->filter('[name="mark_as_sold_swapped_form[buyerInput]"]')->attr('value'));

        TestingLogin::asPlayer($this->browser, self::BUYER);
        foreach ($pages as $page) {
            $this->browser->request('GET', $page);
            self::assertResponseIsSuccessful($page);
            self::assertStringNotContainsString('Zdenka', (string) $this->browser->getResponse()->getContent(), $page);
        }
    }

    public function testRemoveAsksAboutTheBoxAndTakesOnlyTheOfferThatWasSeen(): void
    {
        $offer = $this->seedBoxOffer(self::SELLER, [$this->wombat, $this->bilby], 'Bandicoot "Days"');
        TestingLogin::asPlayer($this->browser, self::SELLER);

        $list = $this->browser->request('GET', '/en/sell-swap-list/' . self::SELLER);
        $marketplace = $this->browser->request('GET', '/en/marketplace?search=wombat');
        $puzzle = $this->browser->request('GET', '/en/puzzle/' . $this->bilby);

        // What stands over the list behind the dots, on the page and in the apps (native_action_list.js)
        foreach (['list' => $list, 'marketplace' => $marketplace] as $where => $page) {
            $actions = $page->filter('ul.action-list[data-list-title*="Bandicoot"]');
            self::assertCount(1, $actions, $where);
            self::assertSame(['Bandicoot "Days"', 'Bandicoot "Days"', '2 puzzles'], array_map($actions->attr(...), ['data-list-title', 'data-list-row', 'data-list-note']), $where);
            self::assertStringContainsString('wombat', (string) $actions->attr('data-list-picture'), $where);
        }

        foreach (['list' => [$list, $this->wombat], 'puzzle' => [$puzzle, $this->bilby]] as $where => [$page, $first]) {
            $form = $page->filter("form[action$='/{$first}/remove'][action*='/sell-swap/']")->first();
            self::assertStringContainsString('Remove the box Bandicoot "Days"', (string) $form->attr('data-turbo-confirm'), $where);
            self::assertSame($offer, $form->filter('input[name="item_id"]')->attr('value'), $where);
        }

        $this->browser->request('POST', "/en/sell-swap/{$this->bilby}/remove", ['item_id' => Uuid::uuid7()->toString(), 'context' => 'detail'], server: self::IN_WINDOW);
        self::assertSame(1, $this->offers($offer), 'Another offer than the one on the page');
        $this->assertPageLoadsAgain();
        self::assertStringStartsWith('This listing is no longer available', $this->flash('warning'));

        $this->browser->request('POST', "/en/sell-swap/{$this->bilby}/remove", ['item_id' => $offer, 'context' => 'detail'], server: self::IN_WINDOW);
        $this->assertPageLoadsAgain();
        self::assertSame('The box was removed from your sell/swap list.', $this->flash());
        self::assertSame(0, $this->offers($offer));
    }

    public function testAPuzzleOfferedInABoxIsNotOfferedAlone(): void
    {
        TestingLogin::asPlayer($this->browser, self::SELLER);
        $values = $this->browser->request('GET', "/en/sell-swap/{$this->bilby}/add")->filter('form[name="add_to_sell_swap_list_form"]')->form()->getPhpValues();
        $values['add_to_sell_swap_list_form'] = [...(array) $values['add_to_sell_swap_list_form'], 'listingType' => 'sell', 'condition' => 'like_new', 'comment' => 'Kept words'];
        $words = 'You already offer Bilby Station in the box Bandicoot Days. A puzzle can be in one offer only.';

        // The box is offered while the form is open
        $this->seedBoxOffer(self::SELLER, [$this->wombat, $this->bilby], 'Bandicoot Days');
        $this->browser->request('POST', "/en/sell-swap/{$this->bilby}/add", $values, server: ['HTTP_ORIGIN' => 'http://localhost']);
        self::assertStringContainsString($words, (string) $this->browser->getCrawler()->text());

        $window = $this->browser->request('GET', "/en/sell-swap/{$this->bilby}/add", server: self::IN_WINDOW);
        self::assertStringContainsString($words, $window->text());
    }

    /**
     * A box one of whose puzzles is hidden looks like a box the database knows only a part of - whichever puzzle it is.
     */
    public function testNothingOnThePagesTellsThatAPuzzleIsHidden(): void
    {
        $picture = $this->seedPuzzle(7753, 'Numbat Lighthouse', $this->seedManufacturer('Potoroo'), image: 'numbat.jpg', hideImageUntil: self::farAhead());
        $whole = $this->seedPuzzle(7753, 'Numbat Lighthouse', $this->seedManufacturer('Potoroo'), image: 'numbat.jpg', hideUntil: self::farAhead());
        $known = [$this->wombat, $this->bilby, $this->echidna];
        $asIfNotKnown = $this->pagesWith($known);
        self::assertStringContainsString('3 puzzles', $asIfNotKnown['a buyer, list']);
        self::assertStringContainsString('Wombat Meadow', $asIfNotKnown['a buyer, marketplace']);

        self::assertSame('', $asIfNotKnown['said of the hidden one']);

        foreach (['only its picture' => $picture, 'all of it' => $whole] as $what => $hidden) {
            foreach (['the first' => [$hidden, ...$known], 'the last' => [...$known, $hidden]] as $which => $puzzles) {
                $pages = $this->pagesWith($puzzles, $hidden);

                foreach ($pages as $where => $source) {
                    // Hidden altogether the offer is not there for anybody but its seller (SecretPuzzleInBoxOfferTest)
                    if ($what === 'only its picture' || str_starts_with($where, 'the seller') || $where === 'said of the hidden one') {
                        self::assertSame($asIfNotKnown[$where], $source, "{$what}, {$which}, {$where}");
                    }
                }
            }
        }
    }

    public function testARequestNamesTheBoxUntilOneOfItsPuzzlesIsKeptSecret(): void
    {
        $buyer = $this->seedPlayer('Jana', userId: 'test|box-buyer');
        $offer = $this->seedBoxOffer(self::SELLER, [$this->wombat, $this->bilby], 'Bandicoot Days');
        $this->askFor($buyer, [self::SELLER => [$offer]]);
        $url = '/en/sell-swap-requests/' . $this->requestIdOf($buyer, self::SELLER);

        foreach ([$buyer, self::SELLER] as $viewer) {
            $item = $this->requestItem($viewer, $url);
            self::assertStringContainsString('Bandicoot Days', $item);
            self::assertStringContainsString('2 puzzles', $item);
        }

        self::assertStringContainsString('Answer for each offer.', $this->browser->getCrawler()->text());

        EventCollectionSeeding::keepSecret($this->database(), $this->bilby);
        $this->database()->executeStatement(
            "INSERT INTO competition_round_puzzle (id, round_id, puzzle_id, hide_until_round_starts, reveal_mode, hides_everywhere) VALUES (:id, :round, :puzzle, true, 'manual', true)",
            ['id' => Uuid::uuid7()->toString(), 'round' => CompetitionRoundFixture::ROUND_WJPC_FINAL, 'puzzle' => $this->bilby],
        );

        $toBuyer = $this->requestItem($buyer, $url);
        self::assertStringContainsString('Secret puzzle', $toBuyer);
        self::assertStringNotContainsString('Bandicoot', $toBuyer);
        self::assertStringNotContainsString('1000', $toBuyer);

        $toSeller = $this->requestItem(self::SELLER, $url);
        self::assertStringContainsString('Bandicoot Days', $toSeller);
        self::assertStringNotContainsString('puzzles', $toSeller, 'One is shown: a number would tell of the other one.');

        // The first message of the chat is for the buyer
        $request = $this->requestIdOf($buyer, self::SELLER);
        $this->answerRequest($request, self::SELLER, [$this->itemIdFor($request, $offer) => 'yes']);
        $message = $this->database()->fetchOne('SELECT message.content FROM chat_message message JOIN conversation ON conversation.id = message.conversation_id WHERE conversation.recipient_id = :buyer', ['buyer' => $buyer]);
        self::assertIsString($message);
        self::assertStringContainsString('Secret puzzle', $message);
        self::assertStringNotContainsString('Bandicoot', $message);
    }

    private function requestItem(string $viewer, string $url): string
    {
        $this->as($viewer);

        return $this->browser->request('GET', $url)->filter('[data-testid="listing-request-item"]')->text();
    }

    /**
     * The source of both pages with the box offered, without what differs between any two offers
     *
     * @param non-empty-list<string> $puzzles
     * @return array<string, string>
     */
    private function pagesWith(array $puzzles, null|string $hidden = null): array
    {
        $offer = $this->seedBoxOffer(self::SELLER, $puzzles, 'Bandicoot Days');
        $pages = ['said of the hidden one' => ''];

        foreach (['a guest' => null, 'a buyer' => self::BUYER, 'the seller' => self::SELLER] as $who => $viewer) {
            $this->as($viewer);

            foreach (['marketplace' => ['/en/marketplace?search=wombat', '.offer-card'], 'list' => ['/en/sell-swap-list/' . self::SELLER, '[id^="library-sell-swap-"]']] as $page => [$url, $rows]) {
                $crawler = $this->browser->request('GET', $url);
                self::assertResponseIsSuccessful();
                // All of the page, its filters too (its pieces, not the same four digits in a random id)
                $page = "{$who}, {$page}";
                $content = (string) $this->browser->getResponse()->getContent();
                $pages['said of the hidden one'] .= preg_match('/Numbat Lighthouse|Potoroo|numbat\.jpg|\b7753\b(?!-(?:[0-9a-f]{4}-){0,2}[0-9a-f]{12})/', $content) === 1 ? "{$page}; " : '';
                // The seller's actions go by the first puzzle's id
                $pages['said of the hidden one'] .= $hidden !== null && $viewer !== self::SELLER && str_contains($content, $hidden) ? "{$page}, its id; " : '';
                $cards = $crawler->filter($rows)->reduce(static fn (Crawler $card): bool => str_contains($card->text(), 'Bandicoot Days'));
                $source = implode('', $cards->each(static fn (Crawler $card): string => $card->outerHtml()));
                // Ids: the first puzzle's stands in the seller's own forms
                $pages[$page] = (string) preg_replace('/[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}/', 'ID', $source);
            }
        }

        $this->database()->executeStatement('DELETE FROM sell_swap_list_item WHERE id = :id', ['id' => $offer]);

        return $pages;
    }

    private function as(null|string $viewer): void
    {
        $this->browser->restart();

        if ($viewer !== null) {
            TestingLogin::asPlayer($this->browser, $viewer);
        }
    }

    private function assertPageLoadsAgain(): void
    {
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('<turbo-stream action="refresh"', (string) $this->browser->getResponse()->getContent());
    }

    private function flash(string $type = 'success'): string
    {
        $session = $this->browser->getRequest()->getSession();
        self::assertInstanceOf(FlashBagAwareSessionInterface::class, $session);
        $message = $session->getFlashBag()->peek($type)[0] ?? null;
        self::assertIsString($message);

        return $message;
    }

    private function own(string $puzzleId, int $copies): void
    {
        $this->database()->insert('collection_item', ['id' => Uuid::uuid7()->toString(), 'player_id' => self::SELLER, 'puzzle_id' => $puzzleId, 'copies' => $copies, 'added_at' => '2026-01-01 12:00:00']);
    }

    /**
     * @return array<string, int>
     */
    private function copies(): array
    {
        /** @var array<string, int> $copies */
        $copies = $this->database()->fetchAllKeyValue('SELECT puzzle_id, copies FROM collection_item WHERE player_id = :id AND puzzle_id IN (:wombat, :bilby)', ['id' => self::SELLER, 'wombat' => $this->wombat, 'bilby' => $this->bilby]);

        return $copies;
    }

    private function offers(string $id): int
    {
        $count = $this->database()->fetchOne('SELECT count(*) FROM sell_swap_list_item WHERE id = :id', ['id' => $id]);
        self::assertIsInt($count);

        return $count;
    }

    private static function farAhead(): DateTimeImmutable
    {
        return new DateTimeImmutable('2099-01-01 00:00:00');
    }

    private function database(): Connection
    {
        return self::getContainer()->get(Connection::class);
    }
}
