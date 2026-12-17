<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller\OfficialResults;

use Doctrine\DBAL\Connection;
use SpeedPuzzling\Web\Tests\DataFixtures\CompetitionFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\OfficialResultsFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\TestingLogin;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;

/**
 * The organiser's control room (competition_results_overview): every round with its progress and its tools.
 */
final class CompetitionResultsOverviewControllerTest extends WebTestCase
{
    private const string PAGE = '/en/manage-event-results/' . OfficialResultsFixture::COMPETITION_RESULTS_CUP;

    private KernelBrowser $browser;

    protected function setUp(): void
    {
        $this->browser = self::createClient();
    }

    public function testNobodySignedInIsSentToSignIn(): void
    {
        $this->browser->request('GET', self::PAGE);

        self::assertResponseRedirects();
    }

    public function testOnlyTheEventsOrganisersMayOpenIt(): void
    {
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_REGULAR);

        $this->browser->request('GET', self::PAGE);

        self::assertResponseStatusCodeSame(403);
    }

    public function testEveryRoundWithItsProgressAndTools(): void
    {
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_WITH_STRIPE);

        $crawler = $this->browser->request('GET', self::PAGE);

        self::assertResponseIsSuccessful();
        self::assertStringContainsString('no-store', (string) $this->browser->getResponse()->headers->get('Cache-Control'));
        self::assertSame('noindex, nofollow', $crawler->filter('meta[name="robots"]')->attr('content'));

        $rows = $crawler->filter('[data-overview-round]');
        self::assertEqualsCanonicalizing(['Group A', 'Group B', 'Pairs', 'Final', 'Pairs Final'], $rows->each(static fn (Crawler $row): string => $row->filter('[data-overview-name]')->text()));
        // In the event's frame, one solid button at most
        self::assertSame('page', $crawler->filter('[data-event-tab="results"]')->attr('aria-current'));
        self::assertLessThanOrEqual(1, $crawler->filter('[data-overview-round] .btn-primary:not([hidden])')->count());

        $groupA = $crawler->filter('[data-overview-round="' . OfficialResultsFixture::ROUND_GROUP_A . '"]');
        // Public, and one of them has no result yet
        self::assertSame('incomplete', $groupA->attr('data-overview-phase'));
        self::assertStringContainsString('6 people', $groupA->filter('.mng-facts')->text());
        self::assertSame('5 of 6 entered', $groupA->filter('[data-overview-field="results"]')->text());
        self::assertSame('2 qualified', $groupA->filter('[data-overview-field="qualified"]')->text());
        // A round that is over never nags about tables
        self::assertSame('5 of 6 have a table', $groupA->filter('[data-overview-field="tables"]')->text());
        self::assertNotNull($groupA->filter('[data-overview-field="tables"]')->attr('hidden'));
        self::assertNull($groupA->filter('[data-overview-published="true"]')->attr('hidden'));
        self::assertSame('/en/events/results-cup/results/group-a', $groupA->filter('[data-overview-public]')->attr('href'));
        self::assertSame('/en/manage-round-results/' . OfficialResultsFixture::ROUND_GROUP_A, explode('?', (string) $groupA->filter('[data-round-tool="desk"]')->attr('href'))[0]);
        self::assertCount(1, $groupA->filter('[data-round-tool="live"]'));
        self::assertCount(1, $groupA->filter('[data-round-tool="seating"]'));

        $groupB = $crawler->filter('[data-overview-round="' . OfficialResultsFixture::ROUND_GROUP_B . '"]');
        self::assertNotNull($groupB->filter('[data-overview-published="true"]')->attr('hidden'));
        self::assertNotSame('published', $groupB->attr('data-overview-phase'));

        // Advancing across the event's rounds, no source preselected
        self::assertSame('', $crawler->filter('[data-controller="advance-qualified"]')->attr('data-advance-qualified-source-value'));

        // The counters follow every round's private topic - with the page's own token, never the cookie
        $mercure = json_decode((string) $crawler->filter('[data-controller="results-overview"]')->attr('data-results-overview-mercure-value'), true);
        self::assertIsArray($mercure);
        self::assertIsArray($mercure['topics']);
        $topics = json_decode((string) $crawler->filter('[data-controller="mercure-hub"]')->attr('data-mercure-hub-topics-value'), true);
        self::assertIsArray($topics);
        foreach ([OfficialResultsFixture::ROUND_GROUP_A, OfficialResultsFixture::ROUND_PAIRS_FINAL] as $roundId) {
            self::assertContains('/round-results/' . $roundId, $mercure['topics']);
            self::assertNotContains('/round-results/' . $roundId, $topics);
        }
        self::assertSame('/en/official-results/competitions/' . OfficialResultsFixture::COMPETITION_RESULTS_CUP, $crawler->filter('[data-controller="results-overview"]')->attr('data-results-overview-state-url-value'));
    }

    public function testARoundWithoutTableNumbersSaysSo(): void
    {
        self::getContainer()->get(Connection::class)->executeStatement(
            'UPDATE competition_round SET table_numbers_off = true WHERE id = :id',
            ['id' => OfficialResultsFixture::ROUND_GROUP_B],
        );
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_WITH_STRIPE);

        $crawler = $this->browser->request('GET', self::PAGE);

        $groupB = $crawler->filter('[data-overview-round="' . OfficialResultsFixture::ROUND_GROUP_B . '"]');
        self::assertNotNull($groupB->filter('[data-overview-field="tables"]')->attr('hidden'));
        // Seating stays reachable (to turn table numbers back on), marked as not used
        self::assertCount(1, $groupB->filter('[data-round-tool="seating"] [data-round-tool-not-used]'));
    }

    public function testWhenAllTimesAreInTheRowLeadsToPublishingAndAnUnknownStartIsADayOnly(): void
    {
        $database = self::getContainer()->get(Connection::class);
        $database->executeStatement(
            'UPDATE competition_round SET results_published_at = NULL, start_time_known = false WHERE id = :id',
            ['id' => OfficialResultsFixture::ROUND_GROUP_A],
        );
        $database->executeStatement(
            'DELETE FROM competition_participant_round WHERE round_id = :id AND result_seconds IS NULL AND result_pieces_placed IS NULL AND result_did_not_start = false',
            ['id' => OfficialResultsFixture::ROUND_GROUP_A],
        );
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_WITH_STRIPE);

        $groupA = $this->browser->request('GET', self::PAGE)->filter('[data-overview-round="' . OfficialResultsFixture::ROUND_GROUP_A . '"]');

        self::assertSame('entered', $groupA->attr('data-overview-phase'));
        self::assertNull($groupA->filter('[data-overview-main="desk"]')->attr('hidden'));
        self::assertNotNull($groupA->filter('[data-overview-main="live"]')->attr('hidden'));
        self::assertDoesNotMatchRegularExpression('/\d\d:\d\d/', $groupA->filter('.mng-facts')->text());
    }

    public function testARoundPublishedWithATimeMissingStillAsksForIt(): void
    {
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_WITH_STRIPE);

        $page = $this->browser->request('GET', self::PAGE);
        $groupA = $page->filter('[data-overview-round="' . OfficialResultsFixture::ROUND_GROUP_A . '"]');

        self::assertSame('incomplete', $groupA->attr('data-overview-phase'));
        self::assertNull($groupA->filter('[data-overview-field="missing"]')->attr('hidden'));
        self::assertSame('Published, 1 time missing', $groupA->filter('[data-overview-field="missing"]')->text());
        self::assertNull($groupA->filter('[data-overview-main="live"]')->attr('hidden'));
        self::assertCount(1, $page->filter('[data-results-group="unfinished"] [data-overview-round="' . OfficialResultsFixture::ROUND_GROUP_A . '"]'));
    }

    public function testAnEmptyFinalIsFilledFromTheRoundsSomebodyIsMarkedIn(): void
    {
        $database = self::getContainer()->get(Connection::class);
        $database->executeStatement('DELETE FROM competition_participant_round WHERE round_id = :id', ['id' => OfficialResultsFixture::ROUND_FINAL]);
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_WITH_STRIPE);

        $page = $this->browser->request('GET', self::PAGE);
        $final = $page->filter('[data-overview-round="' . OfficialResultsFixture::ROUND_FINAL . '"]');

        self::assertStringContainsString('Nobody in it yet', $final->filter('.mng-facts')->text());
        self::assertNull($final->filter('[data-overview-main="advance"]')->attr('hidden'));
        self::assertNotNull($final->filter('[data-overview-main="live"]')->attr('hidden'));
        self::assertStringContainsString(OfficialResultsFixture::ROUND_GROUP_A, (string) $final->attr('data-overview-feeders'));
        // Pairs never come from rounds for one
        self::assertStringNotContainsString(OfficialResultsFixture::ROUND_GROUP_A, (string) $page->filter('[data-overview-round="' . OfficialResultsFixture::ROUND_PAIRS_FINAL . '"]')->attr('data-overview-feeders'));
        self::assertCount(1, $page->filter('[data-results-tool="advance"]'));

        // The final's own desk says the same: nothing to enter or publish until somebody is in it
        $desk = $this->browser->request('GET', '/en/manage-round-results/' . OfficialResultsFixture::ROUND_FINAL);
        $advance = $desk->filter('[data-results-desk-target="advanceButton"]');
        self::assertStringContainsString('btn-primary', (string) $advance->attr('class'));
        $step = json_decode((string) $advance->attr('data-results-desk-step-param'), true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($step);
        self::assertSame([OfficialResultsFixture::ROUND_FINAL], $step['targetRoundIds'] ?? null);
        self::assertIsList($step['sourceRoundIds'] ?? null);
        self::assertContains(OfficialResultsFixture::ROUND_GROUP_A, $step['sourceRoundIds']);
        self::assertNotNull($desk->filter('[data-results-desk-target="enterLink"]')->attr('hidden'));
        self::assertNotNull($desk->filter('[data-results-desk-target="publishButton"]')->attr('hidden'));
    }

    public function testAnOnlineEventHasNoSeating(): void
    {
        self::getContainer()->get(Connection::class)->executeStatement(
            'UPDATE competition SET is_online = true WHERE id = :id',
            ['id' => OfficialResultsFixture::COMPETITION_RESULTS_CUP],
        );
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_WITH_STRIPE);

        $crawler = $this->browser->request('GET', self::PAGE);

        self::assertResponseIsSuccessful();
        self::assertCount(0, $crawler->filter('[data-round-tool="seating"]'));
        self::assertCount(0, $crawler->filter('[data-overview-field="tables"]'));
        self::assertCount(5, $crawler->filter('[data-round-tool="desk"]'));
    }

    public function testAnEventWithoutRoundsSaysSo(): void
    {
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_REGULAR);

        $crawler = $this->browser->request('GET', '/en/manage-event-results/' . CompetitionFixture::COMPETITION_RECURRING_ONLINE);

        self::assertResponseIsSuccessful();
        self::assertCount(0, $crawler->filter('[data-overview-round]'));
        self::assertCount(0, $crawler->filter('[data-controller="advance-qualified"]'));
    }

    public function testTheEventAndSeriesManagementPagesLinkIt(): void
    {
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_WITH_STRIPE);

        $crawler = $this->browser->request('GET', '/en/edit-event/' . OfficialResultsFixture::COMPETITION_RESULTS_CUP);
        self::assertResponseIsSuccessful();
        self::assertSame(self::PAGE, $crawler->filter('[data-results-overview-link]')->attr('href'));

        $crawler = $this->browser->request('GET', '/en/manage-event-rounds/' . OfficialResultsFixture::COMPETITION_RESULTS_CUP);
        self::assertResponseIsSuccessful();
        self::assertSame(self::PAGE, $crawler->filter('[data-results-overview-link]')->attr('href'));
    }
}
