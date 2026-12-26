<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\MessageHandler;

use Doctrine\DBAL\Connection;
use SpeedPuzzling\Web\Exceptions\SellSwapListItemNotFound;
use SpeedPuzzling\Web\Message\DeletePlayer;
use SpeedPuzzling\Web\Message\EditSellSwapListSettings;
use SpeedPuzzling\Web\Message\MarkPuzzleAsSoldOrSwapped;
use SpeedPuzzling\Web\Query\GetExportableSoldSwapped;
use SpeedPuzzling\Web\Query\GetMessages;
use SpeedPuzzling\Web\Query\GetSellSwapListItems;
use SpeedPuzzling\Web\Repository\SellSwapListItemRepository;
use SpeedPuzzling\Web\Repository\SoldSwappedItemRepository;
use SpeedPuzzling\Web\Results\Export\ExportableSoldSwappedItem;
use SpeedPuzzling\Web\Tests\DataFixtures\ConversationFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\SellSwapListItemFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\SoldSwappedItemFixture;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Messenger\MessageBusInterface;

final class MarkPuzzleAsSoldOrSwappedHandlerTest extends KernelTestCase
{
    private MessageBusInterface $messageBus;
    private SoldSwappedItemRepository $soldSwappedItemRepository;
    private GetSellSwapListItems $getSellSwapListItems;
    private GetMessages $getMessages;

    protected function setUp(): void
    {
        self::bootKernel();
        $container = self::getContainer();
        $this->messageBus = $container->get(MessageBusInterface::class);
        $this->soldSwappedItemRepository = $container->get(SoldSwappedItemRepository::class);
        $this->getSellSwapListItems = $container->get(GetSellSwapListItems::class);
        $this->getMessages = $container->get(GetMessages::class);
    }

    public function testMarkingAsSoldCreatesHistoryAndDeletesListing(): void
    {
        // SELLSWAP_02 belongs to PLAYER_WITH_STRIPE, puzzle 500_02
        $listing = self::getContainer()->get(SellSwapListItemRepository::class)->get(SellSwapListItemFixture::SELLSWAP_02);
        $listedAt = $listing->addedAt;
        $condition = $listing->condition;
        $price = $listing->price;
        $countBefore = $this->getSellSwapListItems->countByPlayerId(PlayerFixture::PLAYER_WITH_STRIPE);

        $this->messageBus->dispatch(
            new MarkPuzzleAsSoldOrSwapped(
                sellSwapListItemId: SellSwapListItemFixture::SELLSWAP_02,
                playerId: PlayerFixture::PLAYER_WITH_STRIPE,
                buyerInput: null,
            ),
        );

        // Listing should be deleted
        $countAfter = $this->getSellSwapListItems->countByPlayerId(PlayerFixture::PLAYER_WITH_STRIPE);
        self::assertSame($countBefore - 1, $countAfter);

        // History record should exist
        $soldItems = $this->soldSwappedItemRepository->findByPlayerId(PlayerFixture::PLAYER_WITH_STRIPE);
        self::assertNotEmpty($soldItems);

        $lastSold = $soldItems[0];
        self::assertSame(PuzzleFixture::PUZZLE_500_02, $lastSold->puzzle->id->toString());
        self::assertNull($lastSold->buyerPlayer);
        self::assertNull($lastSold->buyerName);

        // The listing's facts live on in the sale (AI-92): when it was listed, its condition, its price at the moment
        self::assertEquals($listedAt, $lastSold->listedAt);
        self::assertSame($condition, $lastSold->condition);
        self::assertSame($price, $lastSold->price);
        self::assertNull($price);
        self::assertNull($lastSold->currency, 'no price, no currency');
    }

    public function testASaleKeepsTheCurrencyItWasMadeInWhateverTheSellerDoesLater(): void
    {
        $seller = PlayerFixture::PLAYER_WITH_STRIPE;
        $database = self::getContainer()->get(Connection::class);
        $this->messageBus->dispatch(new MarkPuzzleAsSoldOrSwapped(sellSwapListItemId: SellSwapListItemFixture::SELLSWAP_01, playerId: $seller, buyerInput: null));
        $saleId = $this->soldSwappedItemRepository->findByPlayerId($seller)[0]->id->toString();
        $sale = static fn (): array => $database->fetchAssociative('SELECT price::int AS price, currency, seller_id FROM sold_swapped_item WHERE id = :id', ['id' => $saleId]) ?: [];

        self::assertSame(['price' => 25, 'currency' => 'GBP', 'seller_id' => $seller], $sale());

        $this->messageBus->dispatch(new EditSellSwapListSettings($seller, null, 'EUR', null, null, null));
        self::assertSame(['price' => 25, 'currency' => 'GBP', 'seller_id' => $seller], $sale(), 'the list is in euro now');

        $export = self::getContainer()->get(GetExportableSoldSwapped::class)->byPlayerId($seller);
        $currencies = array_column(array_map(static fn (ExportableSoldSwappedItem $item): array => $item->toColumns(), $export), 'currency', 'sold_swapped_item_id');
        self::assertSame('GBP', $currencies[$saleId], 'the export says the one of the sale');
        self::assertNull($currencies[SoldSwappedItemFixture::SOLD_RECENT], 'a sale without one is never guessed');

        $this->messageBus->dispatch(new DeletePlayer($seller));
        self::assertSame(['price' => 25, 'currency' => 'GBP', 'seller_id' => null], $sale(), 'the account is gone, the sale stays');
    }

    public function testMarkingAsSoldWithRegisteredBuyerByCode(): void
    {
        $this->messageBus->dispatch(
            new MarkPuzzleAsSoldOrSwapped(
                sellSwapListItemId: SellSwapListItemFixture::SELLSWAP_06,
                playerId: PlayerFixture::PLAYER_WITH_STRIPE,
                buyerInput: '#admin',
            ),
        );

        $soldItems = $this->soldSwappedItemRepository->findByPlayerId(PlayerFixture::PLAYER_WITH_STRIPE);
        $lastSold = $soldItems[0];

        self::assertNotNull($lastSold->buyerPlayer);
        self::assertSame(PlayerFixture::PLAYER_ADMIN, $lastSold->buyerPlayer->id->toString());
        self::assertNull($lastSold->buyerName);
    }

    public function testMarkingAsSoldWithFreeTextBuyerName(): void
    {
        $this->messageBus->dispatch(
            new MarkPuzzleAsSoldOrSwapped(
                sellSwapListItemId: SellSwapListItemFixture::SELLSWAP_07,
                playerId: PlayerFixture::PLAYER_WITH_STRIPE,
                buyerInput: 'Jan Novak',
            ),
        );

        $soldItems = $this->soldSwappedItemRepository->findByPlayerId(PlayerFixture::PLAYER_WITH_STRIPE);
        $lastSold = $soldItems[0];

        self::assertNull($lastSold->buyerPlayer);
        self::assertSame('Jan Novak', $lastSold->buyerName);
    }

    public function testMarkingAsSoldWithInvalidPlayerCodeFallsBackToFreeText(): void
    {
        $this->messageBus->dispatch(
            new MarkPuzzleAsSoldOrSwapped(
                sellSwapListItemId: SellSwapListItemFixture::SELLSWAP_05,
                playerId: PlayerFixture::PLAYER_WITH_STRIPE,
                buyerInput: '#nonexistent',
            ),
        );

        $soldItems = $this->soldSwappedItemRepository->findByPlayerId(PlayerFixture::PLAYER_WITH_STRIPE);
        $lastSold = $soldItems[0];

        self::assertNull($lastSold->buyerPlayer);
        self::assertSame('nonexistent', $lastSold->buyerName);
    }

    public function testSystemMessageCreatedInConversationAfterSale(): void
    {
        // SELLSWAP_01 has a marketplace conversation (CONVERSATION_MARKETPLACE)
        $this->messageBus->dispatch(
            new MarkPuzzleAsSoldOrSwapped(
                sellSwapListItemId: SellSwapListItemFixture::SELLSWAP_01,
                playerId: PlayerFixture::PLAYER_WITH_STRIPE,
                buyerInput: null,
            ),
        );

        $messages = $this->getMessages->forConversation(
            ConversationFixture::CONVERSATION_MARKETPLACE,
            PlayerFixture::PLAYER_WITH_FAVORITES,
        )->messages;

        $systemMessages = array_filter($messages, static fn ($m) => $m->isSystemMessage);
        self::assertNotEmpty($systemMessages);
    }

    public function testNonOwnerCannotMarkAsSold(): void
    {
        $this->expectException(SellSwapListItemNotFound::class);

        $this->messageBus->dispatch(
            new MarkPuzzleAsSoldOrSwapped(
                sellSwapListItemId: SellSwapListItemFixture::SELLSWAP_03,
                playerId: PlayerFixture::PLAYER_ADMIN,
                buyerInput: null,
            ),
        );
    }
}
