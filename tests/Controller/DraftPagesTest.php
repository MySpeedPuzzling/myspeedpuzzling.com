<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use PHPUnit\Framework\Attributes\DataProvider;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Services\PreferredLocale;
use SpeedPuzzling\Web\Tests\DataFixtures\OrganizationFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleFixture;
use SpeedPuzzling\Web\Tests\TestClock;
use SpeedPuzzling\Web\Tests\TestingLogin;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

/**
 * A draft's page exists only for its team and admins (docs/features/organizations/README.md "Drafts", P5/P7): 404
 * (DraftNotVisible) for a guest and for a signed-in player who is not on the team, `noindex` for the team - and none of
 * the redirects that would tell a draft's URL (an edition reached by its slug at /events/…, the legacy edition URL, the
 * round results of an edition) answers anybody else.
 */
final class DraftPagesTest extends WebTestCase
{
    private const string DRAFT_NIGHT = '/en/events/' . OrganizationFixture::COMPETITION_DRAFT_NIGHT_SLUG;
    private const string LANTERN_DRAFT = '/en/series/' . OrganizationFixture::SERIES_LANTERN_NIGHTS_SLUG . '/' . OrganizationFixture::EDITION_LANTERN_DRAFT_SLUG;
    private const string QUIET_PINES_SERIES = '/en/series/' . OrganizationFixture::SERIES_QUIET_PINES_DRAFT_SLUG;
    private const string QUIET_PINES_EDITION = self::QUIET_PINES_SERIES . '/' . OrganizationFixture::EDITION_QUIET_PINES_1_SLUG;
    private const string HARBOR_CLUB = '/en/organizations/' . OrganizationFixture::ORGANIZATION_HARBOR_CLUB_DRAFT_SLUG;

    #[DataProvider('provideDraftPages')]
    public function testOnlyTheTeamAndAdminsSeeADraftsPage(string $url, string $name, string $teamMember): void
    {
        $browser = self::createClient();

        $browser->request('GET', $url);
        self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND, 'A guest sees a draft.');

        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);
        $browser->request('GET', $url);
        self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND, 'A player who is not on the team sees a draft.');

        foreach ([$teamMember, PlayerFixture::PLAYER_ADMIN] as $viewer) {
            TestingLogin::asPlayer($browser, $viewer);
            $browser->request('GET', $url);
            self::assertResponseIsSuccessful();
            self::assertSelectorTextContains('h1', $name);
            self::assertSelectorExists('meta[name="robots"][content="noindex, nofollow"]');
            self::assertSelectorExists('[data-draft-banner]');
        }
    }

    /**
     * @return iterable<string, array{string, string, string}>
     */
    public static function provideDraftPages(): iterable
    {
        yield 'draft one-time event - its creator' => [self::DRAFT_NIGHT, OrganizationFixture::COMPETITION_DRAFT_NIGHT_NAME, PlayerFixture::PLAYER_WITH_STRIPE];
        yield 'draft edition - its series\' creator' => [self::LANTERN_DRAFT, OrganizationFixture::EDITION_LANTERN_DRAFT_NAME, PlayerFixture::PLAYER_WITH_STRIPE];
        yield 'draft edition - a maintainer of the series\' organization' => [self::LANTERN_DRAFT, OrganizationFixture::EDITION_LANTERN_DRAFT_NAME, PlayerFixture::PLAYER_WITH_FAVORITES];
        yield 'draft series - its creator' => [self::QUIET_PINES_SERIES, OrganizationFixture::SERIES_QUIET_PINES_DRAFT_NAME, PlayerFixture::PLAYER_WITH_STRIPE];
        yield 'edition of a draft series - the series\' creator' => [self::QUIET_PINES_EDITION, OrganizationFixture::EDITION_QUIET_PINES_1_NAME, PlayerFixture::PLAYER_WITH_STRIPE];
        yield 'draft organization - its creator' => [self::HARBOR_CLUB, OrganizationFixture::ORGANIZATION_HARBOR_CLUB_DRAFT_NAME, PlayerFixture::PLAYER_WITH_STRIPE];
    }

    /**
     * An edition's slug at /en/events/… redirects to the edition's page - not for a draft, whose series URL it would tell
     */
    #[DataProvider('provideRedirectsOfDrafts')]
    public function testNoRedirectTellsADraftsUrl(string $url, string $target): void
    {
        $browser = self::createClient();

        $browser->request('GET', $url);
        self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND);

        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);
        $browser->request('GET', $url);
        self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND);

        // Its team is redirected as before
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_WITH_STRIPE);
        $browser->request('GET', $url);
        self::assertResponseRedirects($target, Response::HTTP_MOVED_PERMANENTLY);
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function provideRedirectsOfDrafts(): iterable
    {
        yield 'draft edition by its slug at /events' => ['/en/events/' . OrganizationFixture::EDITION_LANTERN_DRAFT_SLUG, self::LANTERN_DRAFT];
        yield 'edition of a draft series by its slug at /events' => ['/en/events/' . OrganizationFixture::EDITION_QUIET_PINES_1_SLUG, self::QUIET_PINES_EDITION];
        yield 'legacy URL of a draft edition' => ['/en/edition/' . OrganizationFixture::EDITION_LANTERN_DRAFT, self::LANTERN_DRAFT];
        yield 'legacy URL of an edition of a draft series' => ['/en/edition/' . OrganizationFixture::EDITION_QUIET_PINES_1, self::QUIET_PINES_EDITION];
        yield 'round results of a draft edition at /events' => ['/en/events/' . OrganizationFixture::EDITION_LANTERN_DRAFT_SLUG . '/results/main', self::LANTERN_DRAFT . '/results/main'];
    }

    /**
     * Round results of a draft: 404 for a guest and a player off its team; its team previews them with the draft banner
     * (and `noindex`), never the "add my time" button - no time is linked to an event that is not public
     */
    public function testRoundResultsOfADraftAreOnlyItsTeamsPreview(): void
    {
        $browser = self::createClient();
        // An edition of the draft series gets a round with a results page - begun, with a puzzle, so a public page would
        // offer "add my time" on its card
        $connection = $browser->getContainer()->get(Connection::class);
        $roundId = Uuid::uuid7()->toString();
        $connection->executeStatement(
            "INSERT INTO competition_round (id, competition_id, name, minutes_limit, starts_at, slug) VALUES (:id, :edition, 'Quiet Pines Round', 60, " . TestClock::SQL_NOW . " - INTERVAL '1 day', 'quiet-pines-round')",
            ['id' => $roundId, 'edition' => OrganizationFixture::EDITION_QUIET_PINES_1],
        );
        $connection->executeStatement(
            'INSERT INTO competition_round_puzzle (id, round_id, puzzle_id) VALUES (:id, :round, :puzzle)',
            ['id' => Uuid::uuid7()->toString(), 'round' => $roundId, 'puzzle' => PuzzleFixture::PUZZLE_500_01],
        );
        $addTime = 'a[href*="/en/puzzle-add/' . PuzzleFixture::PUZZLE_500_01 . '"]';
        $urls = [
            self::DRAFT_NIGHT . '/results/main-round',
            self::QUIET_PINES_EDITION . '/results/quiet-pines-round',
        ];

        foreach ([null, PlayerFixture::PLAYER_REGULAR] as $viewer) {
            if ($viewer !== null) {
                TestingLogin::asPlayer($browser, $viewer);
            }

            foreach ($urls as $url) {
                $browser->request('GET', $url);
                self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND, $url);
            }
        }

        foreach ([PlayerFixture::PLAYER_WITH_STRIPE, PlayerFixture::PLAYER_ADMIN] as $viewer) {
            TestingLogin::asPlayer($browser, $viewer);

            foreach ($urls as $url) {
                $browser->request('GET', $url);
                self::assertResponseIsSuccessful($url);
                self::assertSelectorExists('[data-draft-banner]');
                self::assertSelectorExists('meta[name="robots"][content="noindex, nofollow"]');
            }

            // The puzzle card is there, its "add my time" is not: no time is linked to an event that is not public
            $crawler = $browser->request('GET', $urls[1]);
            self::assertStringContainsString(PuzzleFixture::PUZZLE_500_01, (string) $browser->getResponse()->getContent());
            self::assertCount(0, $crawler->filter($addTime));
        }

        // Published, the same page offers it - the assertion above is no blind canary
        $connection->executeStatement('UPDATE competition_series SET is_draft = false, approved_at = ' . TestClock::SQL_NOW . ' WHERE id = :id', ['id' => OrganizationFixture::SERIES_QUIET_PINES_DRAFT]);
        $crawler = $browser->request('GET', $urls[1]);
        self::assertResponseIsSuccessful();
        self::assertSelectorNotExists('[data-draft-banner]');
        self::assertCount(1, $crawler->filter($addTime));

        // An event waiting for approval (published, not a draft) is no preview: 404 for its team too
        $connection->executeStatement('UPDATE competition_series SET approved_at = NULL WHERE id = :id', ['id' => OrganizationFixture::SERIES_QUIET_PINES_DRAFT]);
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_WITH_STRIPE);
        $browser->request('GET', $urls[1]);
        self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND);
    }

    /**
     * The other public doors to an event: the shared round stopwatch names it, a scanned name tag and a "leave" POST
     * redirect to its page - for a draft none of them tells its name or URL to anybody but its team
     */
    public function testNoOtherDoorTellsADraftsNameOrUrl(): void
    {
        $browser = self::createClient();
        $stopwatch = '/en/round-stopwatch/' . OrganizationFixture::ROUND_DRAFT_NIGHT;
        $nameTag = '/en/live/' . OrganizationFixture::COMPETITION_DRAFT_NIGHT . '/p/018d0042-0000-0000-0000-0000000000ff';

        $browser->request('GET', $stopwatch);
        self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND);
        $browser->request('GET', $nameTag);
        self::assertResponseRedirects('/en/events');

        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);
        $browser->request('GET', $stopwatch);
        self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND);
        $browser->request('GET', $nameTag);
        self::assertResponseRedirects('/en/events');
        $browser->request('POST', '/en/leave-event/' . OrganizationFixture::COMPETITION_DRAFT_NIGHT);
        self::assertResponseRedirects('/en/events');

        // Its team projects the stopwatch as before
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_WITH_STRIPE);
        $browser->request('GET', $stopwatch);
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('body', OrganizationFixture::COMPETITION_DRAFT_NIGHT_NAME);
    }

    /**
     * The toolkit's printed tags (line-up, table, round entry - R-review-and-plan.md §1.3) of a draft lead its outsiders
     * to the events list like the name tag - with competitor pages on too (B-qr-competitor-page.md §7)
     */
    public function testNoPrintedTagOfADraftLeadsIntoIt(): void
    {
        $browser = self::createClient();
        $browser->disableReboot();
        $draft = OrganizationFixture::COMPETITION_DRAFT_NIGHT;
        $tags = [
            '/live/' . $draft . '/t/1',
            '/cs/live/' . $draft . '/t/1',
            '/live/' . $draft . '/e/018d0042-0000-0000-0000-0000000000ff',
            '/live/' . $draft . '/g/018d0042-0000-0000-0000-0000000000ff',
        ];

        $router = self::getContainer()->get(UrlGeneratorInterface::class);
        $eventsLists = array_map(static fn (string $locale): string => $router->generate('events', ['_locale' => $locale]), PreferredLocale::LOCALES);

        foreach ([false, true] as $competitorPages) {
            self::getContainer()->get(Connection::class)->executeStatement(
                'UPDATE competition SET competitor_pages = :on WHERE id = :id',
                ['on' => $competitorPages, 'id' => $draft],
                ['on' => ParameterType::BOOLEAN],
            );

            foreach ([null, PlayerFixture::PLAYER_REGULAR] as $viewer) {
                $browser->restart();
                if ($viewer !== null) {
                    TestingLogin::asPlayer($browser, $viewer);
                }

                foreach ($tags as $tag) {
                    $browser->request('GET', $tag);
                    // The events list in the viewer's language - a signed-in player's profile follows the pages they visit
                    self::assertContains($browser->getResponse()->headers->get('Location'), $eventsLists, $tag);
                }
            }
        }
    }

    /**
     * A published item next to the drafts is unchanged: the Lantern series and its published editions answer everybody
     */
    public function testPublishedNeighboursAnswerEverybody(): void
    {
        $browser = self::createClient();

        $browser->request('GET', '/en/series/' . OrganizationFixture::SERIES_LANTERN_NIGHTS_SLUG);
        self::assertResponseIsSuccessful();
        self::assertSelectorNotExists('[data-draft-banner]');

        $browser->request('GET', '/en/series/' . OrganizationFixture::SERIES_LANTERN_NIGHTS_SLUG . '/lantern-night-one');
        self::assertResponseIsSuccessful();
        self::assertSelectorNotExists('[data-draft-banner]');

        $browser->request('GET', '/en/events/lantern-night-one');
        self::assertResponseRedirects('/en/series/' . OrganizationFixture::SERIES_LANTERN_NIGHTS_SLUG . '/lantern-night-one', Response::HTTP_MOVED_PERMANENTLY);

        // A draft organization hides only itself: its published series stays public
        $browser->request('GET', '/en/series/' . OrganizationFixture::SERIES_HARBOR_CLUB_MEETS_SLUG);
        self::assertResponseIsSuccessful();
    }
}
