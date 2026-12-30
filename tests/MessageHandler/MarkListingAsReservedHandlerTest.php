<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\MessageHandler;

use SpeedPuzzling\Web\Entity\SellSwapListItem;
use SpeedPuzzling\Web\Exceptions\SellSwapListItemNotFound;
use SpeedPuzzling\Web\Message\MarkListingAsReserved;
use SpeedPuzzling\Web\Message\RemoveListingReservation;
use SpeedPuzzling\Web\Query\GetMessages;
use SpeedPuzzling\Web\Repository\SellSwapListItemRepository;
use SpeedPuzzling\Web\Tests\DataFixtures\ConversationFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\SellSwapListItemFixture;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Messenger\MessageBusInterface;

final class MarkListingAsReservedHandlerTest extends KernelTestCase
{
    private MessageBusInterface $messageBus;
    private SellSwapListItemRepository $sellSwapListItemRepository;
    private GetMessages $getMessages;

    protected function setUp(): void
    {
        self::bootKernel();
        $container = self::getContainer();
        $this->messageBus = $container->get(MessageBusInterface::class);
        $this->sellSwapListItemRepository = $container->get(SellSwapListItemRepository::class);
        $this->getMessages = $container->get(GetMessages::class);
    }

    public function testMarkingItemAsReservedSucceeds(): void
    {
        // SELLSWAP_01 belongs to PLAYER_WITH_STRIPE and is not reserved
        $this->messageBus->dispatch(
            new MarkListingAsReserved(
                sellSwapListItemId: SellSwapListItemFixture::SELLSWAP_01,
                playerId: PlayerFixture::PLAYER_WITH_STRIPE,
            ),
        );

        $item = $this->sellSwapListItemRepository->get(SellSwapListItemFixture::SELLSWAP_01);
        self::assertTrue($item->reserved);
        self::assertNotNull($item->reservedAt);
        self::assertNull($item->reservedForPlayerId);
    }

    public function testMarkingItemAsReservedWithReservedForPlayerId(): void
    {
        $this->messageBus->dispatch(
            new MarkListingAsReserved(
                sellSwapListItemId: SellSwapListItemFixture::SELLSWAP_02,
                playerId: PlayerFixture::PLAYER_WITH_STRIPE,
                reservedForPlayerId: PlayerFixture::PLAYER_ADMIN,
            ),
        );

        $item = $this->sellSwapListItemRepository->get(SellSwapListItemFixture::SELLSWAP_02);
        self::assertTrue($item->reserved);
        self::assertNotNull($item->reservedAt);
        self::assertNotNull($item->reservedForPlayerId);
        self::assertSame(PlayerFixture::PLAYER_ADMIN, $item->reservedForPlayerId->toString());
    }

    public function testMarkingItemAsReservedWithPlayerCodeInput(): void
    {
        // PLAYER_ADMIN has code 'admin'
        $this->messageBus->dispatch(
            new MarkListingAsReserved(
                sellSwapListItemId: SellSwapListItemFixture::SELLSWAP_06,
                playerId: PlayerFixture::PLAYER_WITH_STRIPE,
                reservedForInput: '#admin',
            ),
        );

        $item = $this->sellSwapListItemRepository->get(SellSwapListItemFixture::SELLSWAP_06);
        self::assertTrue($item->reserved);
        self::assertNotNull($item->reservedForPlayerId);
        self::assertSame(PlayerFixture::PLAYER_ADMIN, $item->reservedForPlayerId->toString());
    }

    public function testMarkingItemAsReservedWithInvalidPlayerCodeInput(): void
    {
        $this->messageBus->dispatch(
            new MarkListingAsReserved(
                sellSwapListItemId: SellSwapListItemFixture::SELLSWAP_07,
                playerId: PlayerFixture::PLAYER_WITH_STRIPE,
                reservedForInput: '#nonexistent',
            ),
        );

        $item = $this->sellSwapListItemRepository->get(SellSwapListItemFixture::SELLSWAP_07);
        self::assertTrue($item->reserved);
        self::assertNull($item->reservedForPlayerId);
    }

    public function testANameWrittenByHandIsKeptUntilTheReservationEndsOrAnotherOneTakesItsPlace(): void
    {
        $reserve = function (null|string $input): SellSwapListItem {
            $this->messageBus->dispatch(new MarkListingAsReserved(
                sellSwapListItemId: SellSwapListItemFixture::SELLSWAP_01,
                playerId: PlayerFixture::PLAYER_WITH_STRIPE,
                reservedForInput: $input,
            ));

            return $this->sellSwapListItemRepository->get(SellSwapListItemFixture::SELLSWAP_01);
        };

        $item = $reserve('  Neighbour from the club ');
        self::assertTrue($item->reserved);
        self::assertNull($item->reservedForPlayerId);
        self::assertSame('Neighbour from the club', $item->reservedForName);

        // A player, a code nobody has and nobody at all: the earlier name does not stay beside them
        foreach (['#admin', '#nonexistent', '   ', null] as $input) {
            $reserve('Neighbour from the club');
            self::assertNull($reserve($input)->reservedForName);
        }

        $reserve('Neighbour from the club');
        $this->messageBus->dispatch(new RemoveListingReservation(SellSwapListItemFixture::SELLSWAP_01, PlayerFixture::PLAYER_WITH_STRIPE));
        self::assertNull($this->sellSwapListItemRepository->get(SellSwapListItemFixture::SELLSWAP_01)->reservedForName);
    }

    public function testSystemMessageCreatedInConversationAfterReservation(): void
    {
        // SELLSWAP_01 belongs to PLAYER_WITH_STRIPE, CONVERSATION_MARKETPLACE links WITH_FAVORITES → WITH_STRIPE
        $this->messageBus->dispatch(
            new MarkListingAsReserved(
                sellSwapListItemId: SellSwapListItemFixture::SELLSWAP_01,
                playerId: PlayerFixture::PLAYER_WITH_STRIPE,
                reservedForPlayerId: PlayerFixture::PLAYER_WITH_FAVORITES,
            ),
        );

        // Check system message exists in the marketplace conversation
        $messages = $this->getMessages->forConversation(
            ConversationFixture::CONVERSATION_MARKETPLACE,
            PlayerFixture::PLAYER_WITH_FAVORITES,
        )->messages;

        $systemMessages = array_filter($messages, static fn ($m) => $m->isSystemMessage);
        self::assertCount(1, $systemMessages);

        // WITH_FAVORITES is the target → should see "reserved for you"
        $systemMessage = array_values($systemMessages)[0];
        self::assertSame('messaging.system.listing_reserved_for_you', $systemMessage->systemTranslationKey);
    }

    public function testNonOwnerCannotMarkAsReserved(): void
    {
        $this->expectException(SellSwapListItemNotFound::class);

        $this->messageBus->dispatch(
            new MarkListingAsReserved(
                sellSwapListItemId: SellSwapListItemFixture::SELLSWAP_01,
                playerId: PlayerFixture::PLAYER_ADMIN,
            ),
        );
    }
}
