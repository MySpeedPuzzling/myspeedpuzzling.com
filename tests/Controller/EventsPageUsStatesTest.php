<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller;

use Doctrine\DBAL\Connection;
use SpeedPuzzling\Web\Tests\DataFixtures\EventsPageFixture;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;

/**
 * The events page's US state filter (docs/features/us-states.md): `?country=us-wi`, a second chip row in the US view
 * and its states, a country view takes its states' events.
 */
final class EventsPageUsStatesTest extends WebTestCase
{
    private KernelBrowser $browser;

    protected function setUp(): void
    {
        $this->browser = self::createClient();

        // Riverside Puzzle Open (upcoming, in person) moves to Madison, Wisconsin
        self::getContainer()->get(Connection::class)->executeStatement(
            "UPDATE competition SET location = 'Madison, WI', location_country_code = 'us', location_subdivision_code = 'US-WI' WHERE id = :id",
            ['id' => EventsPageFixture::COMPETITION_RIVERSIDE_OPEN],
        );
    }

    public function testTheUsViewListsItsStatesEventsAndOffersTheStates(): void
    {
        $crawler = $this->browser->request('GET', '/en/events?country=us');
        self::assertResponseIsSuccessful();

        $row = $this->riverside($crawler);
        self::assertSame('us-wi', $row->attr('data-ev-scope'));
        self::assertNull($row->attr('hidden'), 'a state\'s event is in its country\'s view');

        $states = $crawler->filter('[data-ev-states-of="us"]');
        self::assertCount(1, $states);
        self::assertNull($states->attr('hidden'));
        self::assertSame('Wisconsin', $states->filter('[data-ev-scope="us-wi"]')->attr('data-ev-name'));
        self::assertSame('false', $states->filter('[data-ev-scope="us-wi"]')->attr('aria-current'));
    }

    public function testAStateViewShowsOnlyThatState(): void
    {
        $crawler = $this->browser->request('GET', '/en/events?country=us-wi');
        self::assertResponseIsSuccessful();

        self::assertNull($this->riverside($crawler)->attr('hidden'));
        self::assertSame('us-wi', $crawler->filter('[data-events-page-scope-value]')->attr('data-events-page-scope-value'));
        self::assertSame('true', $crawler->filter('[data-ev-states-of="us"] [data-ev-scope="us-wi"]')->attr('aria-current'));

        // Another state: Riverside is out of scope
        $crawler = $this->browser->request('GET', '/en/events?country=us-co');
        self::assertResponseIsSuccessful();
        self::assertNotNull($this->riverside($crawler)->attr('hidden'));
    }

    public function testOtherCountriesDoNotShowTheStates(): void
    {
        $crawler = $this->browser->request('GET', '/en/events?country=de');
        self::assertResponseIsSuccessful();

        self::assertNotNull($crawler->filter('[data-ev-states-of="us"]')->attr('hidden'));
        self::assertNotNull($this->riverside($crawler)->attr('hidden'));
    }

    private function riverside(Crawler $crawler): Crawler
    {
        $row = $crawler->filter('.ev-row')->reduce(static fn (Crawler $row): bool => str_contains($row->text(), EventsPageFixture::COMPETITION_RIVERSIDE_OPEN_NAME));
        self::assertCount(1, $row);

        return $row;
    }
}
