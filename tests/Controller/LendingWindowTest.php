<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller;

use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\TestWith;
use SpeedPuzzling\Web\Tests\DataFixtures\LentPuzzleFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleFixture;
use SpeedPuzzling\Web\Tests\NativeAppPurchaseCanaryTest;
use SpeedPuzzling\Web\Tests\TestingLogin;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * The window of lending, borrowing and passing on is a Live Component: it shows the form of the controller, so a refused
 * one says why and keeps what was typed and which page it was opened from.
 */
final class LendingWindowTest extends WebTestCase
{
    private const array WINDOW = ['HTTP_TURBO_FRAME' => 'modal-frame'];

    #[TestWith(['/en/lend/' . PuzzleFixture::PUZZLE_500_02, 'lend_puzzle_form[borrowerCode]', 'Write who you lend to: a player code or a name.'], 'lend')]
    #[TestWith(['/en/borrow/' . PuzzleFixture::PUZZLE_500_02, 'borrow_puzzle_form[ownerCode]', 'Write who lends it to you: a player code or a name.'], 'borrow')]
    #[TestWith(['/en/pass-puzzle/' . LentPuzzleFixture::LENT_02, 'pass_lent_puzzle_form[newHolderCode]', 'Write who gets it next: a player code or a name.'], 'pass on')]
    public function testARefusedWindowSaysWhyAndKeepsWhatItKnows(string $url, string $field, string $missing): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_WITH_STRIPE);

        $crawler = $browser->request('GET', $url . '?context=collection-detail&collection_id=__system_collection__', server: self::WINDOW);
        self::assertResponseIsSuccessful();
        self::assertCount(0, $crawler->filter('.invalid-feedback'), 'control: an untouched form is not wrong');

        $crawler = $browser->submit($crawler->filter('#modal-frame form')->form(), [$field => ''], self::WINDOW);
        self::assertResponseStatusCodeSame(422);
        self::assertSame($missing, $crawler->filter('.field .invalid-feedback')->text());

        $crawler = $browser->submit($crawler->filter('#modal-frame form')->form(), [$field => 'A'], self::WINDOW);
        self::assertResponseStatusCodeSame(422);
        self::assertSame($missing, $crawler->filter('.field .invalid-feedback')->text(), 'one letter is no name');
        self::assertSame('A', $crawler->filter(sprintf('input[name="%s"]', $field))->attr('value'));
        self::assertSame('collection-detail', $crawler->filter('input[name="context"]')->attr('value'));
        self::assertSame('__system_collection__', $crawler->filter('input[name="collection_id"]')->attr('value'));
    }

    /**
     * Without a membership: a look through the glass in place of the form, with one way on - and Cancel on the page
     */
    #[TestWith(['/en/lend/' . PuzzleFixture::PUZZLE_500_02, 'lending', 'Lend and borrow'], 'lend')]
    #[TestWith(['/en/borrow/' . PuzzleFixture::PUZZLE_500_02, 'lending', 'Lend and borrow'], 'borrow')]
    #[TestWith(['/en/sell-swap/' . PuzzleFixture::PUZZLE_500_02 . '/add', 'sell_swap', 'Sell and swap'], 'offer')]
    public function testWithoutAMembershipTheGlassStandsInPlaceOfTheForm(string $url, string $feature, string $title): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);
        $glass = "[data-members-glass=\"{$feature}\"]";

        $page = $browser->request('GET', $url)->filter('main .card-body');
        self::assertResponseIsSuccessful();
        self::assertSame($title, $page->filter("{$glass} .members-glass__title")->text());
        self::assertCount(1, $page->filter("{$glass} button[data-bs-target=\"#membersExclusiveModal\"]"));
        self::assertSame('/en/puzzle/' . PuzzleFixture::PUZZLE_500_02, $page->filter('a.btn-quiet')->attr('href'), 'Cancel');
        self::assertCount(0, $page->filter('form'));

        $window = $browser->request('GET', $url, server: self::WINDOW)->filter('#modal-frame .modal-body');
        self::assertResponseIsSuccessful();
        self::assertSame($title, $window->filter("{$glass} .members-glass__title")->text());
        self::assertSame(['/en/membership'], $window->filter('a')->extract(['href']), 'no window over a window');
        self::assertCount(0, $window->filter('form'));
    }

    /**
     * An app that sells nothing offers nothing: the page says what members get, the window has the words alone
     */
    #[TestWith(['/en/borrow/' . PuzzleFixture::PUZZLE_500_02, 'iOS'])]
    #[TestWith(['/en/sell-swap/' . PuzzleFixture::PUZZLE_500_02 . '/add', 'Android'])]
    public function testTheGlassOffersNoPurchaseInAnAppThatSellsNothing(string $url, string $app): void
    {
        $browser = self::createClient(server: ['HTTP_USER_AGENT' => NativeAppPurchaseCanaryTest::APP_USER_AGENTS[$app]]);
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);

        $page = $browser->request('GET', $url)->filter('main .card-body');
        self::assertSame(['What members get'], $page->filter('[data-members-glass] button')->extract(['_text']));
        self::assertCount(0, $page->filter('a[href*="/membership"]'));

        $window = $browser->request('GET', $url, server: self::WINDOW)->filter('#modal-frame .modal-body');
        self::assertCount(1, $window->filter('[data-members-glass] .members-glass__text'));
        self::assertCount(0, $window->filter('a, button'));
    }

    /**
     * Only starting something new needs a membership: who holds a borrowed puzzle passes it on, on the page as in the window
     *
     * @param array<string, string> $server
     */
    #[TestWith([[]], 'page')]
    #[TestWith([self::WINDOW], 'window')]
    public function testPassingOnIsFreeForEverybody(array $server): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);

        $crawler = $browser->request('GET', '/en/pass-puzzle/' . LentPuzzleFixture::LENT_01, server: $server);
        self::assertResponseIsSuccessful();
        self::assertCount(0, $crawler->filter('[data-members-glass]'));

        $browser->submit($crawler->filter('form[name="pass_lent_puzzle_form"]')->form(), ['pass_lent_puzzle_form[newHolderCode]' => 'Jane Doe'], $server);
        self::assertResponseRedirects();
        self::assertSame('Jane Doe', self::getContainer()->get(Connection::class)->fetchOne('SELECT current_holder_name FROM lent_puzzle WHERE id = :id', ['id' => LentPuzzleFixture::LENT_01]));
    }

    public function testTheWindowKnowsWhoAsked(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_WITH_STRIPE);

        $crawler = $browser->request('GET', '/en/lend/' . PuzzleFixture::PUZZLE_500_02 . '?borrower=player1', server: self::WINDOW);

        self::assertSame('#player1', $crawler->filter('input[name="lend_puzzle_form[borrowerCode]"]')->attr('value'));
    }
}
