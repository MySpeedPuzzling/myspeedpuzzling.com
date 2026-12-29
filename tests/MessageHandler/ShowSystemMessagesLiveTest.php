<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\MessageHandler;

use Doctrine\DBAL\Connection;
use Monolog\Handler\TestHandler;
use Monolog\Level;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Message\MarkPuzzlesAsSoldOrSwapped;
use SpeedPuzzling\Web\Message\ReservePuzzleListings;
use SpeedPuzzling\Web\Query\GetConversations;
use SpeedPuzzling\Web\Query\GetMessages;
use SpeedPuzzling\Web\Tests\ListingRequestSeeding;
use SpeedPuzzling\Web\Tests\TestDouble\NullMercureHub;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Mercure\Update;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * The lines the site writes into chats go out live after they are saved (ShowSystemMessagesLive). What they say to whom:
 * ManyLoansAndListingsTest.
 */
final class ShowSystemMessagesLiveTest extends KernelTestCase
{
    use ListingRequestSeeding;

    private MessageBusInterface $messageBus;
    private Connection $database;
    private NullMercureHub $hub;
    private string $seller;
    private string $buyer;
    /** @var list<string> */
    private array $puzzles = [];
    /** @var list<string> */
    private array $chats = [];

    protected function setUp(): void
    {
        self::bootKernel();
        $this->messageBus = self::getContainer()->get(MessageBusInterface::class);
        $this->database = self::getContainer()->get(Connection::class);
        $hub = self::getContainer()->get(NullMercureHub::class); // @phpstan-ignore symfonyContainer.serviceNotFound
        self::assertInstanceOf(NullMercureHub::class, $hub);
        $this->hub = $hub;
        $this->seller = $this->seedPlayer('Olga');
        $this->buyer = $this->seedPlayer('Boris');

        foreach (['Attic', 'Bakery', 'Canal'] as $name) {
            $puzzle = $this->seedPuzzle(1000, $name);
            $chat = Uuid::uuid7()->toString();
            $this->database->insert('conversation', [
                'id' => $chat,
                'initiator_id' => $this->buyer,
                'recipient_id' => $this->seller,
                'status' => 'accepted',
                'created_at' => '2026-10-01 10:00:00',
                'last_message_at' => '2026-10-01 10:00:00',
                'sell_swap_list_item_id' => $this->seedListing($this->seller, $puzzle),
                'puzzle_id' => $puzzle,
            ]);
            $this->puzzles[] = $puzzle;
            $this->chats[] = $chat;
        }
    }

    public function testNothingIsSentWhileTheSaveIsOpen(): void
    {
        $open = [];
        $this->hub->watch(function () use (&$open): void {
            $open[] = $this->database->isTransactionActive();
        });

        $this->messageBus->dispatch(new ReservePuzzleListings($this->seller, $this->puzzles));

        // Two people in each of three chats, then each one's badge and list
        self::assertSame(array_fill(0, 10, false), $open);
        self::assertCount(10, $this->hub->getPublishedUpdates());
    }

    public function testAHubThatIsDownIsAskedOnceAndTheLinesStandInTheChats(): void
    {
        $asked = [];
        $this->hub->watch(static function (Update $update) use (&$asked): void {
            $asked[] = $update->getTopics();
        });
        $this->hub->failWith(new \RuntimeException('The hub is down'));
        $logs = new TestHandler(Level::Warning);
        self::getContainer()->get('logger')->pushHandler($logs);

        $this->messageBus->dispatch(new MarkPuzzlesAsSoldOrSwapped($this->seller, $this->puzzles));

        self::assertCount(1, $asked);
        self::assertCount(1, $logs->getRecords());
        self::assertSame(3, $this->database->fetchOne('SELECT count(*) FROM sold_swapped_item WHERE seller_id = :seller', ['seller' => $this->seller]));

        foreach ($this->chats as $chat) {
            $lines = self::getContainer()->get(GetMessages::class)->forConversation($chat, $this->buyer)->messages;
            self::assertSame(['messaging.system.listing_sold'], array_map(static fn ($line): null|string => $line->systemTranslationKey, $lines));
        }

        self::assertSame(3, self::getContainer()->get(GetConversations::class)->countUnreadForPlayer($this->buyer));
    }
}
