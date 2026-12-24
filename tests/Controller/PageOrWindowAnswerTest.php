<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller;

use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\DataProvider;
use SpeedPuzzling\Web\Tests\DataFixtures\CollectionFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\ConversationFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\LentPuzzleFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\SellSwapListItemFixture;
use SpeedPuzzling\Web\Tests\TestingLogin;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * Forms that are a window over a page and a page of their own. Turbo asks for a stream on both; only the window may get
 * one - the page answered with a stream stays on its filled-in form, as if nothing was saved (.claude/rules/frontend.md).
 */
final class PageOrWindowAnswerTest extends WebTestCase
{
    /** What Turbo asks for on every form it sends */
    private const array TURBO = ['HTTP_ACCEPT' => 'text/vnd.turbo-stream.html, text/html, application/xhtml+xml'];
    private const array WINDOW = ['HTTP_TURBO_FRAME' => 'modal-frame'];

    /**
     * @return iterable<string, array{string, string, array<string, string>, string, non-empty-string}> address, form, fields, what is saved, where the page goes on
     */
    public static function forms(): iterable
    {
        yield 'lend' => [
            '/en/lend/' . PuzzleFixture::PUZZLE_500_02,
            'lend_puzzle_form',
            ['lend_puzzle_form[borrowerCode]' => '#player1'],
            'SELECT count(*) FROM lent_puzzle',
            '/en/puzzle/' . PuzzleFixture::PUZZLE_500_02,
        ];
        yield 'borrow' => [
            '/en/borrow/' . PuzzleFixture::PUZZLE_9000,
            'borrow_puzzle_form',
            ['borrow_puzzle_form[ownerCode]' => '#player1'],
            'SELECT count(*) FROM lent_puzzle',
            '/en/puzzle/' . PuzzleFixture::PUZZLE_9000,
        ];
        yield 'pass on' => [
            '/en/pass-puzzle/' . LentPuzzleFixture::LENT_02,
            'pass_lent_puzzle_form',
            ['pass_lent_puzzle_form[newHolderCode]' => '#admin'],
            'SELECT count(*) FROM lent_puzzle_transfer',
            '/en/puzzle/',
        ];
        yield 'add to a collection' => [
            '/en/collections/' . PuzzleFixture::PUZZLE_9000 . '/add',
            'collection_puzzle_action_form',
            ['collection_puzzle_action_form[collection]' => CollectionFixture::COLLECTION_PUBLIC],
            'SELECT count(*) FROM collection_item',
            '/en/puzzle/' . PuzzleFixture::PUZZLE_9000,
        ];
        yield 'move to another collection' => [
            '/en/collections/' . PuzzleFixture::PUZZLE_1000_04 . '/move?sourceCollectionId=' . CollectionFixture::COLLECTION_STRIPE_TREFL,
            'collection_puzzle_action_form',
            ['collection_puzzle_action_form[collection]' => CollectionFixture::COLLECTION_PUBLIC],
            "SELECT count(*) FROM collection_item WHERE collection_id = '" . CollectionFixture::COLLECTION_PUBLIC . "'",
            '/en/puzzle/' . PuzzleFixture::PUZZLE_1000_04,
        ];
        yield 'suggest a change' => [
            '/en/puzzle/' . PuzzleFixture::PUZZLE_1000_03 . '/suggest-change',
            'propose_puzzle_changes_form',
            ['propose_puzzle_changes_form[names][name]' => 'Another name'],
            'SELECT count(*) FROM puzzle_change_request',
            '/en/puzzle/' . PuzzleFixture::PUZZLE_1000_03,
        ];
        yield 'report a duplicate' => [
            '/en/puzzle/' . PuzzleFixture::PUZZLE_1000_04 . '/suggest-change?tab=report',
            'report_duplicate_puzzle_form',
            ['report_duplicate_puzzle_form[duplicatePuzzleUrl]' => PuzzleFixture::PUZZLE_1000_05],
            'SELECT count(*) FROM puzzle_merge_request',
            '/en/puzzle/' . PuzzleFixture::PUZZLE_1000_04,
        ];
        yield 'reserve an offer' => [
            '/en/sell-swap/' . SellSwapListItemFixture::SELLSWAP_02 . '/reserve',
            'mark_as_reserved_form',
            ['mark_as_reserved_form[reservedForInput]' => '#admin'],
            'SELECT count(*) FROM sell_swap_list_item WHERE reserved = true',
            '/en/sell-swap-list/' . PlayerFixture::PLAYER_WITH_STRIPE,
        ];
        yield 'write to a player' => [
            '/en/messages/new/' . PlayerFixture::PLAYER_ADMIN,
            '',
            ['message' => 'Hello, may I ask something?'],
            'SELECT count(*) FROM conversation',
            '/en/messages/',
        ];
        yield 'write about an offer' => [
            '/en/messages/new/offer/' . SellSwapListItemFixture::SELLSWAP_02,
            '',
            ['message' => 'Hello, is it still for sale?'],
            'SELECT count(*) FROM conversation',
            '/en/messages/',
        ];
    }

    /**
     * @param array<string, string> $fields
     * @param non-empty-string $goesOnTo
     */
    #[DataProvider('forms')]
    public function testThePageGoesOnAndTheWindowStaysWhereItIs(string $url, string $form, array $fields, string $saved, string $goesOnTo): void
    {
        $browser = self::createClient();
        // The page and the window save the same thing: the first of them is undone in between
        $browser->disableReboot();
        TestingLogin::asPlayer($browser, str_contains($url, '/offer/') ? PlayerFixture::PLAYER_ADMIN : PlayerFixture::PLAYER_WITH_STRIPE);
        $connection = self::getContainer()->get(Connection::class);
        $before = $connection->fetchOne($saved);
        self::assertIsInt($before);

        $connection->beginTransaction();
        $this->send($browser, $url, $form, $fields, self::WINDOW);
        self::assertResponseStatusCodeSame(200, 'the window');
        self::assertResponseHeaderSame('Content-Type', 'text/vnd.turbo-stream.html; charset=UTF-8');
        self::assertSame($before + 1, $connection->fetchOne($saved), 'the window saves one row');
        $connection->rollBack();

        $this->send($browser, $url, $form, $fields, []);
        self::assertResponseStatusCodeSame(302, 'the page');
        self::assertStringStartsWith($goesOnTo, (string) $browser->getResponse()->headers->get('Location'));
        self::assertSame($before + 1, $connection->fetchOne($saved), 'the page saves one row');

        $browser->followRedirect();
        self::assertResponseIsSuccessful();
        self::assertSelectorExists('.alert, .toast, [data-controller~="toast"]', 'the page it goes on to says that it is done');
    }

    /**
     * "New message" to somebody they already talk to leads to that conversation, from the page and from the window. A
     * message written before their conversation began is still sent.
     */
    public function testANewMessageToSomebodyTheyTalkToLeadsToTheirConversation(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);
        $url = '/en/messages/new/' . PlayerFixture::PLAYER_ADMIN;
        $conversation = '/en/messages/' . ConversationFixture::CONVERSATION_ACCEPTED;
        $count = 'SELECT count(*) FROM chat_message';
        $before = self::getContainer()->get(Connection::class)->fetchOne($count);
        self::assertIsInt($before);

        foreach (['the page' => [], 'the window' => self::WINDOW] as $where => $headers) {
            $browser->request('GET', $url, server: $headers);
            self::assertResponseRedirects($conversation, message: $where);
        }

        // An empty frame: dynamic_modal_controller.js goes on to the conversation's page
        $browser->request('GET', $conversation, server: self::WINDOW);
        self::assertSame('<turbo-frame id="modal-frame"></turbo-frame>', $browser->getResponse()->getContent());

        $browser->request('POST', $url, ['message' => 'One more thing'], server: self::WINDOW + ['HTTP_ACCEPT' => 'text/vnd.turbo-stream.html, text/html']);
        self::assertResponseStatusCodeSame(200);
        self::assertStringContainsString('Sent', (string) $browser->getResponse()->getContent());

        $browser->request('POST', $url, ['message' => 'And another']);
        self::assertResponseRedirects($conversation);
        self::assertSame($before + 2, self::getContainer()->get(Connection::class)->fetchOne($count));
    }

    public function testARefusedPageAnswersAsRefused(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_WITH_STRIPE);

        $this->send($browser, '/en/lend/' . PuzzleFixture::PUZZLE_500_02, 'lend_puzzle_form', ['lend_puzzle_form[borrowerCode]' => ''], []);
        self::assertResponseStatusCodeSame(422);

        $this->send($browser, '/en/messages/new/' . PlayerFixture::PLAYER_ADMIN, '', ['message' => ' '], []);
        self::assertResponseStatusCodeSame(422);
    }

    /**
     * @param array<string, string> $fields
     * @param array<string, string> $headers
     */
    private function send(KernelBrowser $browser, string $url, string $form, array $fields, array $headers): void
    {
        $crawler = $browser->request('GET', $url, server: $headers);
        self::assertResponseIsSuccessful();
        $element = $crawler->filter($form !== '' ? sprintf('form[name="%s"]', $form) : 'form:has(textarea[name="message"])');
        self::assertCount(1, $element);

        $browser->submit($element->form(), $fields, $headers + self::TURBO);
    }
}
