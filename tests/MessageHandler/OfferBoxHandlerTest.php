<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\MessageHandler;

use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Ramsey\Uuid\Uuid;
use Ramsey\Uuid\UuidInterface;
use SpeedPuzzling\Web\Exceptions\PuzzleBoxNotFound;
use SpeedPuzzling\Web\Exceptions\PuzzleIsOfferedInBox;
use SpeedPuzzling\Web\Exceptions\PuzzleIsReserved;
use SpeedPuzzling\Web\Exceptions\SellSwapListItemNotFound;
use SpeedPuzzling\Web\Message\AddPuzzleToSellSwapList;
use SpeedPuzzling\Web\Message\OfferBox;
use SpeedPuzzling\Web\Message\StartConversation;
use SpeedPuzzling\Web\Tests\BoxOfferSeeding;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\ListingRequestSeeding;
use SpeedPuzzling\Web\Value\ListingType;
use SpeedPuzzling\Web\Value\PuzzleCondition;
use Symfony\Bridge\Doctrine\Middleware\Debug\DebugDataHolder;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * A whole box goes on the list as one offer (docs/features/multi-box/README.md "Who writes offers").
 */
final class OfferBoxHandlerTest extends KernelTestCase
{
    use BoxOfferSeeding;
    use ListingRequestSeeding;

    private Connection $database;
    private string $seller;
    private string $first;
    private string $second;
    private string $third;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->database = self::getContainer()->get(Connection::class);
        $this->seller = $this->seedPlayer('Seller');
        $this->first = $this->seedPuzzle(500, 'First');
        $this->second = $this->seedPuzzle(500, 'Second');
        $this->third = $this->seedPuzzle(1000, 'Third');
    }

    public function testThreeKnownPuzzlesOfFourAreAnOfferOfABoxOfFour(): void
    {
        $box = $this->seedBox([$this->second, $this->first, $this->third], 4);

        $offer = $this->offer($box);

        self::assertSame(
            [
                'id' => $offer, 'player_id' => $this->seller, 'puzzle_id' => $this->second, 'puzzle_box_id' => $box, 'box_name' => 'Happy Days',
                'box_puzzles_count' => 4, 'listing_type' => 'sell', 'price' => 40.0, 'condition' => 'like_new', 'comment' => 'Never opened', 'reserved' => false,
            ],
            $this->database->fetchAssociative('SELECT id, player_id, puzzle_id, puzzle_box_id, box_name, box_puzzles_count, listing_type, price, condition, comment, reserved FROM sell_swap_list_item WHERE player_id = :seller', ['seller' => $this->seller]),
        );
        self::assertSame([$this->first => 2, $this->third => 3], $this->othersOf($offer), 'The first puzzle is on the offer and never among the others');
    }

    public function testItReplacesTheOffersOfItsPuzzlesAsIfTheyWereRemoved(): void
    {
        $alone = $this->seedListing($this->seller, $this->first);
        $alsoAlone = $this->seedListing($this->seller, $this->third);
        $elsewhere = $this->seedListing($this->seller, $this->seedPuzzle(500, 'Not in the box'));
        $others = $this->seedListing($this->seedPlayer('Another seller'), $this->first);
        $buyer = $this->seedPlayer('Buyer');
        $this->askFor($buyer, [$this->seller => [$alone]]);
        $asked = $this->itemIdFor($this->requestIdOf($buyer, $this->seller), $alone);
        self::getContainer()->get(MessageBusInterface::class)->dispatch(new StartConversation($buyer, $this->seller, 'Is it complete?', $alsoAlone));

        $offer = $this->offer($this->seedBox([$this->first, $this->second, $this->third], 3));

        self::assertEqualsCanonicalizing([$offer, $elsewhere, $others], $this->database->fetchFirstColumn('SELECT id FROM sell_swap_list_item WHERE player_id = :seller OR id = :others', ['seller' => $this->seller, 'others' => $others]));
        self::assertSame('unavailable', $this->itemStatus($asked));
        self::assertSame(
            ['sell_swap_list_item_id' => null, 'puzzle_id' => $this->third, 'told' => 1],
            $this->database->fetchAssociative("SELECT sell_swap_list_item_id, puzzle_id, (SELECT COUNT(*) FROM chat_message WHERE conversation_id = conversation.id AND system_message_type = 'listing_removed') AS told FROM conversation WHERE initiator_id = :buyer", ['buyer' => $buyer]),
        );
    }

    public function testAReservedPuzzleIsNotTakenAlong(): void
    {
        $alone = $this->seedListing($this->seller, $this->first);
        $reserved = $this->seedListing($this->seller, $this->third, reserved: true);
        $box = $this->seedBox([$this->first, $this->second, $this->third], 3);

        $refusal = $this->refusalOf(fn () => $this->offer($box));

        self::assertInstanceOf(PuzzleIsReserved::class, $refusal);
        self::assertSame([$this->third, 'Third', $reserved], [$refusal->puzzleId, $refusal->puzzleName, $refusal->listingId]);
        self::assertEqualsCanonicalizing([$alone, $reserved], $this->offersOf($this->seller), 'Nothing changed');
    }

    public function testAPuzzleIsInOneBoxOnly(): void
    {
        $box = $this->seedBox([$this->first, $this->second, $this->third], 3);

        foreach (['first in it' => [$this->third, $this->seedPuzzle(500)], 'later in it' => [$this->seedPuzzle(500), $this->third]] as $case => $puzzles) {
            $other = $this->seedBoxOffer($this->seller, $puzzles, 'Winter Tales');

            $refusal = $this->refusalOf(fn () => $this->offer($box));

            self::assertInstanceOf(PuzzleIsOfferedInBox::class, $refusal, $case);
            self::assertSame([$this->third, 'Third', $other, 'Winter Tales'], [$refusal->puzzleId, $refusal->puzzleName, $refusal->listingId, $refusal->boxName], $case);
            self::assertSame([$other], $this->offersOf($this->seller), $case);
            $this->database->executeStatement('DELETE FROM sell_swap_list_item WHERE id = :id', ['id' => $other]);
        }
    }

    /**
     * Adding a puzzle that is on the list already changes that offer: over a box it would write the price of one puzzle
     */
    public function testAPuzzleOfAnOfferedBoxIsNotOfferedAlone(): void
    {
        $offer = $this->offer($this->seedBox([$this->first, $this->second], 2));

        foreach ([$this->first, $this->second] as $puzzle) {
            $refusal = $this->refusalOf(fn () => self::getContainer()->get(MessageBusInterface::class)->dispatch(
                new AddPuzzleToSellSwapList($this->seller, $puzzle, ListingType::Swap, 5.0, PuzzleCondition::MissingPieces, 'One puzzle'),
            ));

            self::assertInstanceOf(PuzzleIsOfferedInBox::class, $refusal);
            self::assertSame([$puzzle, $offer, 'Happy Days'], [$refusal->puzzleId, $refusal->listingId, $refusal->boxName]);
        }

        self::assertSame(
            [['price' => 40.0, 'comment' => 'Never opened', 'listing_type' => 'sell']],
            $this->database->fetchAllAssociative('SELECT price, comment, listing_type FROM sell_swap_list_item WHERE player_id = :seller', ['seller' => $this->seller]),
        );
    }

    public function testTheSameMessageTwiceIsOneOffer(): void
    {
        $box = $this->seedBox([$this->first, $this->second], 2);
        $id = Uuid::uuid7();

        $this->offer($box, listingId: $id);
        $this->offer($box, listingId: $id);

        self::assertSame([$id->toString()], $this->offersOf($this->seller));
        self::assertInstanceOf(SellSwapListItemNotFound::class, $this->refusalOf(fn () => $this->offer($box, $this->seedPlayer('Somebody else'), $id)));
    }

    /**
     * A secret puzzle of the box, or one with a secret picture, is like one the catalogue does not have yet: what is
     * offered, what is refused and how many statements it takes tell nobody of it - the organiser and admins neither.
     */
    public function testASecretPuzzleIsLikeOneNobodyKnowsOf(): void
    {
        $soon = new DateTimeImmutable('2099-01-01');
        $hidden = [
            'not in the catalogue' => null,
            'secret' => $this->seedPuzzle(500, 'Numbat', hideUntil: $soon),
            'its picture is secret' => $this->seedPuzzle(500, 'Quokka', hideImageUntil: $soon),
        ];

        foreach (['a player' => $this->seller, 'an admin' => PlayerFixture::PLAYER_ADMIN] as $who => $seller) {
            $expected = null;

            foreach ($hidden as $case => $puzzle) {
                $inBox = $puzzle === null ? [$this->first, $this->second] : [$puzzle, $this->first, $this->second];

                // Offered and promised before it became secret: that neither comes up nor goes
                if ($puzzle !== null) {
                    $this->seedListing($seller, $puzzle, reserved: true);
                }

                $box = $this->seedBox($inBox, 3);
                self::getContainer()->get(EntityManagerInterface::class)->clear();
                $statements = $this->statements();
                $offer = $this->offer($box, $seller);
                $told = [
                    'statements' => $this->statements() - $statements,
                    'first' => $this->database->fetchOne('SELECT puzzle_id FROM sell_swap_list_item WHERE id = :id', ['id' => $offer]),
                    'others' => $this->othersOf($offer),
                    'number on the box' => $this->database->fetchOne('SELECT box_puzzles_count FROM sell_swap_list_item WHERE id = :id', ['id' => $offer]),
                ];
                $expected ??= $told;

                self::assertSame($expected, $told, "{$who}: {$case}");
                self::assertSame([$this->first, [$this->second => 2], 3], [$told['first'], $told['others'], $told['number on the box']]);

                if ($puzzle !== null) {
                    self::assertSame(1, $this->database->fetchOne('SELECT COUNT(*) FROM sell_swap_list_item WHERE player_id = :seller AND puzzle_id = :puzzle', ['seller' => $seller, 'puzzle' => $puzzle]));
                }

                $this->database->executeStatement('DELETE FROM sell_swap_list_item WHERE player_id = :seller', ['seller' => $seller]);
            }
        }
    }

    public function testABoxOfNothingButSecretsIsLikeNoBox(): void
    {
        $box = $this->seedBox([$this->seedPuzzle(500, 'Numbat', hideUntil: new DateTimeImmutable('2099-01-01'))], 2);

        self::assertInstanceOf(PuzzleBoxNotFound::class, $this->refusalOf(fn () => $this->offer($box)));
        self::assertInstanceOf(PuzzleBoxNotFound::class, $this->refusalOf(fn () => $this->offer(Uuid::uuid7()->toString())));
    }

    private function offer(string $box, null|string $seller = null, null|UuidInterface $listingId = null): string
    {
        $listingId ??= Uuid::uuid7();
        self::getContainer()->get(MessageBusInterface::class)->dispatch(new OfferBox(
            listingId: $listingId,
            playerId: $seller ?? $this->seller,
            puzzleBoxId: $box,
            listingType: ListingType::Sell,
            price: 40.0,
            condition: PuzzleCondition::LikeNew,
            comment: 'Never opened',
        ));

        return $listingId->toString();
    }

    private function refusalOf(callable $save): null|\Throwable
    {
        try {
            $save();
        } catch (\Throwable $refusal) {
            return $refusal;
        } finally {
            self::getContainer()->get(EntityManagerInterface::class)->clear();
        }

        return null;
    }

    /**
     * @return list<string>
     */
    private function offersOf(string $seller): array
    {
        /** @var list<string> $ids */
        $ids = $this->database->fetchFirstColumn('SELECT id FROM sell_swap_list_item WHERE player_id = :seller', ['seller' => $seller]);

        return $ids;
    }

    /**
     * @return array<string, int> puzzle id => position
     */
    private function othersOf(string $offer): array
    {
        /** @var array<string, int> $places */
        $places = $this->database->fetchAllKeyValue('SELECT puzzle_id, position FROM sell_swap_list_item_box_puzzle WHERE listing_id = :id ORDER BY position', ['id' => $offer]);

        return $places;
    }

    private function statements(): int
    {
        /** @var DebugDataHolder $holder */
        $holder = self::getContainer()->get('doctrine.debug_data_holder');

        /** @var list<array<mixed>> $statements */
        $statements = $holder->getData()['default'] ?? [];

        return count($statements);
    }
}
