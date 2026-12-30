<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller\SellSwap;

use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\TestWith;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\SellSwapListItemFixture;
use SpeedPuzzling\Web\Tests\TestingLogin;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * What a window about an offer cannot do is said where it can be read. The window swallows a flash, and an answer without a
 * window in it opens as a page of its own over everything
 */
final class RefusedOfferWindowTest extends WebTestCase
{
    private const array WINDOW = ['HTTP_TURBO_FRAME' => 'modal-frame'];
    // As Turbo sends a form
    private const array STREAM = self::WINDOW + ['HTTP_ACCEPT' => 'text/vnd.turbo-stream.html, text/html, application/xhtml+xml'];
    private const string OFFER = SellSwapListItemFixture::SELLSWAP_01;
    private const string OWN_LIST = '/en/sell-swap-list/' . PlayerFixture::PLAYER_WITH_STRIPE;
    private const string GONE = 'This listing is no longer available — it may have already been sold, swapped or removed.';
    private const string PAUSED = "Your selling is paused, so you can't add an offer right now.";
    private const string MEMBERS = 'The sell/swap list is available exclusively to members.';

    /**
     * Sold on the other phone while the window was open: nothing is left to do in it, so it closes and the list comes again
     */
    #[TestWith(['/en/sell-swap/' . self::OFFER . '/mark-sold', 'mark_as_sold_swapped_form'], 'sold')]
    #[TestWith(['/en/sell-swap/' . self::OFFER . '/reserve', 'mark_as_reserved_form'], 'reserved')]
    #[TestWith(['/en/edit-sell-swap-item/' . self::OFFER, 'add_to_sell_swap_list_form'], 'edited')]
    public function testAnOfferThatIsGoneClosesTheWindowAndThePageSaysWhy(string $url, string $formName): void
    {
        $browser = $this->seller();
        $forms = array_map(static fn (array $server): array => [$server, $browser->request('GET', $url, server: $server)->filter("form[name=\"{$formName}\"]")->form()], [self::STREAM, []]);
        self::getContainer()->get(Connection::class)->executeStatement('DELETE FROM sell_swap_list_item WHERE id = ?', [self::OFFER]);

        foreach ($forms as [$server, $form]) {
            $browser->submit($form, [], $server);

            if ($server === []) {
                self::assertResponseRedirects(self::OWN_LIST);
            } else {
                self::assertResponseIsSuccessful();
                $answer = (string) $browser->getResponse()->getContent();
                self::assertStringContainsString('<turbo-stream action="update" target="modal-frame">', $answer, 'the window closes');
                self::assertStringContainsString('<turbo-stream action="refresh" scroll="preserve">', $answer, 'the page comes again');
            }

            self::assertSame([self::GONE], $browser->request('GET', self::OWN_LIST)->filter('main > [data-flash]')->each(static fn ($flash): string => trim($flash->text())));
        }

        $browser->request('GET', $url, server: self::WINDOW);
        self::assertResponseIsSuccessful();
        self::assertResponseHeaderSame('Content-Type', 'text/vnd.turbo-stream.html; charset=UTF-8');
        self::assertStringContainsString('<turbo-stream action="refresh" scroll="preserve">', (string) $browser->getResponse()->getContent(), 'a line of an old list says why, too');
        self::assertSame([self::GONE], $browser->request('GET', self::OWN_LIST)->filter('main > [data-flash]')->each(static fn ($flash): string => trim($flash->text())));

        $browser->request('GET', $url);
        self::assertResponseStatusCodeSame(404, 'opened by its address it is still not there');
    }

    /**
     * What starts with # is meant as a player's code; a name written by hand stays allowed
     */
    #[TestWith(['mark-sold', 'mark_as_sold_swapped_form', 'buyerInput'], 'sold')]
    #[TestWith(['reserve', 'mark_as_reserved_form', 'reservedForInput'], 'reserved')]
    public function testACodeNobodyHasIsRefusedUnderItsField(string $path, string $formName, string $field): void
    {
        $browser = $this->seller();
        $url = '/en/sell-swap/' . self::OFFER . '/' . $path;
        $offer = fn (): mixed => self::getContainer()->get(Connection::class)->fetchAssociative('SELECT * FROM sell_swap_list_item WHERE id = ?', [self::OFFER]);
        $before = $offer();

        foreach ([[], self::STREAM] as $server) {
            $form = $browser->request('GET', $url . '?context=collection-detail&collection_id=__system_collection__', server: $server)->filter("form[name=\"{$formName}\"]")->form();
            $crawler = $browser->submit($form, ["{$formName}[{$field}]" => '#nobody99'], $server);

            self::assertResponseStatusCodeSame(422);
            $sent = $crawler->filter("form[name=\"{$formName}\"]");
            self::assertSame('Player not found. Please check the player code.', $sent->filter('.invalid-feedback')->text());
            self::assertSame('#nobody99', $sent->filter("[name=\"{$formName}[{$field}]\"]")->attr('value'));
            self::assertSame(['collection-detail', '__system_collection__'], $sent->filter('input[name="context"], input[name="collection_id"]')->extract(['value']));
        }

        self::assertSame($before, $offer());

        $browser->submit($browser->request('GET', $url)->filter("form[name=\"{$formName}\"]")->form(), ["{$formName}[{$field}]" => 'Aunt Mary']);
        self::assertResponseRedirects(self::OWN_LIST);
        self::assertNotSame($before, $offer());
    }

    public function testTheChoicesOfASaleStayWhenTheCodeIsRefused(): void
    {
        $browser = $this->seller();
        $crawler = $browser->request('POST', '/en/sell-swap/' . self::OFFER . '/mark-sold', [
            'mark_as_sold_swapped_form' => ['buyerInput' => '#nobody99'],
            'remove_from_collection' => '0',
            'how' => 'swapped',
        ], server: self::STREAM);

        self::assertResponseStatusCodeSame(422);
        self::assertCount(0, $crawler->filter('input[type="checkbox"][name="remove_from_collection"][checked]'));
        self::assertCount(0, $crawler->filter('input[name="how"][value="sold"][checked]'));
    }

    /**
     * Said before anything is typed, and to who typed already: never a page that says "forbidden"
     */
    public function testWhoMayNotSellHearsItInPlaceOfTheForm(): void
    {
        $browser = $this->seller();
        $url = '/en/sell-swap/' . PuzzleFixture::PUZZLE_1500_02 . '/add';
        $offers = fn (): mixed => self::getContainer()->get(Connection::class)->fetchOne('SELECT COUNT(*) FROM sell_swap_list_item');
        $before = $offers();
        $forms = array_map(static fn (array $server): array => [$server, $browser->request('GET', $url, server: $server)->filter('form[name="add_to_sell_swap_list_form"]')->form()], [[], self::STREAM]);
        self::getContainer()->get(Connection::class)->executeStatement('UPDATE player SET marketplace_banned = true WHERE id = ?', [PlayerFixture::PLAYER_WITH_STRIPE]);

        foreach ($forms as [$server, $form]) {
            $said = $browser->submit($form, ['add_to_sell_swap_list_form[listingType]' => 'swap', 'add_to_sell_swap_list_form[condition]' => '1'], $server)->filter('[data-testid="selling-paused"]');
            self::assertResponseStatusCodeSame(422);
            self::assertSame(self::PAUSED, trim($said->text()));
            self::assertSame('alert', $said->attr('role'));

            $crawler = $browser->request('GET', $url, server: $server);
            self::assertResponseIsSuccessful();
            self::assertSame(self::PAUSED, trim($crawler->filter('[data-testid="selling-paused"]')->text()));
            self::assertCount(0, $crawler->filter('form[name="add_to_sell_swap_list_form"], turbo-frame#modal-frame .modal-footer'));
        }

        self::assertSame($before, $offers());
    }

    /**
     * "To this puzzler" stands in a conversation: back to it, not to the list
     */
    public function testAGoneOfferReservedFromAConversationLeadsBackToIt(): void
    {
        $browser = $this->seller();
        self::getContainer()->get(Connection::class)->executeStatement('DELETE FROM sell_swap_list_item WHERE id = ?', [self::OFFER]);

        $browser->request('POST', '/en/sell-swap/' . self::OFFER . '/reserve', ['reservedForPlayerId' => PlayerFixture::PLAYER_ADMIN, 'context' => 'conversation'], server: ['HTTP_REFERER' => 'http://localhost/en/messages', 'HTTP_ACCEPT' => self::STREAM['HTTP_ACCEPT']]);
        self::assertResponseRedirects('http://localhost/en/messages');
    }

    /**
     * The membership ended while the window was open: said above the form, and what was typed stays with the page it is for
     */
    public function testAnEditedOfferWithoutAMembershipKeepsWhatWasTyped(): void
    {
        $browser = $this->seller();
        $url = '/en/edit-sell-swap-item/' . self::OFFER;
        $offer = fn (): mixed => self::getContainer()->get(Connection::class)->fetchAssociative('SELECT * FROM sell_swap_list_item WHERE id = ?', [self::OFFER]);
        $before = $offer();
        $forms = array_map(static fn (array $server): array => [$server, $browser->request('GET', $url . '?context=collection-detail&collection_id=__system_collection__', server: $server)->filter('form[name="add_to_sell_swap_list_form"]')->form()], [[], self::STREAM]);
        $this->membershipEnds();

        foreach ($forms as [$server, $form]) {
            $crawler = $browser->submit($form, ['add_to_sell_swap_list_form[comment]' => 'Two corners are bent'], $server);
            self::assertResponseStatusCodeSame(422);
            $sent = $crawler->filter('form[name="add_to_sell_swap_list_form"]');
            self::assertStringContainsString(self::MEMBERS, $sent->text());
            self::assertSame('Two corners are bent', $sent->filter('textarea[name="add_to_sell_swap_list_form[comment]"]')->text());

            if ($server !== []) {
                self::assertCount(1, $crawler->filter('turbo-frame#modal-frame form'), 'the window stays');
                self::assertSame(['collection-detail', '__system_collection__'], $sent->filter('input[name="context"], input[name="collection_id"]')->extract(['value']));
            }
        }

        self::assertSame($before, $offer());

        $window = $browser->request('GET', $url, server: self::WINDOW)->filter('#modal-frame');
        self::assertResponseIsSuccessful();
        self::assertCount(1, $window->filter('[data-members-glass="sell_swap"]'), 'opened now, the notice stands in place of the form');
        self::assertCount(0, $window->filter('form, .modal-footer'));

        $browser->request('GET', $url);
        self::assertResponseRedirects(self::OWN_LIST);
    }

    public function testANewOfferWithoutAMembershipShowsTheGlass(): void
    {
        $browser = $this->seller();
        $url = '/en/sell-swap/' . PuzzleFixture::PUZZLE_1500_02 . '/add';
        $offers = fn (): mixed => self::getContainer()->get(Connection::class)->fetchOne('SELECT COUNT(*) FROM sell_swap_list_item');
        $before = $offers();
        $forms = array_map(static fn (array $server): array => [$server, $browser->request('GET', $url, server: $server)->filter('form[name="add_to_sell_swap_list_form"]')->form()], [[], self::STREAM]);
        $this->membershipEnds();

        foreach ($forms as [$server, $form]) {
            $crawler = $browser->submit($form, ['add_to_sell_swap_list_form[listingType]' => 'swap', 'add_to_sell_swap_list_form[condition]' => '1'], $server);
            self::assertResponseStatusCodeSame(422);
            self::assertCount(1, $crawler->filter('[data-members-glass="sell_swap"]'));
        }

        self::assertSame($before, $offers());
    }

    private function seller(): KernelBrowser
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_WITH_STRIPE);

        return $browser;
    }

    private function membershipEnds(): void
    {
        self::getContainer()->get(Connection::class)->executeStatement('DELETE FROM membership WHERE player_id = ?', [PlayerFixture::PLAYER_WITH_STRIPE]);
    }
}
