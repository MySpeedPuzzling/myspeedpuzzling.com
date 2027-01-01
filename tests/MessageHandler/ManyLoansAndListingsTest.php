<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\MessageHandler;

use SpeedPuzzling\Web\Services\StopwatchTogether;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Events;
use Psr\Clock\ClockInterface;
use Psr\Log\NullLogger;
use Ramsey\Uuid\Uuid;
use Ramsey\Uuid\UuidInterface;
use SpeedPuzzling\Web\Services\LiveCard\LiveCardPushSwitch;
use SpeedPuzzling\Web\Repository\NotificationRepository;
use SpeedPuzzling\Web\Query\GetRoundCardPhones;
use SpeedPuzzling\Web\Query\GetRoundCard;
use SpeedPuzzling\Web\Events\NotificationCreated;
use SpeedPuzzling\Web\MessageHandler\PushOnNotificationCreated;
use SpeedPuzzling\Web\Message\BorrowPuzzleFromPlayer;
use SpeedPuzzling\Web\Message\BorrowPuzzlesFromPlayer;
use SpeedPuzzling\Web\Message\DeleteCopyPhotoObjects;
use SpeedPuzzling\Web\Message\DeliverPush;
use SpeedPuzzling\Web\Message\LendOrganizationPuzzles;
use SpeedPuzzling\Web\Message\LendPuzzlesToPlayer;
use SpeedPuzzling\Web\Message\LendPuzzleToPlayer;
use SpeedPuzzling\Web\Message\MarkPuzzlesAsSoldOrSwapped;
use SpeedPuzzling\Web\Message\PassLentPuzzle;
use SpeedPuzzling\Web\Message\RegisterPushDevice;
use SpeedPuzzling\Web\Message\RemovePuzzleListingReservations;
use SpeedPuzzling\Web\Message\RemovePuzzlesFromSellSwapList;
use SpeedPuzzling\Web\Message\ReservePuzzleListings;
use SpeedPuzzling\Web\Message\ReturnLentPuzzle;
use SpeedPuzzling\Web\Message\ReturnLentPuzzles;
use SpeedPuzzling\Web\Query\GetNotifications;
use SpeedPuzzling\Web\Query\GetPushTargets;
use SpeedPuzzling\Web\Query\GetUserBlocks;
use SpeedPuzzling\Web\Repository\CompetitionParticipantRepository;
use SpeedPuzzling\Web\Repository\PlayerRepository;
use SpeedPuzzling\Web\Repository\SentPushRepository;
use SpeedPuzzling\Web\Services\Push\PushComposer;
use SpeedPuzzling\Web\Services\Push\PushFanOut;
use SpeedPuzzling\Web\Tests\DataFixtures\OrganizationFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\ListingRequestSeeding;
use SpeedPuzzling\Web\Tests\TestClock;
use SpeedPuzzling\Web\Tests\TestDouble\NullMercureHub;
use SpeedPuzzling\Web\Value\NotificationType;
use SpeedPuzzling\Web\Value\PushEnvironment;
use SpeedPuzzling\Web\Value\PushPlatform;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Transport\InMemory\InMemoryTransport;
use Symfony\Component\RateLimiter\RateLimiterFactory;
use Symfony\Component\RateLimiter\Storage\InMemoryStorage;

/**
 * Many loans or listings changed at once tell exactly the people they told when each was saved on its own: the notifications,
 * the lines in the chats, the live messages (docs/features/collections/bulk-actions.md "How long it takes"). What
 * is expected was written down from the code that went puzzle by puzzle (tests/fixtures/many-loans-and-listings.json).
 */
final class ManyLoansAndListingsTest extends KernelTestCase
{
    use ListingRequestSeeding;

    private const string RECORD = __DIR__ . '/../fixtures/many-loans-and-listings.json';
    private const string CLUB = OrganizationFixture::ORGANIZATION_RIVERBEND;

    private MessageBusInterface $messageBus;
    private Connection $database;
    private string $olga;
    private string $boris;
    private string $tina;
    private string $klara;
    /** @var array<string, string> name => id */
    private array $puzzles = [];
    /** @var array<string, string> puzzle => id of Olga's listing */
    private array $listings = [];
    /** @var array<string, true> */
    private array $notificationsBefore = [];

    protected function setUp(): void
    {
        self::bootKernel();
        $this->messageBus = self::getContainer()->get(MessageBusInterface::class);
        $this->database = self::getContainer()->get(Connection::class);
        $this->olga = $this->seedPlayer('Olga');
        $this->boris = $this->seedPlayer('Boris');
        $this->tina = $this->seedPlayer('Tina');
        $this->klara = $this->seedPlayer('Klara');

        foreach (['Attic', 'Bakery', 'Canal', 'Dunes', 'Elms'] as $name) {
            $this->puzzles[$name] = $this->seedPuzzle(1000, $name);
        }
    }

    public function testLent(): void
    {
        // Boris wishes for two of them, asked Olga for two and Tina for one
        $this->wish($this->boris, 'Attic', goes: true);
        $this->wish($this->boris, 'Bakery', goes: false);
        $this->wish($this->olga, 'Canal', goes: true);
        $this->askToBorrow($this->boris, $this->olga, ['Attic', 'Canal']);
        $this->askToBorrow($this->boris, $this->tina, ['Attic']);
        $this->askToBorrow($this->tina, $this->olga, ['Attic']);

        foreach (['Boris' => [$this->boris, null], 'Grandma' => [null, 'Grandma']] as $name => [$playerId, $typed]) {
            $oneByOne = $this->leftBy(function () use ($playerId, $typed): void {
                foreach (['Attic', 'Bakery', 'Canal', 'Dunes'] as $puzzle) {
                    $this->messageBus->dispatch(new LendPuzzleToPlayer($this->olga, $this->puzzles[$puzzle], $playerId, $typed, 'Until May'));
                }
            });
            $atOnce = $this->leftBy(fn () => $this->messageBus->dispatch(new LendPuzzlesToPlayer($this->olga, $this->ids(['Attic', 'Bakery', 'Canal', 'Dunes', 'Attic']), $playerId, $typed, 'Until May')));

            self::assertSame($oneByOne, $atOnce, $name);
            self::assertCount(4, $atOnce['loans']);
            $this->assertAsRecorded('lent to ' . $name, $atOnce);
        }
    }

    public function testLentOutAlreadyItGoesFromOneToTheOther(): void
    {
        $this->lent('Attic', $this->olga, $this->tina);
        $this->lent('Bakery', $this->olga, null, 'Grandma');
        $this->askToBorrow($this->boris, $this->olga, ['Attic']);

        $this->assertAsRecorded('passed on', $this->leftBy(function (): void {
            $this->messageBus->dispatch(new LendPuzzleToPlayer($this->olga, $this->puzzles['Attic'], $this->boris));
            $this->messageBus->dispatch(new LendPuzzleToPlayer($this->olga, $this->puzzles['Bakery'], $this->boris));
        }));
    }

    public function testBorrowed(): void
    {
        $this->wish($this->boris, 'Attic', goes: true);
        $this->wish($this->boris, 'Bakery', goes: false);
        $this->askToBorrow($this->boris, $this->olga, ['Attic', 'Canal']);

        foreach (['Olga' => [$this->olga, null], 'Grandma' => [null, 'Grandma']] as $name => [$playerId, $typed]) {
            $oneByOne = $this->leftBy(function () use ($playerId, $typed): void {
                foreach (['Attic', 'Bakery', 'Canal'] as $puzzle) {
                    $this->messageBus->dispatch(new BorrowPuzzleFromPlayer($this->boris, $this->puzzles[$puzzle], $playerId, $typed, 'Until May'));
                }
            });
            $atOnce = $this->leftBy(fn () => $this->messageBus->dispatch(new BorrowPuzzlesFromPlayer($this->boris, $this->ids(['Attic', 'Bakery', 'Canal']), $playerId, $typed, 'Until May')));

            self::assertSame($oneByOne, $atOnce, $name);
            $this->assertAsRecorded('borrowed from ' . $name, $atOnce);
        }

        // Lent to somebody else as far as anybody knew. Klara's Grandma is not the one of Boris: hers stays with her
        $this->lent('Dunes', $this->olga, $this->tina);
        $this->lent('Elms', null, $this->klara, ownerName: 'Grandma');

        $this->assertAsRecorded('borrowed from the one before', $this->leftBy(function (): void {
            $this->messageBus->dispatch(new BorrowPuzzleFromPlayer($this->boris, $this->puzzles['Dunes'], $this->olga));
            $this->messageBus->dispatch(new BorrowPuzzleFromPlayer($this->boris, $this->puzzles['Elms'], null, 'Grandma'));
        }));
    }

    public function testTheClubLends(): void
    {
        $shelf = $this->seedCustomCollection($this->klara, true);
        $this->database->executeStatement('UPDATE collection SET organization_id = :club WHERE id = :id', ['club' => self::CLUB, 'id' => $shelf]);

        foreach (['Attic', 'Bakery', 'Canal'] as $puzzle) {
            $this->seedOwned($this->klara, $this->puzzles[$puzzle], $shelf);
        }

        $this->lent('Bakery', null, $this->tina);
        $this->wish($this->boris, 'Attic', goes: true);
        $this->askToBorrow($this->boris, null, ['Attic', 'Bakery']);
        $this->askToBorrow($this->boris, $this->olga, ['Attic']);

        $this->assertAsRecorded('lent by the club', $this->leftBy(fn () => $this->messageBus->dispatch(new LendOrganizationPuzzles(
            PlayerFixture::PLAYER_WITH_FAVORITES,
            self::CLUB,
            $this->ids(['Attic', 'Bakery', 'Canal']),
            $this->boris,
        ))));
    }

    public function testHandedOn(): void
    {
        $loans = [
            $this->lent('Attic', $this->olga, $this->boris),
            $this->lent('Bakery', $this->olga, $this->tina),
            $this->lent('Canal', $this->olga, $this->boris),
            $this->lent('Dunes', $this->olga, $this->boris),
            $this->lent('Elms', null, $this->boris),
        ];
        $this->wish($this->tina, 'Attic', goes: true);
        $this->askToBorrow($this->tina, $this->olga, ['Attic']);

        $this->assertAsRecorded('handed on', $this->leftBy(function () use ($loans): void {
            // Boris to Tina, Olga from Tina to Boris, Boris to somebody without an account, the club's to Tina, back to Olga
            $this->messageBus->dispatch(new PassLentPuzzle($loans[0], $this->boris, $this->tina));
            $this->messageBus->dispatch(new PassLentPuzzle($loans[1], $this->olga, $this->boris));
            $this->messageBus->dispatch(new PassLentPuzzle($loans[2], $this->boris, null, 'Grandma'));
            $this->messageBus->dispatch(new PassLentPuzzle($loans[4], $this->boris, $this->tina));
            $this->messageBus->dispatch(new PassLentPuzzle($loans[3], $this->boris, $this->olga));
        }));
    }

    public function testReturned(): void
    {
        $loans = [
            'Attic' => $this->lent('Attic', $this->olga, $this->boris),
            'Bakery' => $this->lent('Bakery', $this->olga, null, 'Grandma'),
            'Canal' => $this->lent('Canal', $this->olga, $this->tina),
            // Two that Olga has at home: Tina's and the club's
            'Dunes' => $this->lent('Dunes', $this->tina, $this->olga),
            'Elms' => $this->lent('Elms', null, $this->olga),
        ];

        $oneByOne = $this->leftBy(function () use ($loans): void {
            foreach ($loans as $loan) {
                $this->messageBus->dispatch(new ReturnLentPuzzle($loan, $this->olga));
            }
        });
        $atOnce = $this->leftBy(fn () => $this->messageBus->dispatch(new ReturnLentPuzzles($this->olga, $this->ids(array_keys($loans)))));

        self::assertSame($oneByOne, $atOnce);
        self::assertSame([], $atOnce['loans']);
        $this->assertAsRecorded('returned', $atOnce);
    }

    public function testReserved(): void
    {
        $this->sellAndChat();

        $this->assertAsRecorded('reserved', $this->leftBy(fn () => $this->messageBus->dispatch(new ReservePuzzleListings($this->olga, $this->ids(array_keys($this->puzzles))))));
    }

    public function testReservationsTakenBack(): void
    {
        $this->sellAndChat();
        $this->seedReservedFor($this->listings['Attic'], null);

        $this->assertAsRecorded('unreserved', $this->leftBy(fn () => $this->messageBus->dispatch(new RemovePuzzleListingReservations($this->olga, $this->ids(array_keys($this->puzzles))))));
    }

    public function testSold(): void
    {
        $this->sellAndChat();
        $this->askForThem();
        $this->photos();
        $this->atHome();

        $this->assertAsRecorded('sold', $this->leftBy(fn () => $this->messageBus->dispatch(new MarkPuzzlesAsSoldOrSwapped($this->olga, $this->ids(array_keys($this->puzzles))))));
    }

    public function testTakenOffTheList(): void
    {
        $this->sellAndChat();
        $this->askForThem();
        $this->photos();
        $this->atHome();

        $this->assertAsRecorded('off the list', $this->leftBy(fn () => $this->messageBus->dispatch(new RemovePuzzlesFromSellSwapList($this->olga, $this->ids(array_keys($this->puzzles))))));
    }

    /**
     * One job for all of them gives the phone what a job for each gave it: the first twenty, in the same words. And when the
     * job comes again - a worker died after it was written - nothing more.
     */
    public function testTheBorrowersPhoneGetsTheSamePushes(): void
    {
        $this->messageBus->dispatch(new RegisterPushDevice($this->boris, 'install-0001', PushPlatform::Ios, str_repeat('ab', 32), PushEnvironment::Sandbox, '1.4.0'));
        $ids = [];

        foreach (range(1, 25) as $number) {
            $ids[] = $this->seedPuzzle(1000, 'Puzzle ' . $number);
        }

        $queue = $this->queue();
        $queue->reset();
        $this->messageBus->dispatch(new LendPuzzlesToPlayer($this->olga, $ids, $this->boris));
        $events = array_values(array_filter(array_map(static fn (Envelope $envelope): object => $envelope->getMessage(), $queue->getSent()), static fn (object $message): bool => $message instanceof NotificationCreated));
        self::assertCount(1, $events);
        $notificationIds = $events[0]->notificationIds();
        self::assertCount(25, $notificationIds);

        // As it was: a job for each
        $this->database->beginTransaction();
        $oneByOne = $this->pushesOf($this->pusher(), array_map(static fn (UuidInterface $id): NotificationCreated => new NotificationCreated($id, $events[0]->playerId, $events[0]->type), $notificationIds));
        $this->database->rollBack();
        self::getContainer()->get(EntityManagerInterface::class)->clear();

        self::assertCount(20, $oneByOne);
        self::assertSame($oneByOne, $this->pushesOf($this->pusher(), $events));
        self::assertSame([], $this->pushesOf($this->pusher(), $events), 'The same job once more');
    }

    /**
     * A job written before one held several rows waits in the queue while the new code comes.
     */
    public function testAJobQueuedBeforeIsStillRead(): void
    {
        $event = new NotificationCreated(Uuid::uuid7(), Uuid::uuid7(), NotificationType::PuzzleLentToYou);
        $now = serialize($event);
        $before = str_replace(['":4:{', 's:22:"furtherNotificationIds";a:0:{}'], ['":3:{', ''], $now);
        self::assertNotSame($now, $before);
        $read = unserialize($before);

        self::assertInstanceOf(NotificationCreated::class, $read);
        self::assertSame([$event->notificationId->toString()], array_map(static fn (UuidInterface $id): string => $id->toString(), $read->notificationIds()));
    }

    public function testTheNumberOfSavesDoesNotGrowWithThePuzzles(): void
    {
        $this->sellAndChat();
        $saves = [];

        foreach ([['Canal'], ['Attic', 'Bakery', 'Canal', 'Dunes']] as $puzzles) {
            $ids = $this->ids($puzzles);
            $saves['lend'][] = $this->savesOf(new LendPuzzlesToPlayer($this->olga, $ids, $this->boris));
            $saves['borrow'][] = $this->savesOf(new BorrowPuzzlesFromPlayer($this->boris, $ids, $this->olga));
            $saves['reserve'][] = $this->savesOf(new ReservePuzzleListings($this->olga, $ids));
            $saves['sell'][] = $this->savesOf(new MarkPuzzlesAsSoldOrSwapped($this->olga, $ids));
            $saves['off the list'][] = $this->savesOf(new RemovePuzzlesFromSellSwapList($this->olga, $ids));
        }

        foreach ($this->listings as $listing) {
            $this->seedReservedFor($listing, null);
        }

        foreach (['Attic', 'Bakery', 'Canal', 'Dunes'] as $puzzle) {
            $this->lent($puzzle, $this->olga, $this->boris);
        }

        foreach ([['Canal'], ['Attic', 'Bakery', 'Canal', 'Dunes']] as $puzzles) {
            $saves['unreserve'][] = $this->savesOf(new RemovePuzzleListingReservations($this->olga, $this->ids($puzzles)));
            $saves['return'][] = $this->savesOf(new ReturnLentPuzzles($this->olga, $this->ids($puzzles)));
        }

        foreach ($saves as $action => [$one, $four]) {
            self::assertSame($one, $four, $action);
        }
    }

    /**
     * Olga sells all but Elms; Dunes is reserved for Tina. Boris writes about two of them, Tina about two (one
     * not answered yet), Klara about one, which Olga ignores - nobody about Canal.
     */
    private function sellAndChat(): void
    {
        foreach (['Attic', 'Bakery', 'Canal', 'Dunes'] as $name) {
            $this->listings[$name] = $this->seedListing($this->olga, $this->puzzles[$name]);
        }

        $this->seedReservedFor($this->listings['Dunes'], $this->tina);

        foreach ([['Attic', $this->boris, 'accepted'], ['Attic', $this->tina, 'accepted'], ['Bakery', $this->boris, 'accepted'], ['Dunes', $this->tina, 'pending'], ['Bakery', $this->klara, 'ignored']] as [$name, $buyer, $status]) {
            $this->database->insert('conversation', [
                'id' => Uuid::uuid7()->toString(),
                'initiator_id' => $buyer,
                'recipient_id' => $this->olga,
                'status' => $status,
                'created_at' => '2026-10-01 10:00:00',
                'last_message_at' => '2026-10-01 10:00:00',
                'sell_swap_list_item_id' => $this->listings[$name],
                'puzzle_id' => $this->puzzles[$name],
            ]);
        }
    }

    /**
     * Two photos on Attic, one on Dunes.
     */
    private function photos(): void
    {
        foreach ([['Attic', 'attic-1'], ['Attic', 'attic-2'], ['Dunes', 'dunes']] as $position => [$puzzle, $photo]) {
            $this->database->insert('sell_swap_list_item_photo', [
                'id' => Uuid::uuid7()->toString(),
                'listing_id' => $this->listings[$puzzle],
                'path' => 'listing-photos/' . $photo . '.jpg',
                'position' => $position,
                'created_at' => '2026-09-01 10:00:00',
            ]);
        }
    }

    /**
     * Boris asks for two in one request, Tina for the one reserved for her and another, Klara (blocked by Olga since) for one.
     * Olga offered Canal to Tina for a puzzle of hers.
     */
    private function askForThem(): void
    {
        $this->askFor($this->boris, [$this->olga => [$this->listings['Attic'], $this->listings['Bakery']]]);
        $this->askFor($this->tina, [$this->olga => [$this->listings['Dunes'], $this->listings['Attic']]]);
        $this->askFor($this->klara, [$this->olga => [$this->listings['Attic']]]);
        $this->seedBlock($this->olga, $this->klara);

        $tinas = $this->seedListing($this->tina, $this->puzzles['Elms']);
        $this->seedListingType($tinas, 'swap');
        $this->askFor($this->olga, [$this->tina => [$tinas]], [$this->tina => [$this->listings['Canal']]]);
    }

    /**
     * Attic in two collections with a photo in each, three copies of Bakery, Canal only wished for, Dunes with a note.
     */
    private function atHome(): void
    {
        $shelf = $this->seedCustomCollection($this->olga, false);

        foreach ([['Attic', null, 1, null], ['Attic', $shelf, 1, 'From the attic'], ['Bakery', $shelf, 3, 'Three of them'], ['Dunes', null, 1, 'One piece missing']] as [$name, $collection, $copies, $comment]) {
            $id = Uuid::uuid7()->toString();
            $this->database->insert('collection_item', [
                'id' => $id,
                'collection_id' => $collection,
                'player_id' => $this->olga,
                'puzzle_id' => $this->puzzles[$name],
                'copies' => $copies,
                'comment' => $comment,
                'added_at' => '2026-09-01 10:00:00',
            ]);

            if ($name === 'Attic') {
                foreach (['shared', $collection === null ? 'main' : 'shelf'] as $position => $photo) {
                    $this->database->insert('copy_photo', [
                        'id' => Uuid::uuid7()->toString(),
                        'path' => $photo . '.jpg',
                        'thumbnail_path' => $photo . '-small.jpg',
                        'position' => $position,
                        'created_at' => '2026-09-01 10:00:00',
                        'player_id' => $this->olga,
                        'collection_item_id' => $id,
                    ]);
                }
            }
        }

        $this->wish($this->olga, 'Attic', goes: false);
        $this->wish($this->olga, 'Bakery', goes: false);
        $this->wish($this->olga, 'Canal', goes: false);
    }

    private function wish(string $playerId, string $puzzle, bool $goes): void
    {
        $this->seedWished($playerId, $this->puzzles[$puzzle]);
        $this->database->executeStatement(
            'UPDATE wish_list_item SET remove_on_collection_add = :goes WHERE player_id = :player AND puzzle_id = :puzzle',
            ['goes' => $goes ? 'true' : 'false', 'player' => $playerId, 'puzzle' => $this->puzzles[$puzzle]],
        );
    }

    /**
     * @param null|string $ownerId null = the club
     * @param list<string> $puzzles
     */
    private function askToBorrow(string $askerId, null|string $ownerId, array $puzzles): void
    {
        $request = Uuid::uuid7()->toString();
        $this->database->insert('borrow_request', [
            'id' => $request,
            'send_id' => Uuid::uuid7()->toString(),
            'asker_id' => $askerId,
            'owner_id' => $ownerId,
            'organization_id' => $ownerId === null ? self::CLUB : null,
            'created_at' => TestClock::sqlParameter(),
            'expires_at' => '2026-11-14 12:00:00',
        ]);

        foreach ($puzzles as $puzzle) {
            $this->database->insert('borrow_request_item', [
                'id' => Uuid::uuid7()->toString(),
                'request_id' => $request,
                'asker_id' => $askerId,
                'owner_id' => $ownerId,
                'organization_id' => $ownerId === null ? self::CLUB : null,
                'puzzle_id' => $this->puzzles[$puzzle],
                'status' => 'waiting',
            ]);
        }
    }

    /**
     * @param null|string $owner null = the club, or whoever `$ownerName` names
     */
    private function lent(string $puzzle, null|string $owner, null|string $holder, null|string $holderName = null, null|string $ownerName = null): string
    {
        $id = Uuid::uuid7()->toString();
        $this->database->insert('lent_puzzle', [
            'id' => $id,
            'puzzle_id' => $this->puzzles[$puzzle],
            'owner_player_id' => $owner,
            'owner_name' => $ownerName,
            'organization_id' => $owner === null && $ownerName === null ? self::CLUB : null,
            'current_holder_player_id' => $holder,
            'current_holder_name' => $holderName,
            'lent_at' => '2026-09-01 10:00:00',
        ]);

        return $id;
    }

    /**
     * @param list<string> $names
     * @return list<string>
     */
    private function ids(array $names): array
    {
        return array_map(fn (string $name): string => $this->puzzles[$name], $names);
    }

    /**
     * What an action leaves behind - and then it never happened.
     *
     * @return array<string, list<string>>
     */
    private function leftBy(callable $action): array
    {
        $manager = self::getContainer()->get(EntityManagerInterface::class);
        $hub = $this->hub();
        $manager->clear();
        $hub->reset();
        $queue = $this->queue();
        $queue->reset();
        $mails = count(self::getMailerMessages());
        /** @var list<string> $before */
        $before = $this->database->fetchFirstColumn('SELECT id FROM notification');
        $this->notificationsBefore = array_fill_keys($before, true);
        $this->database->beginTransaction();

        try {
            $action();

            return [...$this->rows(), 'photos to delete' => $this->photosToDelete($queue), 'live' => $this->live($hub), 'mails' => array_values(array_map(static fn (object $mail): string => $mail::class, array_slice(self::getMailerMessages(), $mails)))];
        } finally {
            $this->database->rollBack();
            $manager->clear();
        }
    }

    /**
     * Said with names, never with ids: the new rows get new ones each time.
     *
     * @return array<string, list<string>>
     */
    private function rows(): array
    {
        $people = "'{$this->olga}', '{$this->boris}', '{$this->tina}', '{$this->klara}'";
        $rows = [];

        foreach (
            [
                'loans' => "SELECT concat_ws(' ', p.name, 'of', COALESCE(o.name, l.owner_name, 'the club'), 'at', COALESCE(h.name, l.current_holder_name), l.lent_at, l.notes)
                    FROM lent_puzzle l JOIN puzzle p ON p.id = l.puzzle_id LEFT JOIN player o ON o.id = l.owner_player_id LEFT JOIN player h ON h.id = l.current_holder_player_id
                    WHERE l.owner_player_id IN ({$people}) OR l.current_holder_player_id IN ({$people})",
                'transfers' => "SELECT concat_ws(' ', p.name, t.transfer_type, 'from', COALESCE(f.name, t.from_player_name, '-'), 'to', COALESCE(r.name, t.to_player_name, '-'), 'owner', COALESCE(o.name, t.owner_name, 'the club'), t.transferred_at, CASE WHEN t.lent_puzzle_id IS NULL THEN 'loan over' ELSE 'loan open' END)
                    FROM lent_puzzle_transfer t JOIN puzzle p ON p.id = t.puzzle_id LEFT JOIN player f ON f.id = t.from_player_id LEFT JOIN player r ON r.id = t.to_player_id LEFT JOIN player o ON o.id = t.owner_player_id
                    WHERE f.id IN ({$people}) OR r.id IN ({$people}) OR o.id IN ({$people})",
                'borrow asks' => "SELECT concat_ws(' ', a.name, 'asked', COALESCE(o.name, 'the club'), 'for', p.name, i.status, i.closed_at) FROM borrow_request_item i JOIN player a ON a.id = i.asker_id LEFT JOIN player o ON o.id = i.owner_id JOIN puzzle p ON p.id = i.puzzle_id WHERE a.id IN ({$people})",
                'wishes' => "SELECT concat_ws(' ', w.name, 'wishes', p.name) FROM wish_list_item i JOIN player w ON w.id = i.player_id JOIN puzzle p ON p.id = i.puzzle_id WHERE w.id IN ({$people})",
                'listings' => "SELECT concat_ws(' ', s.name, 'sells', p.name, CASE WHEN i.reserved THEN concat('reserved for ', COALESCE(r.name, 'somebody'), ' ', i.reserved_at) END) FROM sell_swap_list_item i JOIN player s ON s.id = i.player_id JOIN puzzle p ON p.id = i.puzzle_id LEFT JOIN player r ON r.id = i.reserved_for_player_id WHERE s.id IN ({$people})",
                'photos' => "SELECT f.path FROM sell_swap_list_item_photo f JOIN sell_swap_list_item i ON i.id = f.listing_id WHERE i.player_id IN ({$people})",
                'sales' => "SELECT concat_ws(' ', s.name, 'sold', p.name, i.listing_type, i.price, i.currency, i.condition, i.sold_at, 'to', COALESCE(i.buyer_player_id::text, i.buyer_name, 'nobody named')) FROM sold_swapped_item i JOIN player s ON s.id = i.seller_id JOIN puzzle p ON p.id = i.puzzle_id WHERE s.id IN ({$people})",
                'asks' => "SELECT concat_ws(' ', b.name, 'asked', s.name, 'for', p.name, i.status, i.closed_at, CASE WHEN i.listing_id IS NULL THEN 'listing gone' END) FROM listing_request_item i JOIN player b ON b.id = i.buyer_id JOIN player s ON s.id = i.seller_id JOIN puzzle p ON p.id = i.puzzle_id WHERE b.id IN ({$people})",
                'offers' => "SELECT concat_ws(' ', p.name, 'offered', CASE WHEN o.listing_id IS NULL THEN 'listing gone' END) FROM listing_request_offer o JOIN listing_request r ON r.id = o.request_id JOIN puzzle p ON p.id = o.puzzle_id WHERE r.buyer_id IN ({$people})",
                'at home' => "SELECT concat_ws(' ', p.name, COALESCE(c.name, 'main'), i.copies, i.comment, (SELECT string_agg(f.path, ' ' ORDER BY f.position) FROM copy_photo f WHERE f.collection_item_id = i.id)) FROM collection_item i JOIN puzzle p ON p.id = i.puzzle_id LEFT JOIN collection c ON c.id = i.collection_id WHERE i.player_id IN ({$people})",
                'owned once' => "SELECT concat_ws(' ', p.name, i.copies, i.comment, i.collection_names, i.owned_since, i.left_at, i.how, CASE WHEN i.sold_swapped_item_id IS NOT NULL THEN 'by a sale' END, (SELECT string_agg(f.path, ' ' ORDER BY f.position) FROM copy_photo f WHERE f.previously_owned_puzzle_id = i.id)) FROM previously_owned_puzzle i JOIN puzzle p ON p.id = i.puzzle_id WHERE i.player_id IN ({$people})",
                'chats' => "SELECT concat_ws(' ', i.name, 'with', r.name, 'about', p.name, c.last_message_at, CASE WHEN c.sell_swap_list_item_id IS NULL THEN 'listing gone' END, (SELECT string_agg(concat_ws(' ', m.system_message_type, 'for', COALESCE((SELECT name FROM player WHERE id = m.system_message_target_player_id), 'nobody named'), m.sent_at), ' + ') FROM chat_message m WHERE m.conversation_id = c.id)) FROM conversation c JOIN player i ON i.id = c.initiator_id JOIN player r ON r.id = c.recipient_id LEFT JOIN puzzle p ON p.id = c.puzzle_id WHERE i.id IN ({$people})",
            ] as $what => $sql
        ) {
            $rows[$what] = $this->sorted($this->database->fetchFirstColumn($sql));
        }

        $rows['notifications'] = [];

        foreach (
            $this->database->fetchAllAssociative(<<<'SQL'
SELECT n.id, concat_ws(' ', reader.name, n.type, p.name, 'from', COALESCE(actor.name, '-'), n.notified_at, CASE WHEN n.read_at IS NULL THEN 'unread' ELSE 'read' END, asker.name) AS said
FROM notification n
JOIN player reader ON reader.id = n.player_id
LEFT JOIN player actor ON actor.id = n.actor_player_id
LEFT JOIN lent_puzzle_transfer t ON t.id = n.target_transfer_id
LEFT JOIN puzzle p ON p.id = t.puzzle_id
LEFT JOIN listing_request r ON r.id = n.target_listing_request_id
LEFT JOIN player asker ON asker.id = r.buyer_id
SQL) as $row
        ) {
        if (is_string($row['id']) && isset($this->notificationsBefore[$row['id']]) === false) {
            $rows['notifications'][] = $row['said'];
        }
        }

        $rows['notifications'] = $this->sorted($rows['notifications']);

        return $rows;
    }

    /**
     * @return list<string>
     */
    private function photosToDelete(InMemoryTransport $queue): array
    {
        $paths = [];

        foreach ($queue->getSent() as $envelope) {
            $message = $envelope->getMessage();

            if ($message instanceof DeleteCopyPhotoObjects) {
                $paths = [...$paths, ...$message->paths];
            }
        }

        return $this->sorted($paths);
    }

    /**
     * Every line sent into an open chat, and what each reader's badge and list were told last.
     *
     * @return list<string>
     */
    private function live(NullMercureHub $hub): array
    {
        $names = [$this->olga => 'Olga', $this->boris => 'Boris', $this->tina => 'Tina', $this->klara => 'Klara'];

        /** @var array<string, string> $chats */
        $chats = $this->database->fetchAllKeyValue('SELECT c.id, concat(i.name, \' about \', p.name) FROM conversation c JOIN player i ON i.id = c.initiator_id JOIN puzzle p ON p.id = c.puzzle_id');
        $names = [...$names, ...$chats];

        $lines = [];
        $last = [];

        foreach ($hub->getPublishedUpdates() as $update) {
            $topic = strtr(implode(' ', array_filter($update->getTopics(), is_string(...))), $names);
            $said = $topic . ': ' . trim((string) preg_replace('/\s+/', ' ', strip_tags($update->getData())));
            str_starts_with($topic, '/messages/') ? $lines[] = $said : $last[$topic] = $said;
        }

        return $this->sorted([...$lines, ...array_values($last)]);
    }

    /**
     * @param array<mixed> $lines
     * @return list<string>
     */
    private function sorted(array $lines): array
    {
        $lines = array_map(static fn (mixed $line): string => is_string($line) ? $line : '', array_values($lines));
        sort($lines);

        return $lines;
    }

    /**
     * As the code left it that saved puzzle by puzzle.
     *
     * @param array<string, list<string>> $left
     */
    private function assertAsRecorded(string $case, array $left): void
    {
        $recorded = json_decode((string) file_get_contents(self::RECORD), true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($recorded);
        self::assertArrayHasKey($case, $recorded);
        self::assertSame($recorded[$case], array_filter($left, static fn (array $lines): bool => $lines !== []), $case);
    }

    private function hub(): NullMercureHub
    {
        $hub = self::getContainer()->get(NullMercureHub::class); // @phpstan-ignore symfonyContainer.serviceNotFound
        self::assertInstanceOf(NullMercureHub::class, $hub);

        return $hub;
    }

    private function queue(): InMemoryTransport
    {
        $queue = self::getContainer()->get('messenger.transport.async');
        self::assertInstanceOf(InMemoryTransport::class, $queue);

        return $queue;
    }

    /**
     * With production's burst limit - the one of the test environment is out of reach.
     */
    private function pusher(): PushOnNotificationCreated
    {
        $container = self::getContainer();
        $clock = $container->get(ClockInterface::class);
        $sentPushes = $container->get(SentPushRepository::class);
        $players = $container->get(PlayerRepository::class);
        $limiter = static fn (string $id, int $limit): RateLimiterFactory => new RateLimiterFactory(['id' => $id, 'policy' => 'sliding_window', 'limit' => $limit, 'interval' => '10 minutes'], new InMemoryStorage());

        return new PushOnNotificationCreated(
            $container->get(GetPushTargets::class),
            $container->get(GetNotifications::class),
            $container->get(GetUserBlocks::class),
            $players,
            $container->get(CompetitionParticipantRepository::class),
            $container->get(PushComposer::class),
            new PushFanOut($this->messageBus, $limiter('player', 20), $sentPushes, $players, $clock, new NullLogger()),
            $sentPushes,
            $limiter('a', 100),
            $limiter('b', 100),
            $limiter('c', 100),
            $limiter('d', 100),
            $limiter('e', 100),
            $clock,
            self::getContainer()->get(MessageBusInterface::class),
            $container->get(NotificationRepository::class),
            $container->get(GetRoundCard::class),
            $container->get(GetRoundCardPhones::class),
            $container->get(LiveCardPushSwitch::class),
            self::getContainer()->get(StopwatchTogether::class),
        );
    }

    /**
     * @param list<NotificationCreated> $events
     * @return list<string> what the phone would say and open
     */
    private function pushesOf(PushOnNotificationCreated $pusher, array $events): array
    {
        $queue = $this->queue();
        $queue->reset();

        foreach ($events as $event) {
            $pusher($event);
        }

        self::getContainer()->get(EntityManagerInterface::class)->flush();
        $pushes = [];

        foreach ($queue->getSent() as $envelope) {
            $push = $envelope->getMessage();
            self::assertInstanceOf(DeliverPush::class, $push);
            // The path carries the id of its `sent_push` row, a new one each time
            $pushes[] = implode(' | ', [$push->message->title, $push->message->body, (string) preg_replace('/pushed=[0-9a-f-]+/', 'pushed', $push->message->path), $push->message->threadId]);
        }

        return $pushes;
    }

    /**
     * How often the unit of work is written while the action runs.
     */
    private function savesOf(object $message): int
    {
        $listener = new class {
            public int $saves = 0;

            public function preFlush(): void
            {
                $this->saves++;
            }
        };
        $events = self::getContainer()->get(EntityManagerInterface::class)->getEventManager();
        $events->addEventListener([Events::preFlush], $listener);

        try {
            $this->leftBy(fn () => $this->messageBus->dispatch($message));
        } finally {
            $events->removeEventListener([Events::preFlush], $listener);
        }

        return $listener->saves;
    }
}
