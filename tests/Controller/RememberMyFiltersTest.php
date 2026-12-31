<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller;

use Doctrine\DBAL\Connection;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Tests\DataFixtures\CollectionFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\OrganizationFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleFixture;
use SpeedPuzzling\Web\Tests\RowMenus;
use SpeedPuzzling\Web\Tests\TestingLogin;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;

/**
 * "Remember my filters" (docs/design-system/filters.md) is on the player's own lists alone. What the browser does with it is
 * RememberedFiltersScriptTest's; here is what the page tells it: whose list, which one, and what it has.
 */
final class RememberMyFiltersTest extends WebTestCase
{
    private const string OWNER = PlayerFixture::PLAYER_WITH_STRIPE;
    private const string COLLECTION = CollectionFixture::COLLECTION_PUBLIC;
    private const array STREAM = ['HTTP_ACCEPT' => 'text/vnd.turbo-stream.html, text/html, application/xhtml+xml'];

    public function testOnlyTheOwnersOwnListsOfferIt(): void
    {
        $browser = self::createClient();
        $database = self::getContainer()->get(Connection::class);
        $database->update('player', array_fill_keys(['puzzle_collection_visibility', 'unsolved_puzzles_visibility', 'solved_puzzles_visibility', 'wish_list_visibility'], 'public'), ['id' => self::OWNER]);
        $this->wishForFour($database);
        $lists = [
            '/en/collection/' . self::COLLECTION => 'collection:' . self::COLLECTION,
            '/en/puzzle-collection/' . self::OWNER => 'collection:main',
            '/en/wish-list/' . self::OWNER => 'wishlist',
            '/en/unsolved-puzzles/' . self::OWNER => 'unsolved',
            '/en/solved-puzzles/' . self::OWNER => 'solved',
            '/en/sell-swap-list/' . self::OWNER => 'offers',
        ];
        $offered = [];

        foreach ([null, PlayerFixture::PLAYER_REGULAR, self::OWNER] as $viewer) {
            if ($viewer !== null) {
                TestingLogin::asPlayer($browser, $viewer);
            }

            foreach ($lists as $url => $list) {
                $page = $browser->request('GET', $url);
                self::assertResponseIsSuccessful($url);

                // Up to three puzzles have no filters, so nothing to remember either
                if ($viewer !== self::OWNER || $page->filter('.filter-place')->count() === 0) {
                    self::assertCount(0, $page->filter('[data-remembers], .filter-note, .opens-later-shapes, script[data-kept], [data-filter-words-of], [data-nothing-because="remembered"]'), $url . ' for ' . ($viewer ?? 'a guest'));

                    continue;
                }

                $this->assertWhatIsAboutTheRowsCanStepBack($page, $url);
                $offered[] = $list;
                $said = $this->remembers($page);
                self::assertSame([self::OWNER, $list], [$said['player'], $said['list']]);
                self::assertSame($page->filter('[data-collection-filter-target="item"]')->count(), $said['seen']['rows'], $url);
                self::assertMatchesRegularExpression($list === 'solved' ? '~^$~' : '~^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\d$~', $said['seen']['newest'], $url);
                self::assertCount(1, $page->filter('script[data-kept="msp-filters:' . self::OWNER . ':' . $list . '"] + .filter-place'), $url . ': decided before the pills are painted');
                self::assertCount(1, $page->filter('script[data-kept]'), $url);
                self::assertCount(1, $page->filter('.opens-later-shapes + script'), $url . ': the way out when the scripts never come');
                self::assertNull($page->filter('[data-remembers]')->attr('checked'), 'Off until they switch it on');
                self::assertNotNull($page->filter('.filter-note')->attr('hidden'));
                self::assertSame($list === 'offers' ? '%found% of %count%[ offers]' : '%found% of %count%[ puzzles]', $page->filter('[data-filter-words-of]')->attr('data-filter-words-of'));
                $nothing = $page->filter('[data-nothing-because="remembered"]');
                self::assertStringContainsString((string) $said['seen']['rows'], $nothing->text());
                self::assertSame('["It is on from last time.","They are on from last time."]', $nothing->filter('.nothing-here-text')->attr('data-nothing-found'));
            }
        }

        self::assertContains('collection:' . self::COLLECTION, $offered);
        self::assertContains('wishlist', $offered);
        self::assertContains('solved', $offered);

        // The club's collection is not its holder's own
        $database->update('collection', ['organization_id' => OrganizationFixture::ORGANIZATION_RIVERBEND], ['id' => self::COLLECTION]);
        $page = $browser->request('GET', '/en/collection/' . self::COLLECTION);
        self::assertResponseIsSuccessful();
        self::assertCount(1, $page->filter('.filter-place'));
        self::assertCount(0, $page->filter('[data-remembers], .filter-note'));
    }

    /** Only something added opens the list whole: a puzzle taken off and put back keeps its day, and the page says what it said before */
    public function testARemovedPuzzleAndItsUndoAreNoNewOne(): void
    {
        $browser = self::createClient();
        $browser->disableReboot();
        $this->wishForFour(self::getContainer()->get(Connection::class));
        TestingLogin::asPlayer($browser, self::OWNER);
        $url = '/en/wish-list/' . self::OWNER;
        $page = $browser->request('GET', $url);
        $before = $this->remembers($page);
        self::assertSame(['newest' => '2026-04-04T10:00:00', 'rows' => 4], $before['seen']);

        $remove = RowMenus::opened($page)->filter('#library-wishlist-' . PuzzleFixture::PUZZLE_6000 . ' form[action*="/remove-from-wish-list/"]');
        $undo = $this->send($browser, $remove)->filter('.floating-message form[data-undo]');
        self::assertCount(1, $undo);

        $this->send($browser, $undo);
        self::assertSame($before, $this->remembers($browser->request('GET', $url)));
    }

    /** Between the filters and the rows nothing else pushes "Nothing found" under a phone's keyboard (nothing-here.md): a new line there gets the target too */
    private function assertWhatIsAboutTheRowsCanStepBack(Crawler $page, string $url): void
    {
        foreach ($page->filter('.filter-place')->nextAll() as $line) {
            self::assertInstanceOf(\DOMElement::class, $line);

            if (str_ends_with($line->getAttribute('id'), '-container')) {
                return;
            }

            self::assertSame('aboveRows', $line->getAttribute('data-collection-filter-target'), $url);
        }

        self::fail($url . ': no list after its filters');
    }

    private function wishForFour(Connection $database): void
    {
        $database->delete('wish_list_item', ['player_id' => self::OWNER]);

        foreach ([PuzzleFixture::PUZZLE_500_01, PuzzleFixture::PUZZLE_500_02, PuzzleFixture::PUZZLE_1000_01, PuzzleFixture::PUZZLE_6000] as $index => $puzzleId) {
            $month = $index + 1;
            $database->insert('wish_list_item', [
                'id' => Uuid::uuid7()->toString(),
                'player_id' => self::OWNER,
                'puzzle_id' => $puzzleId,
                'remove_on_collection_add' => false,
                'added_at' => "2026-0{$month}-0{$month} 10:00:00",
            ], ['remove_on_collection_add' => 'boolean']);
        }
    }

    private function send(KernelBrowser $browser, Crawler $form): Crawler
    {
        self::assertCount(1, $form);
        $answer = $browser->submit($form->form(), serverParameters: self::STREAM);
        self::assertResponseIsSuccessful();

        return $answer;
    }

    /** @return array{player: string, list: string, seen: array{newest: string, rows: int}} */
    private function remembers(Crawler $page): array
    {
        $switch = $page->filter('.filter-sheet [data-remembers]');
        self::assertCount(1, $switch);
        /** @var array{player: string, list: string, seen: array{newest: string, rows: int}} $said */
        $said = json_decode((string) $switch->attr('data-remembers'), true, flags: JSON_THROW_ON_ERROR);

        return $said;
    }
}
