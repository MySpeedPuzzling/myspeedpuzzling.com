<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller;

use Doctrine\ORM\EntityManagerInterface;
use SpeedPuzzling\Web\Repository\PlayerRepository;
use SpeedPuzzling\Web\Tests\DataFixtures\ConversationFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\FeatureRequestFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleSolvingTimeFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\SellSwapListItemFixture;
use SpeedPuzzling\Web\Tests\TestingLogin;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * Where short words are written the field keeps them on the device until they are sent - each place under its own name,
 * for the player who is signed in (assets/kept_words.js, KeptWordsScriptTest).
 */
final class KeptWordsTest extends WebTestCase
{
    public function testCommentsAndMessagesKeepTheirWords(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_WITH_STRIPE);

        $places = [
            '/en/result/' . PuzzleSolvingTimeFixture::TIME_18 => 'result-' . PuzzleSolvingTimeFixture::TIME_18,
            '/en/messages/' . ConversationFixture::CONVERSATION_MARKETPLACE => 'chat-' . ConversationFixture::CONVERSATION_MARKETPLACE,
            '/en/feature-requests/' . FeatureRequestFixture::FEATURE_REQUEST_POPULAR => 'request-' . FeatureRequestFixture::FEATURE_REQUEST_POPULAR,
        ];

        foreach ($places as $address => $place) {
            $field = $browser->request('GET', $address)->filter('textarea[data-controller="kept-words"]');

            self::assertCount(1, $field, $address);
            self::assertSame($place, $field->attr('data-kept-words-place-value'));
            self::assertSame(PlayerFixture::PLAYER_WITH_STRIPE, $field->attr('data-kept-words-player-value'));
            self::assertNotNull($field->attr('maxlength'), $address . ': the field stays what it was');
        }
    }

    /**
     * The first message to somebody, in the window of a profile and of a listing and on the page of both: one place for
     * the person, one for the person with the listing. A message the server refuses comes back in the field.
     */
    public function testTheFirstMessageKeepsItsWords(): void
    {
        $browser = self::createClient();
        $browser->disableReboot();
        $window = ['HTTP_TURBO_FRAME' => 'modal-frame'];
        $toAPlayer = '/en/messages/new/' . PlayerFixture::PLAYER_ADMIN;

        $places = [
            [PlayerFixture::PLAYER_WITH_STRIPE, $toAPlayer, 'first-' . PlayerFixture::PLAYER_ADMIN],
            [
                PlayerFixture::PLAYER_ADMIN,
                '/en/messages/new/offer/' . SellSwapListItemFixture::SELLSWAP_02,
                'first-' . PlayerFixture::PLAYER_WITH_STRIPE . '-' . SellSwapListItemFixture::SELLSWAP_02,
            ],
        ];

        foreach ($places as [$writer, $address, $place]) {
            TestingLogin::asPlayer($browser, $writer);

            foreach (['the page' => [], 'the window' => $window] as $where => $server) {
                $field = $browser->request('GET', $address, server: $server)->filter('textarea[data-controller="kept-words"]');

                self::assertCount(1, $field, $address . ', ' . $where);
                self::assertSame($place, $field->attr('data-kept-words-place-value'));
                self::assertSame($writer, $field->attr('data-kept-words-player-value'));
                self::assertSame('', $field->text());
            }
        }

        // Not taken: they switched messages off in the meantime
        self::getContainer()->get(PlayerRepository::class)->get(PlayerFixture::PLAYER_ADMIN)->changeAllowDirectMessages(false);
        self::getContainer()->get(EntityManagerInterface::class)->flush();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_WITH_STRIPE);

        foreach (['the page' => [], 'the window' => $window] as $where => $server) {
            $crawler = $browser->request('POST', $toAPlayer, ['message' => 'Shall we <b>puzzle</b>?'], server: $server);
            self::assertSame('Shall we <b>puzzle</b>?', $crawler->filter('textarea')->text(), $where);
        }
    }

    /**
     * A listing's note is kept while the listing is new, in the window and on the page. Never on the edit form: words over
     * the saved ones would look saved.
     */
    public function testOnlyANewListingKeepsItsNote(): void
    {
        $browser = self::createClient();
        $browser->disableReboot();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_WITH_STRIPE);

        foreach (['the page' => [], 'the window' => ['HTTP_TURBO_FRAME' => 'modal-frame']] as $where => $server) {
            $crawler = $browser->request('GET', '/en/sell-swap/' . PuzzleFixture::PUZZLE_2000 . '/add', server: $server);
            $note = $crawler->filter('textarea[name="add_to_sell_swap_list_form[comment]"]');

            self::assertCount(1, $note, $where);
            self::assertSame('new-listing-' . PuzzleFixture::PUZZLE_2000, $note->attr('data-kept-words-place-value'));
            self::assertSame(PlayerFixture::PLAYER_WITH_STRIPE, $note->attr('data-kept-words-player-value'));
            self::assertSame('500', $note->attr('maxlength'), 'The field stays what it was');
            self::assertCount(1, $crawler->filter('form [data-controller~="kept-words"]'), $where);

            // With a saved note and without one
            foreach ([SellSwapListItemFixture::SELLSWAP_01, SellSwapListItemFixture::SELLSWAP_02] as $listing) {
                $crawler = $browser->request('GET', '/en/edit-sell-swap-item/' . $listing, server: $server);

                self::assertCount(1, $crawler->filter('textarea[name="add_to_sell_swap_list_form[comment]"]'), $where);
                self::assertCount(0, $crawler->filter('form [data-controller~="kept-words"]'), $where . ': words over a saved listing');
            }
        }
    }
}
