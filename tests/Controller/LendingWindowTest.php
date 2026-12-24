<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller;

use PHPUnit\Framework\Attributes\TestWith;
use SpeedPuzzling\Web\Tests\DataFixtures\LentPuzzleFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleFixture;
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

    public function testTheWindowKnowsWhoAsked(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_WITH_STRIPE);

        $crawler = $browser->request('GET', '/en/lend/' . PuzzleFixture::PUZZLE_500_02 . '?borrower=player1', server: self::WINDOW);

        self::assertSame('#player1', $crawler->filter('input[name="lend_puzzle_form[borrowerCode]"]')->attr('value'));
    }
}
