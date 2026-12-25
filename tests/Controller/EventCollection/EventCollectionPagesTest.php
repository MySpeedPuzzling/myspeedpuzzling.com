<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller\EventCollection;

use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\DataProvider;
use SpeedPuzzling\Web\Tests\DataFixtures\CompetitionSeriesFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\MarketplaceEventFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleFixture;
use SpeedPuzzling\Web\Tests\EventCollectionSeeding;
use SpeedPuzzling\Web\Tests\TestClock;
use SpeedPuzzling\Web\Tests\TestingLogin;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;

/**
 * The pages of an event's collection (docs/features/collections/event-collections.md): the section on the event's page, the
 * whole list, adding by search and from an own collection, removing, "Pick one for us" and the organiser's settings.
 *
 * The Puzzle Swap Fair: PLAYER_WITH_STRIPE (who brings two offers), PLAYER_ADMIN (its team) and PLAYER_REGULAR (no
 * membership) are going; PLAYER_WITH_FAVORITES is a stranger.
 */
final class EventCollectionPagesTest extends WebTestCase
{
    private const string EVENT = MarketplaceEventFixture::COMPETITION_SWAP_FAIR;
    private const string EVENT_PAGE = '/en/events/' . MarketplaceEventFixture::COMPETITION_SWAP_FAIR_SLUG;
    private const string SETTINGS = '/en/manage-event-puzzle-list/' . self::EVENT;
    private const string ADMIN = PlayerFixture::PLAYER_ADMIN;
    private const string ATTENDEE = PlayerFixture::PLAYER_REGULAR;
    private const string SELLER = PlayerFixture::PLAYER_WITH_STRIPE;
    private const string STRANGER = PlayerFixture::PLAYER_WITH_FAVORITES;

    public function testTheEventPageShowsTheSectionOnlyWhereThereIsOneForTheViewer(): void
    {
        $browser = $this->browser();
        self::assertCount(0, $browser->request('GET', self::EVENT_PAGE)->filter('[data-event-collection]'), 'An event without one says nothing');

        $collectionId = EventCollectionSeeding::ofEvent($this->connection(), self::EVENT, 'attendees', 'attendees');
        self::assertCount(0, $browser->request('GET', self::EVENT_PAGE)->filter('[data-event-collection]'), 'Not for a guest');
        $browser->request('GET', '/en/event-puzzles/' . $collectionId);
        self::assertResponseStatusCodeSame(404);

        TestingLogin::asPlayer($browser, self::ATTENDEE);
        $section = $browser->request('GET', self::EVENT_PAGE)->filter('[data-event-collection]');
        self::assertCount(1, $section);
        self::assertStringContainsString('Puzzles people bring', $section->text());
        self::assertStringContainsString('Add the first puzzle you will bring', $section->text());
        self::assertCount(1, $section->filter('a[href*="/add"]'));
        self::assertCount(0, $section->filter('a[href*="event_collection="]'), 'Nothing to pick from yet');

        // Every page that showed a list only some people may see stays out of shared caches
        EventCollectionSeeding::entry($this->connection(), $collectionId, self::SELLER, PuzzleFixture::PUZZLE_500_01);

        foreach ([self::EVENT_PAGE, '/en/event-puzzles/' . $collectionId, '/en/event-puzzles/' . $collectionId . '/add', '/en/what-to-solve-next?event_collection=' . $collectionId . '&seed=abcd1234'] as $page) {
            $browser->request('GET', $page);
            self::assertResponseIsSuccessful();
            $cacheControl = (string) $browser->getResponse()->headers->get('Cache-Control');
            self::assertStringContainsString('no-store', $cacheControl, $page);
            self::assertStringContainsString('private', $cacheControl, $page);
            self::assertStringNotContainsString('public', $cacheControl, $page);
        }
    }

    public function testTheWholeListWithEverybodyWhoBringsAPuzzleAndTheOfferHere(): void
    {
        $browser = $this->browser();
        $connection = $this->connection();
        $collectionId = EventCollectionSeeding::ofEvent($connection, self::EVENT);
        $theirs = EventCollectionSeeding::entry($connection, $collectionId, self::SELLER, PuzzleFixture::PUZZLE_500_01, 200);
        $mine = EventCollectionSeeding::entry($connection, $collectionId, self::ATTENDEE, PuzzleFixture::PUZZLE_500_01, 100);
        EventCollectionSeeding::entry($connection, $collectionId, self::ATTENDEE, PuzzleFixture::PUZZLE_1000_01, 300);
        $page = '/en/event-puzzles/' . $collectionId;

        // A guest reads it, with nothing to do on a card
        $crawler = $browser->request('GET', $page);
        self::assertResponseIsSuccessful();
        self::assertCount(2, $crawler->filter('[data-event-puzzle]'));
        $card = $crawler->filter('[data-event-puzzle="' . PuzzleFixture::PUZZLE_500_01 . '"]');
        self::assertStringContainsString('Sarah Williams', $card->text());
        self::assertStringContainsString('John Doe', $card->text());
        self::assertSame('/en/marketplace/puzzle/' . PuzzleFixture::PUZZLE_500_01 . '?event=' . self::EVENT, $card->filter('.ec-offer')->attr('href'));
        self::assertCount(0, $crawler->filter('.ec-menu'));
        self::assertStringContainsString('noindex', (string) $crawler->filter('meta[name="robots"]')->attr('content'));
        self::assertCount(0, $crawler->filter('a[href*="seed="]'), 'A guest\'s draw needs no address of its own');

        TestingLogin::asPlayer($browser, self::ATTENDEE);
        $crawler = $browser->request('GET', $page);
        $card = $crawler->filter('[data-event-puzzle="' . PuzzleFixture::PUZZLE_500_01 . '"]');
        self::assertSame('You', $card->filter('.ec-bringers strong')->text());
        self::assertCount(1, $card->filter('form[action$="' . $mine . '/remove"]'));
        self::assertCount(0, $card->filter('form[action$="' . $theirs . '/remove"]'));
        self::assertCount(1, $card->filter('a[href*="' . $theirs . '"][data-turbo-frame="modal-frame"]'));
        self::assertCount(0, $card->filter('a[href*="' . $mine . '"]'), 'Nobody reports themselves');

        $browser->submit($card->filter('form[action$="' . $mine . '/remove"]')->form());
        self::assertResponseRedirects($page);
        self::assertSame(2, EventCollectionSeeding::entries($connection, $collectionId));

        TestingLogin::asPlayer($browser, self::ADMIN);
        $card = $browser->request('GET', $page)->filter('[data-event-puzzle="' . PuzzleFixture::PUZZLE_500_01 . '"]');
        self::assertCount(1, $card->filter('form[action$="' . $theirs . '/remove"][data-turbo-confirm]'));

        // Never by a forged or a tokenless request
        $browser->request('POST', '/en/event-puzzle/' . $theirs . '/remove', ['_token' => 'nope']);
        self::assertResponseStatusCodeSame(403);
    }

    public function testAddingBySearchAnswersWithTheOneRow(): void
    {
        $browser = $this->browser();
        $connection = $this->connection();
        $collectionId = EventCollectionSeeding::ofEvent($connection, self::EVENT);
        $page = '/en/event-puzzles/' . $collectionId . '/add';
        EventCollectionSeeding::keepSecret($connection, PuzzleFixture::PUZZLE_1000_04);
        TestingLogin::asPlayer($browser, self::ATTENDEE);

        $crawler = $browser->request('GET', $page);
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('You have not added any yet', $crawler->filter('.ec-add-bar')->text());
        self::assertStringContainsString('event_collection=' . $collectionId, (string) $crawler->filter('.ec-add-bar a')->attr('href'));

        $name = $connection->fetchOne('SELECT name FROM puzzle WHERE id = :id', ['id' => PuzzleFixture::PUZZLE_500_01]);
        self::assertIsString($name);
        $crawler = $browser->request('GET', $page . '?q=' . rawurlencode($name));
        $row = $crawler->filter('#event-puzzle-' . PuzzleFixture::PUZZLE_500_01);
        self::assertCount(1, $row);

        $form = $row->filter('form')->form();
        $browser->submit($form, [], ['HTTP_ACCEPT' => 'text/vnd.turbo-stream.html, text/html']);
        self::assertResponseIsSuccessful();
        $stream = (string) $browser->getResponse()->getContent();
        self::assertStringContainsString('target="event-puzzle-' . PuzzleFixture::PUZZLE_500_01 . '"', $stream);
        self::assertStringContainsString('You have added 1 puzzle', $stream);
        self::assertSame(1, EventCollectionSeeding::entries($connection, $collectionId));

        // Off again from the same row, with the same kind of answer
        $remove = new Crawler($stream, 'http://localhost/')->filter('form')->form();
        $browser->submit($remove, [], ['HTTP_ACCEPT' => 'text/vnd.turbo-stream.html, text/html']);
        self::assertResponseIsSuccessful();
        self::assertSame(0, EventCollectionSeeding::entries($connection, $collectionId));

        // Without Turbo: back to the same search
        $browser->submit($form);
        self::assertResponseRedirects($page . '?q=' . rawurlencode($name));
        self::assertSame(1, EventCollectionSeeding::entries($connection, $collectionId));

        // A secret puzzle: refused like one that does not exist
        $answers = [];
        foreach ([PuzzleFixture::PUZZLE_1000_04, '018d0003-0000-0000-0000-00000000ffff'] as $puzzleId) {
            $browser->request('POST', $page, ['puzzleId' => $puzzleId, '_token' => $form->getPhpValues()['_token']], server: ['HTTP_ACCEPT' => 'text/vnd.turbo-stream.html']);
            self::assertResponseStatusCodeSame(422);
            $answers[] = str_replace($puzzleId, '', (string) $browser->getResponse()->getContent());
        }
        self::assertSame($answers[0], $answers[1]);

        $browser->request('POST', $page, ['puzzleId' => PuzzleFixture::PUZZLE_500_02]);
        self::assertResponseStatusCodeSame(403);
    }

    public function testWhoIsNotGoingIsSentToImGoingFirstAndAPrivateProfileIsToldHowItStandsThere(): void
    {
        $browser = $this->browser();
        $connection = $this->connection();
        $collectionId = EventCollectionSeeding::ofEvent($connection, self::EVENT);
        $page = '/en/event-puzzles/' . $collectionId . '/add';

        $browser->request('GET', $page);
        self::assertResponseRedirects();
        self::assertStringContainsString('/login', (string) $browser->getResponse()->headers->get('Location'), 'A guest signs in first');

        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_PRIVATE);
        $crawler = $browser->request('GET', $page);
        self::assertCount(1, $crawler->filter('[data-event-collection-join] a[href="' . self::EVENT_PAGE . '#taking-part"]'));
        self::assertCount(0, $crawler->filter('.ec-search'));

        // Going puts their name on the public list of participants - and here
        EventCollectionSeeding::going($connection, self::EVENT, PlayerFixture::PLAYER_PRIVATE);
        self::assertStringContainsString('your name is in the public list', $browser->request('GET', $page)->filter('[data-event-collection-private]')->text());

        $connection->executeStatement("UPDATE event_collection SET who_can_add = 'everybody'");
        $connection->executeStatement('DELETE FROM competition_participant WHERE player_id = :id AND competition_id = :event', ['id' => PlayerFixture::PLAYER_PRIVATE, 'event' => self::EVENT]);
        self::assertStringContainsString('Hidden Puzzler', $browser->request('GET', $page)->filter('[data-event-collection-private]')->text());

        // Over: nothing to add, the list stays
        EventCollectionSeeding::over($connection, self::EVENT);
        $browser->request('GET', $page);
        self::assertResponseRedirects('/en/event-puzzles/' . $collectionId);
        self::assertCount(1, $browser->followRedirect()->filter('[data-event-collection-over]'));
    }

    public function testPuzzlesTickedInAnOwnCollectionGoToTheEventWithoutAMembership(): void
    {
        $browser = $this->browser();
        $connection = $this->connection();
        $shelf = '/en/puzzle-collection/' . self::ATTENDEE;
        $puzzleId = $connection->fetchOne('SELECT puzzle_id FROM collection_item WHERE player_id = :player AND collection_id IS NULL ORDER BY puzzle_id LIMIT 1', ['player' => self::ATTENDEE]);

        if ($puzzleId === false) {
            $puzzleId = PuzzleFixture::PUZZLE_500_01;
            $connection->executeStatement('INSERT INTO collection_item (id, player_id, puzzle_id, added_at) VALUES (gen_random_uuid(), :player, :puzzle, ' . TestClock::SQL_NOW . ')', ['player' => self::ATTENDEE, 'puzzle' => $puzzleId]);
        }

        self::assertIsString($puzzleId);
        TestingLogin::asPlayer($browser, self::ATTENDEE);
        self::assertCount(0, $browser->request('GET', $shelf)->filter('[data-controller~="collection-selection"]'), 'Nothing to tick for while no event takes puzzles');

        $collectionId = EventCollectionSeeding::ofEvent($connection, self::EVENT);
        $crawler = $browser->request('GET', $shelf);
        self::assertGreaterThan(0, $crawler->filter('.collection-select-check input')->count());
        self::assertStringContainsString('Add to event', $crawler->filter('[data-controller~="collection-selection"]')->text());
        self::assertStringNotContainsString('/selected/remove', (string) $browser->getResponse()->getContent(), 'The members\' actions stay theirs');

        $action = '/en/selected-puzzles/add-to-event';
        $crawler = $browser->request('POST', $action, ['puzzleIds' => [$puzzleId]], server: ['HTTP_TURBO_FRAME' => 'modal-frame']);
        self::assertResponseIsSuccessful();
        $form = $crawler->filter('form')->form();
        self::assertSame('http://localhost' . $action, $form->getUri(), 'An explicit action - without it the modal only closes');
        self::assertSame($collectionId, $form->getPhpValues()['eventCollection'], 'The only event is picked');

        $browser->submit($form, [], ['HTTP_TURBO_FRAME' => 'modal-frame']);
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('Puzzle Swap Fair: 1 puzzle added.', (string) $browser->getResponse()->getContent());
        self::assertSame(1, EventCollectionSeeding::entries($connection, $collectionId));
    }

    public function testPickOneForUsPicksFromTheListForWhoeverSeesIt(): void
    {
        $browser = $this->browser();
        $connection = $this->connection();
        $collectionId = EventCollectionSeeding::ofEvent($connection, self::EVENT);
        EventCollectionSeeding::entry($connection, $collectionId, self::SELLER, PuzzleFixture::PUZZLE_UNAPPROVED);
        EventCollectionSeeding::entry($connection, $collectionId, self::ATTENDEE, PuzzleFixture::PUZZLE_9000);

        // A guest gets the tool, not the landing page about it
        $crawler = $browser->request('GET', '/en/what-to-solve-next?event_collection=' . $collectionId . '&pieces=1001-');
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('Puzzle Swap Fair', $crawler->filter('[data-picker-event-collection]')->text());
        self::assertStringContainsString('John Doe', $crawler->filter('.ec-bringers')->text());
        self::assertStringContainsString(PuzzleFixture::PUZZLE_9000, (string) $browser->getResponse()->getContent());

        // The player's own shelf does not matter, nor that the puzzle is not approved yet; filters keep the source
        TestingLogin::asPlayer($browser, self::STRANGER);
        $crawler = $browser->request('GET', '/en/what-to-solve-next?event_collection=' . $collectionId . '&seed=abcd1234');
        self::assertResponseIsSuccessful();
        self::assertCount(2, $crawler->filter('.ec-bringers'));
        self::assertSame($collectionId, $crawler->filter('#puzzlePickerFilters input[name="event_collection"]')->attr('value'));
        self::assertCount(0, $crawler->filter('#puzzlePickerFilters [name="source"]'));

        $connection->executeStatement("UPDATE event_collection SET who_can_see = 'attendees'");
        $browser->request('GET', '/en/what-to-solve-next?event_collection=' . $collectionId . '&seed=abcd1234');
        self::assertResponseStatusCodeSame(404);
    }

    /**
     * Turning it on asks both questions with nothing picked for the organiser, and refuses to save without both answers
     */
    #[DataProvider('settings')]
    public function testTheTeamTurnsItOnAndOff(string $url, string $page): void
    {
        $browser = $this->browser();
        TestingLogin::asPlayer($browser, self::STRANGER);
        $browser->request('GET', $url);
        self::assertResponseStatusCodeSame(403);

        TestingLogin::asPlayer($browser, self::ADMIN);
        $crawler = $browser->request('GET', $url);
        self::assertResponseIsSuccessful();
        self::assertCount(7, $crawler->filter('[data-event-collection-form] input[type="radio"]'));
        self::assertCount(0, $crawler->filter('[data-event-collection-form] input[checked]'), 'Off, and nothing preselected');

        $form = $crawler->filter('[data-event-collection-form]')->form();
        $form['event_collection_form[enabled]'] = '1';
        $crawler = $browser->submit($form);
        self::assertResponseStatusCodeSame(422);
        self::assertStringContainsString('Choose who can add puzzles.', $crawler->filter('#event-collection-add')->text());
        self::assertStringContainsString('Choose who can see the list.', $crawler->filter('#event-collection-see')->text());
        self::assertSame(0, $this->connection()->fetchOne('SELECT COUNT(*) FROM event_collection'));

        $form = $crawler->filter('[data-event-collection-form]')->form();
        $form['event_collection_form[whoCanAdd]'] = 'attendees';
        $form['event_collection_form[whoCanSee]'] = 'everybody';
        $browser->submit($form);
        self::assertResponseRedirects($url);
        $crawler = $browser->followRedirect();
        self::assertCount(2, $crawler->filter('[data-event-collection-form] input[type="radio"][checked]'));
        self::assertCount(0, $crawler->filter('[data-event-collection-people]'), 'Nobody to choose');
        self::assertCount(1, $browser->request('GET', $page)->filter('[data-event-collection]'));

        $collectionId = $this->connection()->fetchOne('SELECT id FROM event_collection');
        self::assertIsString($collectionId);
        EventCollectionSeeding::entry($this->connection(), $collectionId, self::SELLER, PuzzleFixture::PUZZLE_500_01);
        $form = $browser->request('GET', $url)->filter('[data-event-collection-form]')->form();
        unset($form['event_collection_form[enabled]']);
        $browser->submit($form);
        self::assertResponseRedirects($url);
        $crawler = $browser->followRedirect();
        self::assertCount(0, $crawler->filter('[data-event-collection-form] input[checked]'), 'Turning it on again asks again');
        self::assertStringContainsString('1 puzzle from before is kept', $crawler->filter('[data-event-collection-kept]')->text());
        self::assertCount(0, $browser->request('GET', $page)->filter('[data-event-collection]'));
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function settings(): iterable
    {
        yield 'event' => [self::SETTINGS, self::EVENT_PAGE];
        yield 'series' => ['/en/manage-series-puzzle-list/' . CompetitionSeriesFixture::SERIES_OFFLINE, '/en/series/puzzle-meetup-prague'];
    }

    public function testThePeopleAreChosenBelowTheAnswers(): void
    {
        $browser = $this->browser();
        $collectionId = EventCollectionSeeding::ofEvent($this->connection(), self::EVENT, 'chosen', 'chosen');
        EventCollectionSeeding::person($this->connection(), $collectionId, self::STRANGER);
        TestingLogin::asPlayer($browser, self::ADMIN);

        $people = $browser->request('GET', self::SETTINGS)->filter('[data-event-collection-people]');
        self::assertCount(1, $people);
        self::assertStringContainsString('Michael Johnson', $people->text());
        self::assertCount(1, $people->filter('a[data-player-card]'));

        $browser->submit($people->filter('form[action*="event-puzzle-person"]')->form());
        self::assertResponseRedirects(self::SETTINGS);
        self::assertCount(1, $browser->followRedirect()->filter('[data-event-collection-nobody]'));
    }

    public function testADateSaysItShowsItsSeriesListAndTheMorePageLeadsToTheSettings(): void
    {
        $browser = $this->browser();
        $edition = CompetitionSeriesFixture::EDITION_OFFLINE_1;
        $collectionId = EventCollectionSeeding::ofSeries($this->connection(), CompetitionSeriesFixture::SERIES_OFFLINE);
        EventCollectionSeeding::entry($this->connection(), $collectionId, self::SELLER, PuzzleFixture::PUZZLE_500_01);
        TestingLogin::asPlayer($browser, self::ADMIN);

        self::assertCount(1, $browser->request('GET', '/en/manage-event-puzzle-list/' . $edition)->filter('[data-series-collection]'));
        self::assertStringContainsString('List of the series', $browser->request('GET', '/en/manage-event/' . $edition . '/more')->filter('.mng-row, li')->reduce(static fn (Crawler $row): bool => $row->filter('[data-event-collection-link]')->count() > 0)->last()->text());
        self::assertCount(1, $browser->request('GET', '/en/series/puzzle-meetup-prague/puzzle-meetup-1')->filter('[data-event-collection] [data-event-puzzle]'));
        self::assertCount(1, $browser->request('GET', '/en/series/puzzle-meetup-prague')->filter('[data-event-collection] [data-event-puzzle]'));
    }

    private function browser(): KernelBrowser
    {
        $browser = self::createClient();
        $browser->disableReboot();

        return $browser;
    }

    private function connection(): Connection
    {
        return self::getContainer()->get(Connection::class);
    }
}
