<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller;

use Doctrine\DBAL\Connection;
use SpeedPuzzling\Web\Tests\DataFixtures\OrganizationFixture;
use SpeedPuzzling\Web\Tests\TestClock;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;

/**
 * The events page's organizers (docs/features/events-page/README.md "Organizers"): the "Organizers (N)" chip linking
 * the directory, the organizer card a search shows first - the server's `?q=` path, the one the browser follows - and
 * "by …" under a one-time event's row. Publicly visible organizations only (drafts: DraftCanaryTest).
 */
final class EventsPageOrganizersTest extends WebTestCase
{
    private const string CARDS = '[data-ev-section="search-organizers"]';
    private const string RIVERBEND_CARD = '[data-ev-organizer="' . OrganizationFixture::ORGANIZATION_RIVERBEND . '"]';

    public function testTheOrganizersChipLinksTheDirectoryWithTheCount(): void
    {
        $browser = self::createClient();
        $crawler = $browser->request('GET', '/en/events');

        self::assertResponseIsSuccessful();
        $chip = $crawler->filter('.ev-chips [data-ev-organizers]');
        self::assertCount(1, $chip);
        self::assertSame('/en/organizations', $chip->attr('href'));
        self::assertSame('Organizers 1', trim((string) preg_replace('/\s+/', ' ', $chip->text())), 'Riverbend only - not the draft, not the pending ones');
        self::assertNull($chip->attr('data-ev-scope'), 'not a scope chip');
        // The last chip of the row
        self::assertStringContainsString('ev-chip-organizers', (string) $crawler->filter('.ev-chips > a')->last()->attr('class'));

        // Without a search the cards are there for the browser, all hidden
        self::assertNotNull($crawler->filter(self::CARDS)->attr('hidden'));
    }

    public function testASearchShowsTheMatchingOrganizerFirst(): void
    {
        $browser = self::createClient();
        $crawler = $browser->request('GET', '/en/events?q=riverbend+jigsaw');

        self::assertResponseIsSuccessful();
        $cards = $crawler->filter(self::CARDS);
        self::assertNull($cards->attr('hidden'));
        $card = $cards->filter(self::RIVERBEND_CARD);
        self::assertNull($card->attr('hidden'));
        self::assertSame('/en/organizations/' . OrganizationFixture::ORGANIZATION_RIVERBEND_SLUG, $card->filter('.ev-organizer-name')->attr('href'));
        $text = $card->text();
        self::assertStringContainsString('Organizer', $text);
        self::assertStringContainsString(OrganizationFixture::ORGANIZATION_RIVERBEND_NAME, $text);
        self::assertStringContainsString('2 series', $text);
        // Its one-time event and the editions of its series (sessions once; the draft edition not)
        self::assertStringContainsString('5 events', $text);

        // First in the list view
        $sections = $crawler->filter('[data-events-page-target="listView"] > *')->each(static fn (Crawler $node): string => (string) $node->attr('data-ev-section'));
        self::assertSame('search-organizers', $sections[0]);

        // In any scope - "Nothing found" stays hidden even where none of its events is
        $crawler = $browser->request('GET', '/en/events?country=jp&q=riverbend+jigsaw');
        self::assertNull($crawler->filter(self::CARDS . ' ' . self::RIVERBEND_CARD)->attr('hidden'));
        self::assertNotNull($crawler->filter('[data-events-page-target="searchNothing"]')->attr('hidden'));

        // Its events' words alone do not show it; nothing typed shows none
        $crawler = $browser->request('GET', '/en/events?q=lantern+brewing');
        self::assertNotNull($crawler->filter(self::CARDS)->attr('hidden'));
    }

    public function testAnOrganizationWaitingForApprovalHasNoCard(): void
    {
        $browser = self::createClient();
        // Its series published - the organization itself still waits for approval
        self::getContainer()->get(Connection::class)->executeStatement(
            'UPDATE competition_series SET approved_at = ' . TestClock::SQL_NOW . ' WHERE id = :id',
            ['id' => OrganizationFixture::SERIES_MAPLE_PENDING],
        );

        $crawler = $browser->request('GET', '/en/events?q=maple');

        self::assertResponseIsSuccessful();
        self::assertStringContainsString(OrganizationFixture::SERIES_MAPLE_PENDING_NAME, $crawler->filter('[data-ev-section="series"]')->text(), 'the series shows - no canary otherwise');
        self::assertStringNotContainsString(OrganizationFixture::ORGANIZATION_MAPLE_PENDING_NAME, $crawler->filter(self::CARDS)->count() > 0 ? $crawler->filter(self::CARDS)->outerHtml() : '');
    }

    public function testAOneTimeEventRowSaysByItsOrganization(): void
    {
        $browser = self::createClient();
        $crawler = $browser->request('GET', '/en/events');

        self::assertResponseIsSuccessful();
        $bylines = $crawler->filter('.ev-agenda [data-ev-row-by]');
        self::assertCount(1, $bylines, 'Riverbend Spring Open only - its series\' editions say it on the series line');
        self::assertSame(OrganizationFixture::ORGANIZATION_RIVERBEND, $bylines->attr('data-ev-row-by'));
        self::assertSame('by ' . OrganizationFixture::ORGANIZATION_RIVERBEND_NAME, trim($bylines->text()));
        self::assertSame('/en/organizations/' . OrganizationFixture::ORGANIZATION_RIVERBEND_SLUG, $bylines->filter('a')->attr('href'));

        $row = $crawler->filter('.ev-agenda .ev-row')->reduce(static fn (Crawler $row): bool => $row->filter('[data-ev-row-by]')->count() > 0);
        self::assertSame(OrganizationFixture::COMPETITION_RIVERBEND_OPEN_NAME, trim($row->filter('.ev-row-name')->text()));
    }
}
