<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller;

use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\DataProvider;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Tests\DataFixtures\CollectionFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\LentPuzzleFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\OrganizationFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleFixture;
use SpeedPuzzling\Web\Tests\TestClock;
use SpeedPuzzling\Web\Tests\TestingLogin;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;

/**
 * Whom a player's loans name to whoever looks (docs/features/collections/loan-names.md): everybody to the player themselves; to
 * others nobody while the lending list is private, and on a public one only players they may see. Private players and blocks:
 * PrivateProfileCanaryTest and BlocklistCanaryTest.
 */
final class LoanNamesTest extends WebTestCase
{
    private const string OWNER = PlayerFixture::PLAYER_WITH_STRIPE;
    private const string COLLECTION = '/en/collection/' . CollectionFixture::COLLECTION_PUBLIC;
    private const string LENDING_LIST = '/en/lend-borrow-list/' . self::OWNER;

    private const string TO_A_PLAYER = PuzzleFixture::PUZZLE_1000_03;
    private const string TO_A_TYPED_NAME = PuzzleFixture::PUZZLE_1000_05;
    private const string FROM_A_PLAYER = PuzzleFixture::PUZZLE_300;
    private const array PUZZLES = [self::TO_A_PLAYER, self::TO_A_TYPED_NAME, self::FROM_A_PLAYER];

    private const array NOTES = [
        LentPuzzleFixture::LENT_04 => 'Corner is bent',
        LentPuzzleFixture::LENT_02 => 'Bag two is open',
        LentPuzzleFixture::LENT_06 => 'Back by spring',
    ];

    private const array EVERYBODY = ['Lent to Michael Johnson', 'Lent to Jane Doe', 'From John Doe'];
    private const array PLAYERS = ['Lent to Michael Johnson', 'Lent', 'From John Doe'];
    private const array NOBODY = ['Lent', 'Lent', 'Borrowed'];

    /**
     * @param null|string $viewer null = a guest
     * @param list<string> $whilePrivate
     * @param list<string> $whilePublic
     */
    #[DataProvider('provideViewers')]
    public function testTheRowsNamePeopleOnlyToWhomTheLendingListIsOpen(null|string $viewer, array $whilePrivate, array $whilePublic): void
    {
        $browser = $this->scene();

        if ($viewer !== null) {
            TestingLogin::asPlayer($browser, $viewer);
        }

        foreach (['private' => $whilePrivate, 'public' => $whilePublic] as $visibility => $labels) {
            $this->database()->update('player', ['lend_borrow_list_visibility' => $visibility], ['id' => self::OWNER]);

            foreach ([self::COLLECTION, '/en/unsolved-puzzles/' . self::OWNER] as $url) {
                self::assertSame($labels, $this->labels($browser->request('GET', $url)), "{$url}, the lending list {$visibility}");
            }

            $list = '/en/collection-list/' . CollectionFixture::COLLECTION_PUBLIC;
            $rows = $browser->request('GET', $list . '/rows?ids=' . implode(',', self::PUZZLES));
            self::assertSame($labels, $this->labels($rows), "The rows asked for later, the lending list {$visibility}");

            // What the search of a big list is given: exactly the people its rows name to this viewer
            foreach ([$list, '/en/unsolved-puzzles-list/' . self::OWNER] as $answers) {
                $browser->request('GET', $answers . '/data.json');
                self::assertResponseIsSuccessful();
                $data = mb_strtolower((string) $browser->getResponse()->getContent());
                self::assertStringContainsString(self::TO_A_PLAYER, $data);

                foreach (['Michael Johnson', 'Jane Doe', 'John Doe'] as $name) {
                    self::assertSame(str_contains(implode("\n", $labels), $name), str_contains($data, mb_strtolower($name)), "{$name} in {$answers}, the lending list {$visibility}");
                }
            }
        }

        self::assertSame($whilePublic, $this->labels($browser->request('GET', self::LENDING_LIST)));
    }

    /**
     * @return iterable<string, array{null|string, list<string>, list<string>}>
     */
    public static function provideViewers(): iterable
    {
        yield 'guest' => [null, self::NOBODY, self::PLAYERS];
        yield 'player without a membership' => [PlayerFixture::PLAYER_REGULAR, self::NOBODY, self::PLAYERS];
        yield 'member' => [PlayerFixture::PLAYER_ADMIN, self::NOBODY, self::PLAYERS];
        yield 'the owner' => [self::OWNER, self::EVERYBODY, self::EVERYBODY];
    }

    public function testAPersonTheCollectionIsSharedWithReadsNoMoreThanAnybodyElse(): void
    {
        $browser = $this->scene();
        $this->database()->update('collection', ['visibility' => 'shared'], ['id' => CollectionFixture::COLLECTION_PUBLIC]);
        $this->database()->executeStatement(
            'INSERT INTO collection_viewer (id, owner_id, collection_id, viewer_id, added_at) VALUES (:id, :owner, :collection, :viewer, ' . TestClock::SQL_NOW . ')',
            ['id' => Uuid::uuid7()->toString(), 'owner' => self::OWNER, 'collection' => CollectionFixture::COLLECTION_PUBLIC, 'viewer' => PlayerFixture::PLAYER_REGULAR],
        );
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);

        self::assertSame(self::NOBODY, $this->labels($browser->request('GET', self::COLLECTION)));

        $this->database()->update('player', ['lend_borrow_list_visibility' => 'public'], ['id' => self::OWNER]);
        self::assertSame(self::PLAYERS, $this->labels($browser->request('GET', self::COLLECTION)));
    }

    public function testSolvedPuzzlesNamePeopleByTheSameRule(): void
    {
        $browser = $this->scene();
        $label = fn (): string => $this->label($browser->request('GET', '/en/solved-puzzles/' . self::OWNER), PuzzleFixture::PUZZLE_2000);

        self::assertSame('Lent', $label());
        $this->database()->update('player', ['lend_borrow_list_visibility' => 'public'], ['id' => self::OWNER]);
        self::assertSame('Lent to John Doe', $label());

        $this->database()->update('player', ['lend_borrow_list_visibility' => 'private'], ['id' => self::OWNER]);
        TestingLogin::asPlayer($browser, self::OWNER);
        self::assertSame('Lent to John Doe', $label());
    }

    /**
     * A club is named like a player: on a public lending list, and only one that is public itself
     */
    public function testAClubThatLentThePuzzleIsNamedWhileItIsPublic(): void
    {
        $browser = $this->scene();
        $this->database()->update('player', ['lend_borrow_list_visibility' => 'public'], ['id' => self::OWNER]);
        $this->database()->update('lent_puzzle', ['owner_player_id' => null, 'organization_id' => OrganizationFixture::ORGANIZATION_RIVERBEND], ['id' => LentPuzzleFixture::LENT_06]);
        $club = OrganizationFixture::ORGANIZATION_RIVERBEND_NAME;

        foreach ([self::COLLECTION, self::LENDING_LIST] as $url) {
            self::assertSame('From ' . $club, $this->label($browser->request('GET', $url), self::FROM_A_PLAYER), $url);
        }

        $this->database()->executeStatement('UPDATE organization SET is_draft = true WHERE id = :id', ['id' => OrganizationFixture::ORGANIZATION_RIVERBEND]);

        foreach ([self::COLLECTION, self::LENDING_LIST] as $url) {
            self::assertSame('Borrowed', $this->label($browser->request('GET', $url), self::FROM_A_PLAYER), $url);
        }

        TestingLogin::asPlayer($browser, self::OWNER);
        self::assertSame('From ' . $club, $this->label($browser->request('GET', self::COLLECTION), self::FROM_A_PLAYER));
    }

    /**
     * The note stands on the lending list only: every note for the player whose list it is, for anybody else the one of a loan of their own
     *
     * @param list<string> $read
     */
    #[DataProvider('provideReadersOfNotes')]
    public function testANoteIsReadByTheTwoOfTheLoan(null|string $viewer, array $read): void
    {
        $browser = $this->scene();
        $this->database()->update('player', ['lend_borrow_list_visibility' => 'public'], ['id' => self::OWNER]);

        foreach (self::NOTES as $loanId => $note) {
            $this->database()->update('lent_puzzle', ['notes' => $note], ['id' => $loanId]);
        }

        if ($viewer !== null) {
            TestingLogin::asPlayer($browser, $viewer);
        }

        $page = $browser->request('GET', self::LENDING_LIST);
        self::assertSame(self::PLAYERS[0], $this->label($page, self::TO_A_PLAYER));
        $html = $page->html();
        self::assertSame($read, array_values(array_filter(self::NOTES, static fn (string $note): bool => str_contains($html, $note))));
    }

    /**
     * @return iterable<string, array{null|string, list<string>}>
     */
    public static function provideReadersOfNotes(): iterable
    {
        yield 'guest' => [null, []];
        yield 'a player with no part in any of them' => [PlayerFixture::PLAYER_ADMIN, []];
        yield 'the player it is lent to' => [PlayerFixture::PLAYER_WITH_FAVORITES, ['Corner is bent']];
        yield 'the player it is borrowed from' => [PlayerFixture::PLAYER_REGULAR, ['Back by spring']];
        yield 'the owner' => [self::OWNER, ['Corner is bent', 'Bag two is open', 'Back by spring']];
    }

    /**
     * @return list<string>
     */
    private function labels(Crawler $page): array
    {
        self::assertResponseIsSuccessful();

        return array_map(fn (string $puzzleId): string => $this->label($page, $puzzleId), self::PUZZLES);
    }

    private function label(Crawler $page, string $puzzleId): string
    {
        $labels = array_values(array_unique(array_filter(
            $page->filter('[data-puzzle-id="' . $puzzleId . '"] .label-pill')->each(static fn (Crawler $label): string => $label->text()),
            static fn (string $text): bool => preg_match('~^(Lent|From|Borrowed)\b~', $text) === 1,
        )));
        self::assertCount(1, $labels, $puzzleId);

        return $labels[0];
    }

    /**
     * Three puzzles of a public collection: lent to a player, lent to a name typed by hand, and borrowed from a player
     */
    private function scene(): KernelBrowser
    {
        $browser = self::createClient();
        $database = $this->database();
        $database->update('player', ['unsolved_puzzles_visibility' => 'public', 'solved_puzzles_visibility' => 'public', 'lend_borrow_list_visibility' => 'private'], ['id' => self::OWNER]);
        $database->update('lent_puzzle', ['puzzle_id' => self::TO_A_PLAYER], ['id' => LentPuzzleFixture::LENT_04]);
        $database->update('lent_puzzle', ['puzzle_id' => self::TO_A_TYPED_NAME], ['id' => LentPuzzleFixture::LENT_02]);
        $database->update('lent_puzzle', ['puzzle_id' => self::FROM_A_PLAYER], ['id' => LentPuzzleFixture::LENT_06]);

        return $browser;
    }

    private function database(): Connection
    {
        return self::getContainer()->get(Connection::class);
    }
}
