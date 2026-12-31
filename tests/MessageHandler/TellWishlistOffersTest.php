<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\MessageHandler;

use Closure;
use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Clock\ClockInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\UnlistedOwnership;
use SpeedPuzzling\Web\Entity\UnlistedPuzzle;
use SpeedPuzzling\Web\Events\NotificationCreated;
use SpeedPuzzling\Web\Events\PuzzleListedForSale;
use SpeedPuzzling\Web\Message\AddUnlistedPuzzle;
use SpeedPuzzling\Web\Message\AnswerQuietNotice;
use SpeedPuzzling\Web\Message\DeliverPush;
use SpeedPuzzling\Web\Message\TellWishlistOffers;
use SpeedPuzzling\Web\MessageHandler\PushOnNotificationCreated;
use SpeedPuzzling\Web\MessageHandler\RecordListingInFeedWhenListed;
use SpeedPuzzling\Web\Query\GetNotifications;
use SpeedPuzzling\Web\Results\PlayerNotification;
use SpeedPuzzling\Web\Tests\BorrowSeeding;
use SpeedPuzzling\Web\Tests\PushPhoneSeeding;
use SpeedPuzzling\Web\Value\NotificationType;
use SpeedPuzzling\Web\Value\PushCategory;
use SpeedPuzzling\Web\Value\PushMessage;
use SpeedPuzzling\Web\Value\QuietNotice;
use SpeedPuzzling\Web\Value\Unlisted\UnlistedOwnershipKind;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\HandledStamp;
use Symfony\Component\Messenger\Transport\InMemory\InMemoryTransport;

/**
 * docs/features/quiet-notices.md "A puzzle from your wishlist". Now is 14:00 in Prague, where the reader lives.
 */
final class TellWishlistOffersTest extends KernelTestCase
{
    use BorrowSeeding;
    use PushPhoneSeeding;

    private MessageBusInterface $messageBus;
    private Connection $database;
    private InMemoryTransport $async;
    private string $reader;
    private string $seller;
    private string $puzzle;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->messageBus = self::getContainer()->get(MessageBusInterface::class);
        $this->database = self::getContainer()->get(Connection::class);
        $transport = self::getContainer()->get('messenger.transport.async');
        self::assertInstanceOf(InMemoryTransport::class, $transport);
        $this->async = $transport;

        $this->reader = $this->seedPlayer('Wendy Wisher');
        $this->seller = $this->seedPlayer('Sally Seller');
        $this->database->executeStatement("UPDATE player SET country = 'cz', timezone = 'Europe/Prague', locale = 'en' WHERE id IN (?, ?)", [$this->reader, $this->seller]);
        $this->puzzle = $this->wished('Harbour <b>lights</b>');
        self::seedPhone($this->reader);
        $this->answer(true);
        $this->later(minutes: 1);
    }

    public function testToldTenMinutesLaterWithWhatIsOffered(): void
    {
        $listing = $this->offer($this->puzzle);
        $this->run9MinutesLater();
        self::assertSame([], $this->said());

        $this->later(minutes: 2);
        self::assertSame(1, $this->tell());
        self::assertSame(['Harbour <b>lights</b> from your wishlist is for sale'], $this->said());
        self::assertSame(1, $this->unread());

        $pushes = $this->pushes();
        self::assertCount(1, $pushes);
        self::assertSame(['From your wishlist', 'Harbour <b>lights</b> from your wishlist is for sale'], [$pushes[0]->title, $pushes[0]->body]);
        self::assertSame(PushCategory::WishlistOffers, $pushes[0]->category);
        self::assertStringStartsWith('/en/marketplace/puzzle/' . $this->puzzle . '?', $pushes[0]->path);

        // The words are of now
        foreach (['swap' => 'is up for swap', 'both' => 'is for sale or swap', 'free' => 'is being given away for free'] as $type => $words) {
            $this->database->update('sell_swap_list_item', ['listing_type' => $type], ['id' => $listing]);
            self::assertStringEndsWith($words, $this->said()[0]);
        }

        // Once
        $this->later(minutes: 5);
        self::assertSame(0, $this->tell());
    }

    public function testSeveralAreOneLineAndOneNoteADay(): void
    {
        $this->offer($this->puzzle);
        $this->later(minutes: 11);
        $this->tell();
        self::assertCount(1, $this->pushes());

        // The same day, unread: on the line, without a word
        $this->offer($this->wished('Second'));
        $this->later(hours: 1);
        self::assertSame(1, $this->tell());
        self::assertSame(['2 new offers of puzzles from your wishlist'], $this->said());
        self::assertSame([], $this->pushes());
        self::assertSame(1, $this->unread());

        // Read: the next one waits for the morning
        $this->read();
        $this->offer($this->wished('Third'));
        $this->later(hours: 7);
        self::assertSame(0, $this->tell());
        // 7:45, then 8:15
        $this->later(hours: 9, minutes: 34);
        self::assertSame(0, $this->tell());
        $this->later(minutes: 30);
        self::assertSame(1, $this->tell());
        self::assertSame('Third from your wishlist is for sale', $this->said()[0]);
        self::assertCount(2, $this->said());
        self::assertCount(1, $this->pushes());

        // Still unread a day later: the same line again, with both
        $this->later(hours: 24);
        $this->offer($this->wished('Fourth'));
        $this->later(minutes: 11);
        self::assertSame(1, $this->tell());
        self::assertSame('2 new offers of puzzles from your wishlist', $this->said()[0]);
        self::assertCount(2, $this->said());
        $pushes = $this->pushes();
        self::assertCount(1, $pushes);
        self::assertStringStartsWith('/en/marketplace?onMyWishlist=1&', $pushes[0]->path);
    }

    /** The job runs every five minutes, also while nobody has switched this on */
    public function testWithNobodySwitchedOnItIsOneShortQuestion(): void
    {
        $this->offer($this->puzzle);
        $this->later(minutes: 11);
        $this->answer(false);

        $statements = self::getContainer()->get('doctrine.debug_data_holder');
        $statements->reset();
        self::assertSame(0, $this->tell());

        $asked = array_filter(array_column($statements->getData()['default'], 'sql'), static fn (mixed $sql): bool => is_string($sql) && preg_match('/^\s*(?:"?START TRANSACTION|"?COMMIT|SAVEPOINT|RELEASE)/i', $sql) !== 1);
        self::assertCount(1, $asked, implode("\n", $asked));
    }

    /**
     * The bell stands on every page of everybody: what a quiet notice asks is planned only for whoever has one unread
     */
    public function testTheBellAsksAboutOffersOnlyWithSuchALineUnread(): void
    {
        $this->database->insert('notification', ['id' => Uuid::uuid7()->toString(), 'player_id' => $this->reader, 'type' => NotificationType::ModeratorRoleGranted->value, 'notified_at' => '2026-01-01 00:00:00']);
        $listing = $this->offer($this->puzzle);
        $this->later(minutes: 11);
        self::assertSame([1, 1, 0], $this->bellAndItsStatements());

        self::assertSame(1, $this->tell());
        self::assertSame([2, 2, 1], $this->bellAndItsStatements());

        // Gone, and the other line still counts
        $this->database->update('sell_swap_list_item', ['reserved' => true], ['id' => $listing]);
        self::assertSame([1, 2, 1], $this->bellAndItsStatements());

        $this->read();
        self::assertSame([0, 1, 0], $this->bellAndItsStatements());
    }

    /**
     * @return array{int, int, int} the number, the statements it took, those of them that ask about offers
     */
    private function bellAndItsStatements(): array
    {
        $statements = self::getContainer()->get('doctrine.debug_data_holder');
        $statements->reset();
        $number = self::getContainer()->get(GetNotifications::class)->bellForReader($this->reader)->aboutYou;
        $asked = array_filter(array_column($statements->getData()['default'] ?? [], 'sql'), is_string(...));

        return [$number, count($asked), count(array_filter($asked, static fn (string $sql): bool => str_contains($sql, 'told_wishlist_offer')))];
    }

    public function testNobodyIsWokenUp(): void
    {
        // 21:30 in Prague, in the reader's Los Angeles it is noon
        $this->later(hours: 7, minutes: 29);
        $this->offer($this->puzzle);
        $this->later(minutes: 31);
        self::assertSame(0, $this->tell());

        $this->database->update('player', ['timezone' => 'America/Los_Angeles'], ['id' => $this->reader]);
        self::assertSame(1, $this->tell());
    }

    /**
     * @param Closure(self): mixed $change after it was offered
     */
    #[DataProvider('provideNotForThem')]
    #[DataProvider('provideNoNews')]
    public function testNotToldOf(Closure $change): void
    {
        $this->offer($this->puzzle);
        $this->later(minutes: 11);
        $change($this);
        self::assertSame(0, $this->tell());
        self::assertSame([], $this->said());
    }

    /**
     * What was true when they were told is asked again: by the push, the list and the number of the bell
     *
     * @param Closure(self): mixed $change
     */
    #[DataProvider('provideNotForThem')]
    public function testGoneOnceItIsNotForThemAnyMore(Closure $change): void
    {
        $this->offer($this->puzzle);
        $this->later(minutes: 11);
        self::assertSame(1, $this->tell());
        self::assertSame(1, $this->unread());

        $change($this);

        self::assertSame([], $this->said());
        self::assertSame(0, $this->unread());
        self::assertSame([], $this->pushes());
    }

    /**
     * @return iterable<string, array{Closure(self): mixed}>
     */
    public static function provideNotForThem(): iterable
    {
        yield 'reserved' => [static fn (self $test): mixed => $test->database->executeStatement('UPDATE sell_swap_list_item SET reserved = true WHERE player_id = ?', [$test->seller])];
        yield 'taken off the marketplace' => [static fn (self $test): mixed => $test->database->executeStatement('UPDATE sell_swap_list_item SET published_on_marketplace = false WHERE player_id = ?', [$test->seller])];
        yield 'sold or taken off the list' => [static fn (self $test): mixed => $test->database->executeStatement('DELETE FROM sell_swap_list_item WHERE player_id = ?', [$test->seller])];
        yield 'of somebody they block' => [static function (self $test): void {
            $test->block($test->reader, $test->seller);
        }];
        yield 'of somebody who blocks them' => [static function (self $test): void {
            $test->block($test->seller, $test->reader);
        }];
        yield 'of somebody banned from the marketplace' => [static fn (self $test): mixed => $test->database->executeStatement('UPDATE player SET marketplace_banned = true WHERE id = ?', [$test->seller])];
        yield 'of a puzzle kept secret' => [static fn (self $test): mixed => $test->database->executeStatement("UPDATE puzzle SET hide_until = '2027-05-01 00:00:00' WHERE id = ?", [$test->puzzle])];
        yield 'out of reach' => [static fn (self $test): mixed => $test->database->executeStatement("UPDATE player SET country = 'us' WHERE id = ?", [$test->seller])];
        yield 'not wished for any more' => [static fn (self $test): mixed => $test->database->executeStatement('DELETE FROM wish_list_item WHERE player_id = ?', [$test->reader])];
    }

    /**
     * @return iterable<string, array{Closure(self): mixed}>
     */
    public static function provideNoNews(): iterable
    {
        yield 'after a no' => [static function (self $test): void {
            $test->answer(false);
        }];
        yield 'before the yes' => [static function (self $test): void {
            $test->answer(false);
            $test->answer(true);
        }];
        yield 'older than the wish' => [static fn (self $test): mixed => $test->database->executeStatement("UPDATE wish_list_item SET added_at = '2026-10-14 12:05:00' WHERE player_id = ?", [$test->reader])];
        yield 'offered long ago, before the job ran again' => [static function (self $test): void {
            $test->later(hours: 8 * 24);
        }];
    }

    public function testNeverTheirOwn(): void
    {
        $this->seedWished($this->seller, $this->puzzle);
        $this->database->executeStatement("UPDATE wish_list_item SET added_at = '2026-10-01 12:00:00' WHERE player_id = ?", [$this->seller]);
        $this->messageBus->dispatch(new AnswerQuietNotice($this->seller, QuietNotice::WishlistOffers, true));
        $this->later(minutes: 1);
        $this->offer($this->puzzle);
        $this->later(minutes: 11);

        self::assertSame(1, $this->tell());
        self::assertCount(1, $this->said());
    }

    /**
     * A puzzle kept for its player alone is no puzzle of the catalogue (docs/features/data-import/unlisted-puzzles.md): a wish for
     * one is nothing the marketplace knows of, also when an offer has the same name and barcode.
     */
    public function testAWishForAnUnlistedPuzzleIsNoWishHere(): void
    {
        $offered = $this->wished('Kept for me alone');
        $this->database->executeStatement('DELETE FROM wish_list_item WHERE player_id = ? AND puzzle_id = ?', [$this->reader, $offered]);
        $this->database->update('puzzle', ['ean' => '4005556000123'], ['id' => $offered]);
        $unlisted = Uuid::uuid7();
        $this->messageBus->dispatch(new AddUnlistedPuzzle($unlisted, $this->reader, 'Kept for me alone', 500, eans: ['4005556000123']));
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $kept = $entityManager->find(UnlistedPuzzle::class, $unlisted);
        self::assertNotNull($kept);
        $entityManager->persist(new UnlistedOwnership(Uuid::uuid7(), $kept, $kept->player, UnlistedOwnershipKind::WishList, null, null, null, new DateTimeImmutable('2026-01-01')));
        $entityManager->flush();

        $this->offer($offered);
        $this->later(minutes: 11);

        self::assertSame(0, $this->tell());
        self::assertSame([], $this->said());

        // The same offer is told once the puzzle of the catalogue itself is wished for
        $this->seedWished($this->reader, $offered);
        $this->database->executeStatement("UPDATE wish_list_item SET added_at = '2026-10-01 12:00:00' WHERE puzzle_id = ?", [$offered]);
        self::assertSame(1, $this->tell());
    }

    public function testWithinReach(): void
    {
        $this->database->executeStatement("UPDATE player SET country = 'us' WHERE id = ?", [$this->seller]);
        $this->offer($this->puzzle, shipsTo: ['de', 'cz']);
        $this->later(minutes: 11);
        self::assertSame(1, $this->tell());

        // Nobody knows where they live: told of all
        $other = $this->wished('Second');
        $this->offer($other);
        $this->later(minutes: 11);
        self::assertSame(0, $this->tell());
        $this->database->executeStatement('UPDATE player SET country = NULL WHERE id = ?', [$this->reader]);
        self::assertSame(1, $this->tell());
    }

    public function testThePuzzleOfAPrivateSellerNamesNobody(): void
    {
        $this->database->executeStatement('UPDATE player SET is_private = true WHERE id = ?', [$this->seller]);
        $this->offer($this->puzzle);
        $this->later(minutes: 11);
        $this->tell();

        self::assertCount(1, $this->said());
        self::assertStringNotContainsString('Sally', $this->said()[0] . $this->pushes()[0]->body);
    }

    public function testAnEditOrAnOfferPutBackIsNoNews(): void
    {
        $listing = $this->offer($this->puzzle);
        $this->later(minutes: 11);
        self::assertSame(1, $this->tell());
        $this->read();
        $this->later(hours: 26);

        // Taken down and put back, then taken off the list and offered anew
        $this->listed($listing);
        $this->later(minutes: 11);
        self::assertSame(0, $this->tell());
        $this->database->delete('sell_swap_list_item', ['id' => $listing]);
        $this->offer($this->puzzle);
        $this->later(minutes: 11);
        self::assertSame(0, $this->tell());

        // Somebody else's is
        $other = $this->seedPlayer('Other seller');
        $this->database->executeStatement("UPDATE player SET country = 'cz' WHERE id = ?", [$other]);
        $this->offer($this->puzzle, $other);
        $this->later(minutes: 11);
        self::assertSame(1, $this->tell());
    }

    public function testABoxWithAPuzzleOfAWishlistCollection(): void
    {
        $first = $this->seedPuzzle(500, 'First of the box');
        $wished = $this->seedPuzzle(1000, 'Second of the box');
        $collection = $this->seedCustomCollection($this->reader, false);
        $this->database->update('collection', ['type' => 'wishlist'], ['id' => $collection]);
        $this->seedOwned($this->reader, $wished, $collection);

        $listing = $this->offer($first, box: 'Two harbours');
        $this->database->insert('sell_swap_list_item_box_puzzle', ['id' => Uuid::uuid7()->toString(), 'listing_id' => $listing, 'puzzle_id' => $wished, 'position' => 1]);
        $this->later(minutes: 11);

        self::assertSame(1, $this->tell());
        self::assertSame(['Two harbours from your wishlist is for sale'], $this->said());
        self::assertStringStartsWith('/en/marketplace/puzzle/' . $wished . '?', $this->pushes()[0]->path);

        // Found by nobody through a puzzle that is not out yet
        $this->database->executeStatement("UPDATE puzzle SET hide_image_until = '2027-05-01 00:00:00' WHERE id = ?", [$wished]);
        self::assertSame([], $this->said());
    }

    private function wished(string $name): string
    {
        $puzzle = $this->seedPuzzle(500, $name);
        $this->seedWished($this->reader, $puzzle);
        $this->database->executeStatement("UPDATE wish_list_item SET added_at = '2026-10-01 12:00:00' WHERE puzzle_id = ?", [$puzzle]);

        return $puzzle;
    }

    /**
     * @param list<string> $shipsTo
     */
    private function offer(string $puzzleId, null|string $seller = null, array $shipsTo = [], null|string $box = null): string
    {
        $listing = $this->seedListing($seller ?? $this->seller, $puzzleId, shipsTo: $shipsTo);
        $this->database->update('sell_swap_list_item', [
            'added_at' => self::getContainer()->get(ClockInterface::class)->now()->format('Y-m-d H:i:s'),
            'box_name' => $box,
            'box_puzzles_count' => $box === null ? null : 2,
        ], ['id' => $listing]);
        $this->listed($listing);

        return $listing;
    }

    private function listed(string $listing): void
    {
        self::getContainer()->get(RecordListingInFeedWhenListed::class)(new PuzzleListedForSale(Uuid::fromString($listing)));
        self::getContainer()->get(EntityManagerInterface::class)->flush();
        self::getContainer()->get(EntityManagerInterface::class)->clear();
    }

    private function block(string $blocker, string $blocked): void
    {
        $this->seedBlock($blocker, $blocked);
    }

    private function answer(bool $isOn): void
    {
        $this->messageBus->dispatch(new AnswerQuietNotice($this->reader, QuietNotice::WishlistOffers, $isOn));
    }

    private function later(int $hours = 0, int $minutes = 0): void
    {
        self::getContainer()->get(ClockInterface::class)->sleep($hours * 3600 + $minutes * 60);
    }

    private function run9MinutesLater(): void
    {
        $this->later(minutes: 9);
        self::assertSame(0, $this->tell());
    }

    private function tell(): int
    {
        self::getContainer()->get(EntityManagerInterface::class)->clear();
        $handled = $this->messageBus->dispatch(new TellWishlistOffers())->last(HandledStamp::class);
        $told = $handled?->getResult();
        self::assertIsInt($told);

        return $told;
    }

    private function read(): void
    {
        $this->database->executeStatement('UPDATE notification SET read_at = notified_at WHERE player_id = ?', [$this->reader]);
    }

    private function unread(): int
    {
        $unread = self::getContainer()->get(GetNotifications::class)->countUnreadForPlayer($this->reader);
        self::assertSame($unread, self::getContainer()->get(GetNotifications::class)->bellForReader($this->reader)->aboutYou);

        return $unread;
    }

    /**
     * What goes to the phone for everything created since the last time
     *
     * @return list<PushMessage>
     */
    private function pushes(): array
    {
        $created = array_filter(array_map(static fn (Envelope $envelope): object => $envelope->getMessage(), $this->async->getSent()), static fn (object $message): bool => $message instanceof NotificationCreated);
        $this->async->reset();

        foreach ($created as $event) {
            self::getContainer()->get(PushOnNotificationCreated::class)($event);
        }

        $pushes = array_map(static fn (Envelope $envelope): object => $envelope->getMessage(), $this->async->getSent());
        $this->async->reset();

        return array_values(array_map(static fn (DeliverPush $push): PushMessage => $push->message, array_filter($pushes, static fn (object $message): bool => $message instanceof DeliverPush)));
    }

    /**
     * @return list<string> the sentences of the bell
     */
    private function said(): array
    {
        self::getContainer()->get(RequestStack::class)->push(Request::create('/en/notifications'));
        $lines = array_filter(
            self::getContainer()->get(GetNotifications::class)->forPlayer($this->reader, 50),
            static fn (PlayerNotification $line): bool => $line->notificationType === NotificationType::WishlistOffers,
        );

        return array_values(array_map(function (PlayerNotification $line): string {
            $row = new Crawler(self::getContainer()->get('twig')->render('notifications/_event.html.twig', ['notification' => $line, 'position' => 1, 'is_new' => false, 'social' => null]));

            return $row->filter('.ntf-sentence')->text();
        }, $lines));
    }
}
