<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller\Collections;

use Doctrine\DBAL\Connection;
use SpeedPuzzling\Web\Tests\DataFixtures\CollectionFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\TestClock;
use SpeedPuzzling\Web\Tests\TestingLogin;
use SpeedPuzzling\Web\Value\PuzzleSelection;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;

/**
 * Every ticked puzzle arrives, however many (docs/features/collections/bulk-actions.md): PHP reads the first 1,000 fields
 * of a form and drops the rest without a word. The test browser hands its fields over as they are, so every body here goes
 * through PHP's own reading first (body()).
 */
final class WholeSelectionArrivesTest extends WebTestCase
{
    private const int MANY = 1600;
    private const string PLAYER = PlayerFixture::PLAYER_WITH_STRIPE;
    private const string FROM = CollectionFixture::COLLECTION_PUBLIC;
    private const string TO = CollectionFixture::COLLECTION_STRIPE_TREFL;
    private const array FRAME = ['HTTP_TURBO_FRAME' => 'modal-frame', 'HTTP_ORIGIN' => 'http://localhost'];

    public function testALongListIsMovedCopiedAndRemovedWhole(): void
    {
        $browser = $this->member();
        $ids = $this->manyPuzzles('collection_item', ', collection_id', ", '" . self::FROM . "'");
        $target = ['collection_puzzle_action_form[collection]' => self::TO, 'collection_puzzle_action_form[collectionVisibility]' => 'private'];

        $this->throughTheWindow($browser, '/en/collections/' . self::FROM . '/selected/move', $ids, $target);
        self::assertSame([0, self::MANY], [$this->countIn(self::FROM), $this->countIn(self::TO)]);

        $target['collection_puzzle_action_form[collection]'] = self::FROM;
        $this->throughTheWindow($browser, '/en/collections/' . self::TO . '/selected/copy', $ids, $target);
        self::assertSame([self::MANY, self::MANY], [$this->countIn(self::FROM), $this->countIn(self::TO)]);

        $this->throughTheWindow($browser, '/en/collections/' . self::TO . '/selected/remove', $ids);
        self::assertSame([self::MANY, 0], [$this->countIn(self::FROM), $this->countIn(self::TO)]);
    }

    public function testTheWindowsOfEveryActionCarryTheWholeSelectionOn(): void
    {
        $browser = $this->member();
        $ids = $this->manyPuzzles('wish_list_item');
        $here = '/en/collections/' . self::FROM . '/selected/';

        // The ones that ask or let choose first: what they carry on is what will be changed
        $whole = [
            $here . 'move', $here . 'copy', $here . 'remove', '/en/my-lists/wishlist/selected/remove', '/en/my-lists/unsolved/selected/remove',
            '/en/my-lists/wishlist/selected/add-to-collection', '/en/my-lists/unsolved/selected/add-to-collection',
        ];
        $whole[] = '/en/my-lists/lend-borrow/selected/return';
        $listings = ['/en/my-lists/sell-swap/selected/remove', '/en/my-lists/sell-swap/selected/sold'];

        foreach ([...$whole, ...$listings] as $address) {
            $sent = in_array($address, $whole, true) ? $ids : array_slice($ids, 0, PuzzleSelection::MAX_LISTINGS);
            $window = $browser->request('POST', $address, self::body(['_token' => 'csrf-token', PuzzleSelection::FIELD => implode(',', $sent)]), server: self::FRAME);

            self::assertResponseIsSuccessful($address);
            self::assertSame($sent, self::carried($window), $address);
        }

        $this->throughTheWindow($browser, '/en/my-lists/wishlist/selected/add-to-collection', $ids, [
            'collection_puzzle_action_form[collection]' => self::TO,
            'collection_puzzle_action_form[collectionVisibility]' => 'private',
        ]);
        self::assertSame(self::MANY, $this->countIn(self::TO));

        $this->throughTheWindow($browser, '/en/my-lists/wishlist/selected/remove', $ids);
        self::assertSame(0, $this->invented('wish_list_item'));
    }

    public function testMoreThanOneRequestChangesIsSaidBeforeAnythingIsChanged(): void
    {
        $browser = $this->member();
        $before = $this->countAll();
        $whole = 'At most ' . PuzzleSelection::MAX_PUZZLES . ' puzzles';
        $loans = 'At most ' . PuzzleSelection::MAX_LOANS . ' puzzles';
        $listings = 'At most ' . PuzzleSelection::MAX_LISTINGS . ' puzzles';
        $most = [$whole => PuzzleSelection::MAX_PUZZLES, $loans => PuzzleSelection::MAX_LOANS, $listings => PuzzleSelection::MAX_LISTINGS];
        $here = '/en/collections/' . self::FROM . '/selected/';

        $addresses = [
            $here . 'move' => $whole, $here . 'remove' => $whole, $here . 'set-field' => $whole, $here . 'mark-solved' => $whole,
            '/en/my-lists/wishlist/selected/remove' => $whole, '/en/my-lists/unsolved/selected/remove' => $whole,
            '/en/my-lists/unsolved/selected/mark-solved' => $whole, '/en/selected-puzzles/add-to-event' => $whole, '/en/borrow-requests/ask' => $whole,
            $here . 'copy' => $whole, '/en/my-lists/wishlist/selected/add-to-collection' => $whole, $here . 'lend' => $loans, '/en/my-lists/unsolved/selected/lend' => $loans,
            '/en/my-lists/sell-swap/selected/remove' => $listings,
            '/en/my-lists/sell-swap/selected/sold' => $listings, '/en/my-lists/sell-swap/selected/reserve' => $listings,
            '/en/my-lists/sell-swap/selected/unreserve' => $listings, '/en/my-lists/lend-borrow/selected/return' => $loans,
        ];

        foreach ($addresses as $address => $said) {
            $tooMany = self::ids($most[$said] + 1);
            $window = $browser->request('POST', $address, self::body(['_token' => 'csrf-token', 'confirm' => '1', PuzzleSelection::FIELD => $tooMany]), server: self::FRAME);

            self::assertResponseStatusCodeSame(422, $address);
            $words = $window->filter('turbo-frame#modal-frame [data-testid="selection-too-many"]')->text();
            self::assertStringContainsString($said, $words, $address);
            self::assertStringContainsString('Nothing was changed', $words, $address);
        }

        // The shelf labels open in a tab of their own
        $browser->request('POST', '/en/collection/' . self::FROM . '/labels', self::body([PuzzleSelection::FIELD => self::ids(PuzzleSelection::MAX_PUZZLES + 1)]), server: ['HTTP_ORIGIN' => 'http://localhost']);
        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('h1', 'Too many at once');

        // A page opened before: a field per puzzle, of which PHP may have dropped some
        $old = self::body(['_token' => 'csrf-token', 'confirm' => '1', 'puzzleIds' => array_map(self::id(...), range(1, 950))]);
        $browser->request('POST', $here . 'remove', $old, server: self::FRAME);
        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('[data-testid="selection-too-many"]', 'At most 900 puzzles');

        self::assertSame($before, $this->countAll());
    }

    public function testNoFormSendsAFieldPerPuzzle(): void
    {
        $root = dirname(__DIR__, 3);

        foreach (['templates', 'assets'] as $folder) {
            foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root . '/' . $folder, \FilesystemIterator::SKIP_DOTS)) as $file) {
                if ($file instanceof \SplFileInfo && in_array($file->getExtension(), ['twig', 'js'], true)) {
                    self::assertStringNotContainsString('puzzleIds[]', (string) file_get_contents($file->getPathname()), $file->getPathname());
                }
            }
        }
    }

    private function member(): KernelBrowser
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, self::PLAYER);

        return $browser;
    }

    /**
     * The bar opens the window, the window's own form is sent back.
     *
     * @param list<string> $ids
     * @param array<string, string> $chosen
     */
    private function throughTheWindow(KernelBrowser $browser, string $address, array $ids, array $chosen = []): void
    {
        $window = $browser->request('POST', $address, self::body(['_token' => 'csrf-token', PuzzleSelection::FIELD => implode(',', $ids)]), server: self::FRAME);
        self::assertResponseIsSuccessful($address);

        $fields = $window->filter('turbo-frame#modal-frame form')->form()->getValues();
        $browser->request('POST', $address, self::body([...$fields, '_token' => 'csrf-token', ...$chosen]), server: self::FRAME);
        self::assertResponseIsSuccessful($address);
    }

    /**
     * The fields as PHP hands them to a page: no more than `max_input_vars`.
     *
     * @param array<mixed> $fields
     *
     * @return array<mixed>
     */
    private static function body(array $fields): array
    {
        @parse_str(http_build_query($fields), $read);

        return $read;
    }

    /**
     * @return list<string>
     */
    private static function carried(Crawler $window): array
    {
        return explode(',', (string) $window->filter('form input[name="' . PuzzleSelection::FIELD . '"]')->attr('value'));
    }

    private static function ids(int $count): string
    {
        return implode(',', array_map(self::id(...), range(1, $count)));
    }

    private static function id(int $number): string
    {
        return sprintf('018d9999-0000-7000-8000-%012d', $number);
    }

    /**
     * Invented puzzles on one of the player's lists.
     *
     * @return list<string>
     */
    private function manyPuzzles(string $table, string $column = '', string $value = ''): array
    {
        $database = self::getContainer()->get(Connection::class);
        $database->executeStatement(
            "INSERT INTO puzzle (id, name, pieces_count, approved, is_available)
             SELECT ('018d9999-0000-7000-8000-' || lpad(n::text, 12, '0'))::uuid, 'Invented ' || n, 500, true, false FROM generate_series(1, :count) n",
            ['count' => self::MANY],
        );
        $database->executeStatement(
            "INSERT INTO {$table} (id, player_id, puzzle_id, added_at{$column})
             SELECT gen_uuid_v7(), :player, id, " . TestClock::SQL_NOW . "{$value} FROM puzzle WHERE id::text LIKE '018d9999-%'",
            ['player' => self::PLAYER],
        );

        return array_map(self::id(...), range(1, self::MANY));
    }

    private function countIn(string $collectionId): int
    {
        return $this->invented('collection_item', " AND collection_id = '{$collectionId}'");
    }

    private function invented(string $table, string $and = ''): int
    {
        $count = self::getContainer()->get(Connection::class)->fetchOne("SELECT count(*) FROM {$table} WHERE puzzle_id::text LIKE '018d9999-%'{$and}");

        return is_numeric($count) ? (int) $count : -1;
    }

    private function countAll(): int
    {
        $count = self::getContainer()->get(Connection::class)->fetchOne('SELECT (SELECT count(*) FROM collection_item) + (SELECT count(*) FROM lent_puzzle) + (SELECT count(*) FROM puzzle_solving_time)');

        return is_numeric($count) ? (int) $count : -1;
    }
}
