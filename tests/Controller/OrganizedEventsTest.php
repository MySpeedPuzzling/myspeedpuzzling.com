<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller;

use Doctrine\DBAL\Connection;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Tests\DataFixtures\OfficialResultsFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\OrganizationFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\TestClock;
use SpeedPuzzling\Web\Tests\TestingLogin;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;

/**
 * "Manage events" with organizations and drafts (docs/features/organizations/README.md "Manage events", P9): the
 * viewer's organizations first, each with its series and one-time events under it, then everything else; the count is
 * the header button's (organizations + the items not under one of them).
 */
final class OrganizedEventsTest extends WebTestCase
{
    public function testTheOrganizationsComeFirstWithTheirSeriesAndEventsUnderThem(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_WITH_STRIPE);

        $crawler = $browser->request('GET', '/en/you-organize');
        self::assertResponseIsSuccessful();

        $topLevel = $this->topLevelIds($crawler);
        // The draft organization needs attention first, then the published one
        self::assertSame(OrganizationFixture::ORGANIZATION_HARBOR_CLUB_DRAFT, $topLevel[0]);
        self::assertSame(OrganizationFixture::ORGANIZATION_RIVERBEND, $topLevel[1]);

        $riverbend = $this->item($crawler, OrganizationFixture::ORGANIZATION_RIVERBEND);
        self::assertSame('organization', $riverbend->attr('data-organized-kind'));
        self::assertSame('/en/organizations/' . OrganizationFixture::ORGANIZATION_RIVERBEND_SLUG, $riverbend->filter('[data-organized-name]')->first()->attr('href'));
        self::assertSame(['Organization', '2 series', '1 one-time event', 'United States'], $riverbend->filter('[data-organized-head] [data-organized-facts] > li')->each(static fn (Crawler $fact): string => $fact->text()));
        // Approved and published: no badge of its own
        self::assertCount(0, $riverbend->filter('[data-organized-head] [data-organized-state]'));

        self::assertEqualsCanonicalizing([
            OrganizationFixture::SERIES_LANTERN_NIGHTS,
            OrganizationFixture::SERIES_RIVERBEND_VIRTUAL,
            OrganizationFixture::COMPETITION_RIVERBEND_OPEN,
        ], $this->nestedIds($riverbend));
        // Listed once - under its organization, not among the rest
        self::assertNotContains(OrganizationFixture::SERIES_LANTERN_NIGHTS, $topLevel);
        self::assertNotContains(OrganizationFixture::COMPETITION_RIVERBEND_OPEN, $topLevel);

        $harbor = $this->item($crawler, OrganizationFixture::ORGANIZATION_HARBOR_CLUB_DRAFT);
        self::assertSame('Draft', $harbor->filter('[data-organized-head] [data-organized-state]')->text());
        self::assertSame([OrganizationFixture::SERIES_HARBOR_CLUB_MEETS], $this->nestedIds($harbor));

        // The rest: drafts first (after anything rejected), each with its Draft badge
        $draftNight = $this->item($crawler, OrganizationFixture::COMPETITION_DRAFT_NIGHT);
        self::assertSame('Draft', $draftNight->filter('[data-organized-state]')->text());
        self::assertSame('Draft', $this->item($crawler, OrganizationFixture::SERIES_QUIET_PINES_DRAFT)->filter('[data-organized-state]')->first()->text());
        // Pending and a draft: Draft (it is submitted by publishing it)
        self::assertSame('Draft', $this->item($crawler, OrganizationFixture::COMPETITION_WILLOW_PENDING_DRAFT)->filter('[data-organized-state]')->text());

        $badges = array_map(
            fn (string $id): string => $this->item($crawler, $id)->filter('[data-organized-state]')->first()->text(),
            array_slice($topLevel, 2),
        );
        // What is on now, what was rejected, what is ahead (a draft too), what is over - never a step back
        $rank = ['Live' => 0, 'Rejected' => 1, 'Past' => 3];
        $ranks = array_map(static fn (string $badge): int => $rank[$badge] ?? 2, $badges);
        $sorted = $ranks;
        sort($sorted);
        self::assertSame($sorted, $ranks);
        self::assertContains('Draft', $badges);

        $this->assertTheCountIsTheHeaderButtons($browser, $crawler, count($topLevel));
    }

    public function testAnEventTheViewerRefereesStandsFirstWithItsRoundsOfToday(): void
    {
        $browser = self::createClient();
        $database = self::getContainer()->get(Connection::class);
        $database->insert('competition_referee', [
            'id' => Uuid::uuid7()->toString(),
            'competition_id' => OfficialResultsFixture::COMPETITION_RESULTS_CUP,
            'player_id' => PlayerFixture::PLAYER_REGULAR,
            'added_at' => '2026-01-01 00:00:00',
        ]);
        $database->executeStatement('UPDATE competition_round SET starts_at = ' . TestClock::SQL_NOW . ' WHERE id = :id', ['id' => OfficialResultsFixture::ROUND_GROUP_B]);
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);

        $event = '[data-refereed-id="' . OfficialResultsFixture::COMPETITION_RESULTS_CUP . '"]';
        $crawler = $browser->request('GET', '/en/you-organize');
        self::assertSame('You referee', $crawler->filter('[data-refereed] h2')->text());
        self::assertCount(1, $crawler->filter($event));
        self::assertSame(
            '/en/live-results/' . OfficialResultsFixture::ROUND_GROUP_B,
            $crawler->filter('[data-refereed-round="' . OfficialResultsFixture::ROUND_GROUP_B . '"] [data-refereed-enter]')->attr('href'),
        );
        // Nothing of the event a referee may not open
        self::assertCount(0, $crawler->filter('[data-refereed] a[href*="manage-"]'));

        // Back to a draft, and gone after its last day
        $database->executeStatement('UPDATE competition SET is_draft = true WHERE id = :id', ['id' => OfficialResultsFixture::COMPETITION_RESULTS_CUP]);
        self::assertCount(0, $browser->request('GET', '/en/you-organize')->filter($event));
        $database->executeStatement("UPDATE competition SET is_draft = false, date_from = '2020-01-01', date_to = '2020-01-01' WHERE id = :id", ['id' => OfficialResultsFixture::COMPETITION_RESULTS_CUP]);
        $database->executeStatement("UPDATE competition_round SET starts_at = '2020-01-01 10:00:00' WHERE competition_id = :id", ['id' => OfficialResultsFixture::COMPETITION_RESULTS_CUP]);
        self::assertCount(0, $browser->request('GET', '/en/you-organize')->filter($event));
    }

    public function testATeamMemberSeesTheOrganizationsOfTheTeamsAndTheirStates(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_WITH_FAVORITES);

        $crawler = $browser->request('GET', '/en/you-organize');
        self::assertResponseIsSuccessful();

        // Those with something ahead first, the empty draft last - nothing else is organised
        self::assertSame([
            OrganizationFixture::ORGANIZATION_MAPLE_PENDING,
            OrganizationFixture::ORGANIZATION_RIVERBEND,
            OrganizationFixture::ORGANIZATION_CEDAR_PENDING_DRAFT,
        ], $this->topLevelIds($crawler));

        self::assertSame('Draft', $this->item($crawler, OrganizationFixture::ORGANIZATION_CEDAR_PENDING_DRAFT)->filter('[data-organized-state]')->first()->text());
        $maple = $this->item($crawler, OrganizationFixture::ORGANIZATION_MAPLE_PENDING);
        self::assertSame('Waiting for approval', $maple->filter('[data-organized-state]')->first()->text());
        self::assertSame([OrganizationFixture::SERIES_MAPLE_PENDING], $this->nestedIds($maple));

        $this->assertTheCountIsTheHeaderButtons($browser, $crawler, 3);
    }

    public function testTheActionsOfAnOrganization(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_WITH_FAVORITES);

        $crawler = $browser->request('GET', '/en/you-organize');

        // Riverbend's maintainer: edit, add an event under it, back to draft - deleting is for its creator (and it is
        // not empty)
        $riverbend = $this->ownActions($this->item($crawler, OrganizationFixture::ORGANIZATION_RIVERBEND));
        self::assertSame(['Edit organization', 'Add event', 'Leagues', 'Online venue', 'Unpublish'], $this->labels($riverbend));
        $addEvent = (string) $riverbend->filter('a.mng-menu-item')->eq(1)->attr('href');
        // Straight to the event creation wizard with the organization chosen
        self::assertSame('/en/new-event?organization=' . OrganizationFixture::ORGANIZATION_RIVERBEND, $addEvent);
        self::assertSame('/en/unpublish-organization/' . OrganizationFixture::ORGANIZATION_RIVERBEND, $riverbend->filter('form[data-unpublish]')->attr('action'));

        // Cedar: its creator's empty draft - Publish first, Delete last
        $cedar = $this->ownActions($this->item($crawler, OrganizationFixture::ORGANIZATION_CEDAR_PENDING_DRAFT));
        self::assertSame(['Publish', 'Edit organization', 'Add event', 'Leagues', 'Online venue', 'Delete organization'], $this->labels($cedar));
        $publish = $cedar->filter('button[data-publish]')->closest('form');
        self::assertNotNull($publish);
        self::assertSame('/en/publish-organization/' . OrganizationFixture::ORGANIZATION_CEDAR_PENDING_DRAFT, $publish->attr('action'));
        self::assertNotEmpty($publish->filter('input[name="_token"]')->attr('value'));
        self::assertSame('/en/you-organize', $publish->filter('input[name="return"]')->attr('value'));
        self::assertSame('/en/delete-organization/' . OrganizationFixture::ORGANIZATION_CEDAR_PENDING_DRAFT, $cedar->filter('form[data-delete]')->attr('action'));
    }

    public function testPublishingFromThePageComesBackWithTheFlash(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_WITH_STRIPE);

        $crawler = $browser->request('GET', '/en/you-organize');
        $form = $this->ownActions($this->item($crawler, OrganizationFixture::COMPETITION_DRAFT_NIGHT))->filter('button[data-publish]')->form();

        $browser->submit($form);
        self::assertResponseRedirects('/en/you-organize');
        $crawler = $browser->followRedirect();

        self::assertSelectorTextContains('[data-flash="success"]', 'Published');
        // Published: offered back to draft now
        $actions = $this->ownActions($this->item($crawler, OrganizationFixture::COMPETITION_DRAFT_NIGHT));
        self::assertCount(0, $actions->filter('button[data-publish]'));
        self::assertCount(1, $actions->filter('form[data-unpublish]'));
    }

    public function testAnItemThatCannotGoBackToDraftSaysWhyInsteadOfOfferingIt(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_WITH_STRIPE);

        $crawler = $browser->request('GET', '/en/you-organize');
        // The Results Cup has official results - the same rule as the ⋯ menu, read in the page's one statement
        $cup = $this->ownActions($this->item($crawler, OfficialResultsFixture::COMPETITION_RESULTS_CUP));
        self::assertCount(0, $cup->filter('form[data-unpublish]'));
        self::assertStringContainsString('it has official results', $cup->filter('[data-cannot-unpublish]')->text());

        // An event nothing holds is still offered
        $riverbendOpen = $this->ownActions($this->item($crawler, OrganizationFixture::COMPETITION_RIVERBEND_OPEN));
        self::assertCount(1, $riverbendOpen->filter('form[data-unpublish]'));
    }

    public function testThePageLinksTheOrganizationsAndTheAddForms(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);

        $crawler = $browser->request('GET', '/en/you-organize');

        self::assertSame('/en/new-event', $crawler->filter('a[data-add-event]')->attr('href'));
        self::assertStringStartsWith('/en/add-organization?', (string) $crawler->filter('a[data-add-organization]')->attr('href'));
        self::assertSame('/en/organizations', $crawler->filter('a[data-organizations-directory]')->attr('href'));
    }

    private function assertTheCountIsTheHeaderButtons(KernelBrowser $browser, Crawler $page, int $expected): void
    {
        self::assertCount($expected, $this->topLevelIds($page));

        $events = $browser->request('GET', '/en/events');
        self::assertSame((string) $expected, $events->filter('.ev-organize-button .page-head-count')->text());
    }

    /**
     * @return list<string>
     */
    private function topLevelIds(Crawler $crawler): array
    {
        return $crawler->filter('section[data-organized-id], section[data-organized-rest] li[data-organized-id]')->each(
            static fn (Crawler $item): string => (string) $item->attr('data-organized-id'),
        );
    }

    /**
     * @return list<string>
     */
    private function nestedIds(Crawler $organization): array
    {
        return $organization->filter('li[data-organized-id]')->each(
            static fn (Crawler $item): string => (string) $item->attr('data-organized-id'),
        );
    }

    /**
     * The item's own actions - not those of the items nested under it
     */
    private function ownActions(Crawler $item): Crawler
    {
        return $item->filter('ul[data-manage-items]')->first();
    }

    /**
     * @return list<string>
     */
    private function labels(Crawler $actions): array
    {
        return $actions->filter('li > a.mng-menu-item, li > form > button.mng-menu-item, li > details > summary')->each(
            static fn (Crawler $item): string => trim($item->text()),
        );
    }

    private function item(Crawler $crawler, string $id): Crawler
    {
        $item = $crawler->filter('[data-organized-id="' . $id . '"]');
        self::assertCount(1, $item, $id);

        return $item;
    }
}
