<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller\Messaging;

use SpeedPuzzling\Web\Tests\DataFixtures\CompetitionSeriesFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\ConversationFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\MarketplaceEventFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\SellSwapListItemFixture;
use SpeedPuzzling\Web\Tests\TestingLogin;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * "Ask to bring it" opens the contact form, or the conversation they already have, with the request written (docs/features/marketplace/11-events.md) -
 * only for a marketplace event the listing's seller is going to.
 */
final class AskToBringPrefillTest extends WebTestCase
{
    private const string PREFILL = "/^Hi! Could you bring Puzzle 5 to Puzzle Swap Fair \\(.+\\)\\? I'd love to buy it\\.$/u";

    public function testTheMessageIsWrittenForTheBuyer(): void
    {
        $browser = $this->signedIn(PlayerFixture::PLAYER_REGULAR);

        foreach ([[], ['HTTP_TURBO_FRAME' => 'modal-frame']] as $headers) {
            $crawler = $browser->request('GET', $this->url(SellSwapListItemFixture::SELLSWAP_08, MarketplaceEventFixture::COMPETITION_SWAP_FAIR), server: $headers);

            self::assertResponseIsSuccessful();
            self::assertMatchesRegularExpression(self::PREFILL, $crawler->filter('textarea#message')->text());
        }
    }

    public function testNothingIsWrittenUnlessTheSellerGoesToThatMarketplaceEvent(): void
    {
        $browser = $this->signedIn(PlayerFixture::PLAYER_REGULAR);

        $cases = [
            'B does not go to Meetup #1' => CompetitionSeriesFixture::EDITION_OFFLINE_1,
            'online edition B goes to' => CompetitionSeriesFixture::EDITION_EJJ_69,
            'not an id' => 'nonsense',
            'no event' => null,
        ];

        foreach ($cases as $case => $event) {
            $crawler = $browser->request('GET', $this->url(SellSwapListItemFixture::SELLSWAP_08, $event));

            self::assertResponseIsSuccessful();
            self::assertSame('', $crawler->filter('textarea#message')->text(), $case);
        }
    }

    public function testTheConversationTheyAlreadyHaveGetsTheMessageInItsField(): void
    {
        // PLAYER_WITH_FAVORITES already talks to A about SELLSWAP_01 (CONVERSATION_MARKETPLACE)
        $browser = $this->signedIn(PlayerFixture::PLAYER_WITH_FAVORITES);
        $conversation = '/en/messages/' . ConversationFixture::CONVERSATION_MARKETPLACE;

        foreach ([[], ['HTTP_TURBO_FRAME' => 'modal-frame']] as $headers) {
            $browser->request('GET', $this->url(SellSwapListItemFixture::SELLSWAP_01, MarketplaceEventFixture::COMPETITION_SWAP_FAIR), server: $headers);
            self::assertResponseRedirects($conversation . '?event=' . MarketplaceEventFixture::COMPETITION_SWAP_FAIR);
        }

        $written = $this->field($browser, $conversation . '?event=' . MarketplaceEventFixture::COMPETITION_SWAP_FAIR);
        self::assertStringStartsWith('Hi! Could you bring Puzzle 1 to Puzzle Swap Fair (', $written);

        self::assertSame('', $this->field($browser, $conversation), 'without an event');
        self::assertSame('', $this->field($browser, $conversation . '?event=' . CompetitionSeriesFixture::EDITION_EJJ_69), 'an online event');
        self::assertSame('', $this->field($browser, $conversation . '?event[]=x'), 'not a word');

        // Sent: the same address opened again does not write it a second time
        $browser->request('POST', $conversation . '/send', ['message' => $written]);
        self::assertSame('', $this->field($browser, $conversation . '?event=' . MarketplaceEventFixture::COMPETITION_SWAP_FAIR), 'after it was sent');
    }

    private function field(KernelBrowser $browser, string $url): string
    {
        $crawler = $browser->request('GET', $url);
        self::assertResponseIsSuccessful();

        return $crawler->filter('.conversation-composer textarea[name="message"]')->text();
    }

    private function url(string $listItemId, null|string $event): string
    {
        return '/en/messages/new/offer/' . $listItemId . ($event !== null ? '?event=' . $event : '');
    }

    private function signedIn(string $playerId): KernelBrowser
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, $playerId);

        return $browser;
    }
}
