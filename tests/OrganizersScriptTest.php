<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests;

use Doctrine\DBAL\Connection;
use SpeedPuzzling\Web\Tests\DataFixtures\OrganizationFixture;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;

/**
 * The browser half of the organizers (docs/features/events-page/README.md "Organizers"): the real Stimulus controllers
 * run in jsdom (tests/organizers-harness.mjs) over the HTML the server rendered - typing into the events page's search
 * shows the matching organizer's card first, in any scope, and typing into the organizations directory's filter box
 * keeps the matching organizations. Layout (order, wrapping, the chip row on a phone) is not seen here.
 */
final class OrganizersScriptTest extends WebTestCase
{
    public function testTypingIntoTheEventsSearchShowsTheMatchingOrganizerFirst(): void
    {
        $browser = self::createClient();

        $results = $this->runInNode(['events' => [
            [
                'html' => $this->pageHtml($browser, '/en/events', '.ev-page'),
                'url' => 'https://example.test/en/events',
                'lang' => 'en',
                'queries' => ['riverbend jigsaw', 'RJA', 'riverbend valley', 'lantern brewing', 'zzzz nothing', ''],
            ],
            [
                // Japan has none of its events - the card still shows, "Nothing found" does not
                'html' => $this->pageHtml($browser, '/en/events?country=jp', '.ev-page'),
                'url' => 'https://example.test/en/events?country=jp',
                'lang' => 'en',
                'queries' => ['riverbend jigsaw'],
            ],
        ]])['events'];

        $riverbend = [OrganizationFixture::ORGANIZATION_RIVERBEND];
        [$found, $short, $region, $eventsOnly, $nothing, $cleared] = $results[0];

        self::assertSame($riverbend, $found['cards']);
        self::assertTrue($found['section']);
        self::assertSame('search-organizers', $found['first'], 'first in the list');
        self::assertFalse($found['nothing']);
        self::assertTrue($found['searching']);

        self::assertSame($riverbend, $short['cards'], 'by its short name');
        self::assertSame($riverbend, $region['cards'], 'by its region');

        self::assertSame([], $eventsOnly['cards'], 'its events\' words alone are not its name');
        self::assertFalse($eventsOnly['section']);
        self::assertFalse($eventsOnly['nothing']);

        self::assertSame([], $nothing['cards']);
        self::assertFalse($nothing['section']);
        self::assertTrue($nothing['nothing']);

        self::assertSame([], $cleared['cards']);
        self::assertFalse($cleared['section']);
        self::assertFalse($cleared['searching']);

        [$inJapan] = $results[1];
        self::assertSame($riverbend, $inJapan['cards']);
        self::assertTrue($inJapan['section']);
        self::assertFalse($inJapan['nothing']);
    }

    public function testTypingIntoTheDirectoryFilterBoxKeepsTheMatchingOrganizations(): void
    {
        $browser = self::createClient();
        // Two organizations: Riverbend (us, Riverbend Valley) and the Harbor Puzzle Club published
        self::getContainer()->get(Connection::class)->executeStatement(
            'UPDATE organization SET is_draft = false WHERE id = :id',
            ['id' => OrganizationFixture::ORGANIZATION_HARBOR_CLUB_DRAFT],
        );

        $results = $this->runInNode(['directory' => [[
            'html' => $this->pageHtml($browser, '/en/organizations', '[data-controller="organizations-filter"]'),
            'url' => 'https://example.test/en/organizations',
            'queries' => ['', 'harbor', 'RIVERBEND valley', 'united states', 'zzzz'],
        ]]])['directory'][0];

        $both = [OrganizationFixture::ORGANIZATION_RIVERBEND, OrganizationFixture::ORGANIZATION_HARBOR_CLUB_DRAFT];

        self::assertTrue($results[0]['box'], 'the box shows once the controller runs');
        self::assertSame($both, $results[0]['items']);
        self::assertFalse($results[0]['none']);
        self::assertSame([OrganizationFixture::ORGANIZATION_HARBOR_CLUB_DRAFT], $results[1]['items']);
        self::assertSame([OrganizationFixture::ORGANIZATION_RIVERBEND], $results[2]['items']);
        self::assertSame([OrganizationFixture::ORGANIZATION_RIVERBEND], $results[3]['items'], 'the country in English');
        self::assertSame([], $results[4]['items']);
        self::assertTrue($results[4]['none']);
        self::assertSame(['title' => 'Nothing found for “zzzz”', 'valueAfter' => '', 'itemsAfter' => $both, 'noneAfter' => false], $results[4]['says']);

        foreach (array_slice($results, 1) as $result) {
            self::assertSame(['value' => '', 'items' => $both, 'inField' => true], $result['cross'], 'the × after "' . $result['query'] . '"');
            self::assertSame(['taken' => true, 'takenEmpty' => false, 'value' => '', 'items' => $both, 'inField' => true], $result['escape'], 'Escape after "' . $result['query'] . '"');
        }
    }

    private function pageHtml(KernelBrowser $browser, string $url, string $selector): string
    {
        $crawler = $browser->request('GET', $url);
        self::assertResponseIsSuccessful();

        return $crawler->filter($selector)->outerHtml();
    }

    /**
     * @param array<string, mixed> $input
     *
     * @return array{events: list<list<array{query: string, cards: list<string>, section: bool, first: null|string, nothing: bool, searching: bool}>>, directory: list<list<array{query: string, box: bool, items: list<string>, none: bool, says: null|array{title: string, valueAfter: string, itemsAfter: list<string>, noneAfter: bool}, cross: array{value: string, items: list<string>, inField: bool}, escape: array{taken: bool, takenEmpty: bool, value: string, items: list<string>, inField: bool}}>>}
     */
    private function runInNode(array $input): array
    {
        $node = new ExecutableFinder()->find('node');
        self::assertIsString($node, 'node is required to execute the script - it is part of the base image');

        $process = new Process([$node, __DIR__ . '/organizers-harness.mjs']);
        $process->setInput(json_encode($input, JSON_THROW_ON_ERROR));
        $process->setTimeout(60);
        $process->mustRun();

        /** @var array{events: list<list<array{query: string, cards: list<string>, section: bool, first: null|string, nothing: bool, searching: bool}>>, directory: list<list<array{query: string, box: bool, items: list<string>, none: bool, says: null|array{title: string, valueAfter: string, itemsAfter: list<string>, noneAfter: bool}, cross: array{value: string, items: list<string>, inField: bool}, escape: array{taken: bool, takenEmpty: bool, value: string, items: list<string>, inField: bool}}>>} $results */
        $results = json_decode($process->getOutput(), true, flags: JSON_THROW_ON_ERROR);

        return $results;
    }
}
