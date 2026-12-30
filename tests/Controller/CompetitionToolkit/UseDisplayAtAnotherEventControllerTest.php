<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller\CompetitionToolkit;

use Doctrine\DBAL\Connection;
use SpeedPuzzling\Web\Entity\CompetitionDisplay;
use SpeedPuzzling\Web\Query\GetCompetitionDisplays;
use SpeedPuzzling\Web\Tests\CompetitionToolkit\CreatesCompetitionDisplays;
use SpeedPuzzling\Web\Tests\DataFixtures\OrganizationFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\TestingLogin;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;

/**
 * "Use at another event" in a display's ⋯: Riverbend's team takes a display of one date to a coming one.
 */
final class UseDisplayAtAnotherEventControllerTest extends WebTestCase
{
    use CreatesCompetitionDisplays;

    private const string HERE = OrganizationFixture::EDITION_LANTERN_2;

    public function testADisplayIsCopiedToTheChosenEvent(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_WITH_FAVORITES);
        self::createDisplay(self::HERE, [['type' => 'text', 'props' => ['text' => 'Round 1']], ['type' => 'leaderboard', 'props' => ['source' => 'live']]]);

        for ($i = 0; $i < CompetitionDisplay::MAX_PER_COMPETITION; $i++) {
            self::createDisplay(OrganizationFixture::EDITION_LANTERN_1);
        }

        $database = self::getContainer()->get(Connection::class);
        // One of theirs is over, one has no date yet
        $database->executeStatement("UPDATE competition SET date_from = '2020-01-01', date_to = NULL WHERE id = :id", ['id' => OrganizationFixture::EDITION_LANTERN_DRAFT]);
        $database->executeStatement('UPDATE competition SET date_from = NULL, date_to = NULL WHERE id = :id', ['id' => OrganizationFixture::COMPETITION_RIVERBEND_OPEN]);

        $list = $browser->request('GET', '/en/manage-displays/' . self::HERE);
        $page = $browser->click($list->filter('[data-display-to-event-link]')->link());
        self::assertResponseIsSuccessful();

        $rows = $page->filter('[data-display-to-event]');
        $events = $rows->each(static fn (Crawler $row): string => (string) $row->attr('data-display-to-event'));
        self::assertNotContains(self::HERE, $events);
        self::assertNotContains(OrganizationFixture::EDITION_LANTERN_DRAFT, $events);
        // The same series, the same organization with the event that has no date yet last, then the others
        self::assertSame([OrganizationFixture::EDITION_LANTERN_1, OrganizationFixture::EDITION_VIRTUAL_NEXT, OrganizationFixture::COMPETITION_RIVERBEND_OPEN], array_slice($events, 0, 3));
        self::assertContains(OrganizationFixture::EDITION_MAPLE_PENDING_1, array_slice($events, 3));
        // Not theirs: it belongs to somebody of the same organization
        self::assertNotContains(OrganizationFixture::COMPETITION_DRAFT_NIGHT, $events);

        // A full event says so and has no button
        $full = $page->filter(sprintf('[data-display-to-event="%s"]', OrganizationFixture::EDITION_LANTERN_1));
        self::assertStringContainsString('All 20 displays are used.', $full->text());
        self::assertCount(0, $full->filter('button'));

        self::assertCount(1, $page->filter('input[name="live"]:not([checked])'));
        $button = $page->filter(sprintf('[data-display-to-event="%s"] button', OrganizationFixture::COMPETITION_RIVERBEND_OPEN));
        self::assertStringContainsString('Riverbend Spring Open', $button->text());
        // BrowserKit takes the button's own address and value, as a browser does
        $browser->submit($button->form());

        $copies = self::getContainer()->get(GetCompetitionDisplays::class)->ofCompetition(OrganizationFixture::COMPETITION_RIVERBEND_OPEN);
        self::assertCount(1, $copies);
        self::assertSame($button->attr('value'), $copies[0]->id);
        self::assertFalse($copies[0]->usesLiveResults);
        self::assertResponseRedirects('/en/display-editor/' . $copies[0]->id, 303);

        // The editor is another event's now: the notice names it
        $browser->followRedirect();
        self::assertSelectorTextSame('[data-flash="stays"] p', '“Test display” is now at Riverbend Spring Open too. Please check the text typed for the other event: “Round 1”. It shows results once they are published.');

        // Full meanwhile: which event it is, and the tick stays as it was
        for ($i = 1; $i < CompetitionDisplay::MAX_PER_COMPETITION; $i++) {
            self::createDisplay(OrganizationFixture::COMPETITION_RIVERBEND_OPEN);
        }

        $browser->request('POST', $button->form()->getUri(), ['copy' => '018d0042-aaaa-7000-8000-000000000001', 'live' => '1'] + $button->form()->getPhpValues());
        self::assertResponseRedirects($page->getUri() !== null ? parse_url($page->getUri(), PHP_URL_PATH) . '?live=1' : '', 303);
        $page = $browser->followRedirect();
        self::assertSelectorTextContains('[data-flash="danger"]', 'Riverbend Spring Open already has 20 displays. An event can have no more.');
        self::assertCount(1, $page->filter('input[name="live"][checked]'));
    }

    public function testOnlyWhoManagesAnotherEventIsOfferedIt(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_WITH_FAVORITES);
        $token = self::createDisplay(self::HERE);
        $id = self::getContainer()->get(Connection::class)->fetchOne('SELECT id FROM competition_display WHERE token = :token', ['token' => $token]);
        self::assertIsString($id);

        self::assertCount(1, $browser->request('GET', '/en/manage-event-toolkit/' . self::HERE)->filter('[data-display-to-event-link]'));

        // Every other event is over: the page says so
        self::getContainer()->get(Connection::class)->executeStatement("UPDATE competition SET date_from = '2020-01-01', date_to = NULL WHERE id <> :id", ['id' => self::HERE]);
        $page = $browser->request('GET', "/en/display-editor/{$id}/another-event");
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('No other event is coming up', $page->filter('[data-display-at-another-event]')->text());

        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_PRIVATE);
        $browser->request('GET', "/en/display-editor/{$id}/another-event");
        self::assertResponseStatusCodeSame(403);
    }
}
