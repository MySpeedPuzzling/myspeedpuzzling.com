<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller;

use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\Override;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleFixture;
use SpeedPuzzling\Web\Tests\RowMenus;
use SpeedPuzzling\Web\Tests\TestClock;
use SpeedPuzzling\Web\Tests\TestingLogin;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;

/**
 * "Unsolved puzzles" shows what is borrowed and what is one's own. A puzzle that is both - the friend's copy came for a pair race -
 * has two rows there: each is a row of its own, and what is done to one leaves the other where it is.
 */
final class UnsolvedBorrowedAndOwnedTest extends WebTestCase
{
    private const string PLAYER = PlayerFixture::PLAYER_WITH_STRIPE;
    // Lent to the player by a friend, not solved (LentPuzzleFixture)
    private const string BOTH = PuzzleFixture::PUZZLE_3000;
    private const string PAGE = '/en/unsolved-puzzles/' . self::PLAYER;

    private KernelBrowser $browser;
    private Connection $database;

    #[Override]
    protected function setUp(): void
    {
        $this->browser = self::createClient();
        $this->browser->disableReboot();
        $this->database = self::getContainer()->get(Connection::class);
        TestingLogin::asPlayer($this->browser, self::PLAYER);
        $this->database->executeStatement(
            'INSERT INTO collection_item (id, player_id, puzzle_id, collection_id, added_at) SELECT :id, :player, :puzzle, NULL, ' . TestClock::SQL_NOW . ' WHERE NOT EXISTS (SELECT 1 FROM collection_item WHERE player_id = :player AND puzzle_id = :puzzle AND collection_id IS NULL)',
            ['id' => Uuid::uuid7()->toString(), 'player' => self::PLAYER, 'puzzle' => self::BOTH],
        );
        self::getContainer()->get(EntityManagerInterface::class)->clear();
    }

    public function testEachHasARowOfItsOwn(): void
    {
        $page = $this->browser->request('GET', self::PAGE);
        $ids = $page->filter('[data-collection-filter-target="item"]')->extract(['id']);

        self::assertCount(2, $page->filter('[data-collection-filter-target="item"][data-puzzle-id="' . self::BOTH . '"]'));
        self::assertSame(array_values(array_unique($ids)), $ids, 'No two rows with one id');
    }

    public function testTheBorrowedOneIsReturned(): void
    {
        [$borrowed, $own] = $this->rows();
        $page = RowMenus::opened($this->browser->request('GET', self::PAGE));
        $rows = $page->filter('[data-collection-filter-target="item"]')->count();
        $answer = $this->send($page->filter("#{$borrowed}")->first()->filter('form[action*="/return-puzzle/"]')->first());

        self::assertSame([$borrowed], $this->leaving($answer));
        self::assertGreaterThan(0, $page->filter("#{$own} form[action*=\"/return-puzzle/\"]")->count(), 'Control: before, the own one offers the return as well');
        self::assertCount(1, $answer->filter("turbo-stream[action=\"replace\"][target=\"{$own}\"]"));
        self::assertCount(0, $answer->filter("turbo-stream[action=\"replace\"][target=\"{$own}\"] form[action*=\"/return-puzzle/\"]"), 'The own one says no more that it is borrowed');
        self::assertStringStartsWith((string) ($rows - 1) . ' ', trim($answer->filter('turbo-stream[target="unsolved-count"]')->text()));
        self::assertSame([$own], $this->rows(), 'What a fresh page shows');
    }

    public function testOnesOwnIsRemoved(): void
    {
        [$borrowed, $own] = $this->rows();
        $page = RowMenus::opened($this->browser->request('GET', self::PAGE));
        $rows = $page->filter('[data-collection-filter-target="item"]')->count();
        $answer = $this->send($page->filter("#{$own}")->last()->filter('form[action$="/remove-at-once"]')->first());

        self::assertSame([$own], $this->leaving($answer));
        self::assertCount(0, $answer->filter("turbo-stream[action=\"replace\"][target=\"{$borrowed}\"] form[action$=\"/remove-at-once\"]"));
        self::assertCount(1, $answer->filter("turbo-stream[action=\"replace\"][target=\"{$borrowed}\"]"), 'The borrowed one says no more that it is in the collection');
        self::assertStringStartsWith((string) ($rows - 1) . ' ', trim($answer->filter('turbo-stream[target="unsolved-count"]')->text()));

        $back = $this->send($answer->filter('form[action$="/remove-at-once/undo"]'));
        self::assertCount(1, $back->filter("turbo-stream[action=\"put_back\"][target=\"{$own}\"]"));
        self::assertStringStartsWith("{$rows} ", trim($back->filter('turbo-stream[target="unsolved-count"]')->text()));
        self::assertSame([$borrowed, $own], $this->rows());
    }

    /**
     * Only borrowed: whatever is done with the puzzle, its row says it - and Remove or Return never look for it under another name
     */
    public function testABorrowedRowAloneIsDrawnAnewToo(): void
    {
        $this->database->delete('collection_item', ['player_id' => self::PLAYER, 'puzzle_id' => self::BOTH]);
        self::getContainer()->get(EntityManagerInterface::class)->clear();
        [$borrowed] = $this->rows();
        self::assertNotSame('library-unsolved-' . self::BOTH, $borrowed);

        $this->browser->request('POST', '/en/wishlist/' . self::BOTH . '/add', ['context' => 'unsolved-detail'], server: ['HTTP_ACCEPT' => 'text/vnd.turbo-stream.html, text/html']);
        self::assertResponseIsSuccessful();
        self::assertCount(1, new Crawler((string) $this->browser->getResponse()->getContent())->filter("turbo-stream[action=\"replace\"][target=\"{$borrowed}\"] #{$borrowed}[data-puzzle-id=\"" . self::BOTH . '"]'));
    }

    /**
     * @return list<string> the ids of the puzzle's rows on a fresh page, the borrowed one first
     */
    private function rows(): array
    {
        return array_values(array_filter($this->browser->request('GET', self::PAGE)->filter('[data-collection-filter-target="item"][data-puzzle-id="' . self::BOTH . '"]')->extract(['id']), is_string(...)));
    }

    /**
     * @return list<null|string>
     */
    private function leaving(Crawler $answer): array
    {
        return $answer->filter('turbo-stream[action="remove"], turbo-stream[action="take_off"]')->each(static fn (Crawler $stream): null|string => $stream->attr('target'));
    }

    private function send(Crawler $form): Crawler
    {
        self::assertCount(1, $form);
        $fields = [];

        foreach ($form->filter('input[name]') as $input) {
            assert($input instanceof \DOMElement);
            $fields[$input->getAttribute('name')] = $input->getAttribute('value');
        }

        $this->browser->request('POST', (string) $form->attr('action'), $fields, server: ['HTTP_ACCEPT' => 'text/vnd.turbo-stream.html, text/html', 'HTTP_TURBO_FRAME' => 'modal-frame']);
        self::assertResponseIsSuccessful();

        return new Crawler((string) $this->browser->getResponse()->getContent());
    }
}
