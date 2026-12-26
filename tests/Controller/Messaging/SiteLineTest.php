<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller\Messaging;

use Doctrine\DBAL\Connection;
use SpeedPuzzling\Web\Entity\Player;
use SpeedPuzzling\Web\Repository\PlayerRepository;
use SpeedPuzzling\Web\Repository\SellSwapListItemRepository;
use SpeedPuzzling\Web\Services\SystemMessageSender;
use SpeedPuzzling\Web\Tests\DataFixtures\ConversationFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\SellSwapListItemFixture;
use SpeedPuzzling\Web\Tests\TestClock;
use SpeedPuzzling\Web\Tests\TestDouble\NullMercureHub;
use SpeedPuzzling\Web\Tests\TestingLogin;
use SpeedPuzzling\Web\Value\SystemMessageType;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * What the site itself says in a conversation (messaging/_system_message_bubble.html.twig): a card with the puzzle it is about,
 * the same one live and on the page.
 */
final class SiteLineTest extends WebTestCase
{
    private const string PAGE = '/messages/' . ConversationFixture::CONVERSATION_MARKETPLACE;

    public function testTheLiveCardIsTheOneOfThePageInTheReadersLanguage(): void
    {
        $browser = self::createClient();
        $players = self::getContainer()->get(PlayerRepository::class);
        $buyer = $players->get(PlayerFixture::PLAYER_WITH_FAVORITES);
        $seller = $players->get(PlayerFixture::PLAYER_WITH_STRIPE);
        $buyer->changeLocale('de');
        $seller->changeLocale('cs');

        $this->reserveFor($buyer);

        $translator = self::getContainer()->get(TranslatorInterface::class);
        self::assertSame('en', $translator->getLocale(), 'the request goes on in its own language');

        $live = ['de' => $this->liveCard($buyer), 'cs' => $this->liveCard($seller)];
        $words = ['de' => 'messaging.system.listing_reserved_for_you', 'cs' => 'messaging.system.listing_reserved_for_this_puzzler'];

        foreach (['de' => $buyer, 'cs' => $seller] as $locale => $reader) {
            self::assertStringContainsString($translator->trans($words[$locale], locale: $locale), $live[$locale]);

            $page = $this->siteLine($browser, $reader, $locale)->filter('.chat-site-card');
            self::assertSame($live[$locale], $page->outerHtml(), $locale);
            // The Czech puzzle page is the one without a language in its address
            self::assertSame(($locale === 'cs' ? '' : '/' . $locale) . '/puzzle/' . PuzzleFixture::PUZZLE_500_01, $page->filter('a.stretched-link')->attr('href'));
        }
    }

    public function testTheListingsPriceStandsBehindTheNameAndPiecesWithoutOne(): void
    {
        $browser = self::createClient();
        $item = self::getContainer()->get(SellSwapListItemRepository::class)->get(SellSwapListItemFixture::SELLSWAP_01);
        $this->reserveFor(self::getContainer()->get(PlayerRepository::class)->get(PlayerFixture::PLAYER_WITH_FAVORITES));
        $card = $this->siteLine($browser, $item->player, 'en')->filter('.chat-site-card');

        self::assertCount(1, $card->filter('.puzzle-row-picture'));
        self::assertStringContainsString($item->puzzle->name . ' · £' . $item->price, $card->text());
        self::assertStringNotContainsString('pieces', $card->text());

        // Sold: the listing is gone
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_WITH_FAVORITES);
        $sold = $browser->request('GET', '/en/messages/' . ConversationFixture::CONVERSATION_MARKETPLACE_COMPLETED)->filter('.chat-site-card');
        self::assertCount(1, $sold);
        self::assertMatchesRegularExpression('~ · \d+.pieces~u', $sold->text());
        self::assertCount(2, $sold->filter('.btn-hit-row a.btn'), 'add to a collection, rate');
    }

    public function testASecretPuzzleIsOnlyTheSentence(): void
    {
        $browser = self::createClient();
        $buyer = self::getContainer()->get(PlayerRepository::class)->get(PlayerFixture::PLAYER_WITH_FAVORITES);
        self::getContainer()->get(Connection::class)->executeStatement(
            "UPDATE puzzle SET hide_image_until = " . TestClock::SQL_NOW . " + INTERVAL '3 days' WHERE id = :id",
            ['id' => PuzzleFixture::PUZZLE_500_01],
        );
        $this->reserveFor($buyer);

        $lines = ['live' => $this->live($buyer), 'page' => $this->siteLine($browser, $buyer, 'en')->outerHtml()];

        foreach ($lines as $where => $html) {
            $line = new Crawler($html);
            self::assertStringNotContainsString(PuzzleFixture::PUZZLE_500_01, $html, $where);
            self::assertCount(0, $line->filter('img, a, .chat-site-card'), $where);
            self::assertStringContainsString('reserved for you', $line->filter('.chat-system')->text(), $where);
        }

        // Who bought it adds it while only the picture is a secret; with the whole puzzle hidden that would answer 404
        foreach (['hide_image_until' => ['Add to Collection', 'Rate transaction'], 'hide_until' => ['Rate transaction']] as $secret => $buttons) {
            self::getContainer()->get(Connection::class)->executeStatement(
                "UPDATE puzzle SET {$secret} = " . TestClock::SQL_NOW . " + INTERVAL '3 days' WHERE id = :id",
                ['id' => PuzzleFixture::PUZZLE_500_01],
            );
            $sold = $browser->request('GET', '/en/messages/' . ConversationFixture::CONVERSATION_MARKETPLACE_COMPLETED);
            self::assertCount(0, $sold->filter('.chat-site-card'), $secret);
            self::assertSame($buttons, $sold->filter('.chat-system + .btn-hit-row a.btn')->each(static fn (Crawler $button): string => trim($button->text())), $secret);
        }
    }

    private function reserveFor(Player $buyer): void
    {
        self::getContainer()->get(SystemMessageSender::class)->sendToAllConversations(
            self::getContainer()->get(SellSwapListItemRepository::class)->get(SellSwapListItemFixture::SELLSWAP_01),
            SystemMessageType::ListingReserved,
            $buyer->id,
        );
    }

    private function siteLine(KernelBrowser $browser, Player $reader, string $locale): Crawler
    {
        TestingLogin::asPlayer($browser, $reader->id->toString());
        $page = $browser->request('GET', '/' . $locale . self::PAGE);
        self::assertResponseIsSuccessful();

        return $page->filter('#messages-container .chat-row[data-sender=""]')->last();
    }

    private function liveCard(Player $reader): string
    {
        return new Crawler($this->live($reader))->filter('.chat-site-card')->outerHtml();
    }

    /** The row inside the stream's template */
    private function live(Player $reader): string
    {
        $hub = self::getContainer()->get(NullMercureHub::class); // @phpstan-ignore symfonyContainer.serviceNotFound
        assert($hub instanceof NullMercureHub);

        foreach ($hub->getPublishedUpdates() as $update) {
            if ($update->getTopics() === ['/messages/' . ConversationFixture::CONVERSATION_MARKETPLACE . '/user/' . $reader->id->toString()]) {
                self::assertSame(1, preg_match('~<template>(.+)</template>~s', $update->getData(), $row));

                return $row[1];
            }
        }

        self::fail('Nothing was sent to the reader');
    }
}
