<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests;

use SpeedPuzzling\Web\Tests\OnlineBroadcast\BroadcastWatchScene;
use SpeedPuzzling\Web\Tests\Services\Leagues\LeagueReaderPartsTest;
use SpeedPuzzling\Web\Services\Leagues\LeagueSnapshots;
use SpeedPuzzling\Web\Tests\Services\Leagues\Ranking\WithRankingData;
use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Clock\ClockInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Exceptions\CompetitionNotEligibleForMarketplace;
use SpeedPuzzling\Web\Message\EnableOnlineJoin;
use SpeedPuzzling\Web\Query\GetAdminQueueCounts;
use SpeedPuzzling\Web\Query\GetCompetitionEvents;
use SpeedPuzzling\Web\Query\GetEventPhotos;
use SpeedPuzzling\Web\Query\GetLeaguePublicHead;
use SpeedPuzzling\Web\Query\GetMarketplaceEvents;
use SpeedPuzzling\Web\Query\GetUpcomingEventsCount;
use SpeedPuzzling\Web\Services\PopularPuzzles;
use SpeedPuzzling\Web\Tests\CompetitionToolkit\DeclaredAdvancementStep;
use SpeedPuzzling\Web\Tests\CompetitionToolkit\PublishedStanding;
use SpeedPuzzling\Web\Tests\DataFixtures\CompetitionFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\CompetitionRoundFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\LeagueFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\OAuth2ClientFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\OfficialResultsFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\OnlineRoundsFixture;
use SpeedPuzzling\Web\Tests\TestDouble\TurnstileHttpMock;
use SpeedPuzzling\Web\Tests\OnlineVenue\OnlineVenueScene;
use SpeedPuzzling\Web\Tests\DataFixtures\OrganizationFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PartnerFinderFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleSolvingTimeFixture;
use SpeedPuzzling\Web\Value\CommunityScope;
use SpeedPuzzling\Web\Value\PopularChipKind;
use SpeedPuzzling\Web\Value\PopularWindow;
use SpeedPuzzling\Web\Tests\Puzzled\YearRecapSeeding;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\Cache\Adapter\FilesystemAdapter;
use Symfony\Component\Cache\Adapter\TraceableAdapter;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Messenger\MessageBusInterface;
use SpeedPuzzling\Web\Tests\HiddenResults\HiddenResultApiCanary;
use SpeedPuzzling\Web\Tests\OnlineTimelapse\OnlineTimelapseScene;
use SpeedPuzzling\Web\Tests\UnofficialResults\UnofficialResultsScene;
use SpeedPuzzling\Web\Tests\OnlineGiveaways\OnlineGiveawaysScene;
use SpeedPuzzling\Web\Tests\OnlineStage\OnlineStageScene;
use SpeedPuzzling\Web\Query\GetPublicOnlineGiveaways;
use SpeedPuzzling\Web\Query\GetRoundCard;
use SpeedPuzzling\Web\Services\Stage\StagePresence;

/**
 * A draft appears on no public surface (docs/features/organizations/README.md "Drafts") - and the read side has no
 * chokepoint, so nothing but a test notices a surface that forgot the rule. For every surface: with the item published
 * (`is_draft = false` by SQL) the surface must show it - or it proves nothing - and as a draft it must not. A guest and a
 * signed-in player who is not on the item's team (PLAYER_REGULAR) see the same; on the events page admins too.
 *
 * Items: a draft one-time event, a draft edition in a published series, an edition of a draft series (and the draft
 * series itself), a draft organization, a past draft event; a surface that shows an item only in another place (the
 * organization page, the past) gets it there by SQL first. **Add every new event-listing surface here.**
 * DraftVisibilityCoverageTest keeps every reader of the event tables decided; DraftPagesTest covers the item pages.
 *
 * Documented exemption: competition displays (`/display/{token}/state|design`, toolkit D-displays-overlays.md §2) work
 * for a draft by their token on purpose - a rehearsal before publishing, the token is the organiser's capability - and
 * are no listing: nothing links to them (CompetitionDisplayStateControllerTest::testADraftEventsDisplayWorksByItsToken).
 * The same for an online event's join link (`/join/{token}`, docs/features/online-competitions/join-link.md §3.4): the
 * wizard creates events as drafts and the organiser shares the link before publishing - the token is the right, a
 * wrong or switched-off one names nothing, and joining puts the draft on no surface
 * (testAnOnlineDraftsJoinLinkWorksOnlyByItsToken).
 */
final class DraftCanaryTest extends WebTestCase
{
    use WithRankingData;

    use OverridesFeatureFlagEnv;
    use PopularPuzzlesSeeding;

    private const string COMPETITION = 'competition';
    private const string SERIES = 'competition_series';
    private const string ORGANIZATION = 'organization';

    private const string EVENTS = '/en/events';
    private const string LANTERN_SERIES_PAGE = '/en/series/' . OrganizationFixture::SERIES_LANTERN_NIGHTS_SLUG;
    private const string HARBOR_SERIES_PAGE = '/en/series/' . OrganizationFixture::SERIES_HARBOR_CLUB_MEETS_SLUG;
    private const string RIVERBEND_PAGE = '/en/organizations/' . OrganizationFixture::ORGANIZATION_RIVERBEND_SLUG;
    private const string PUZZLE_PAGE = '/en/puzzle/' . PuzzleFixture::PUZZLE_3000;
    private const string ADD_TIME = '/en/puzzle-add';
    // The site search's results fragment (docs/features/site-search.md) - the web overlay and the apps' native screen
    private const string SITE_SEARCH = '/en/search/results?q=';
    // The add form's picker list, fetched by the page after it has drawn (AddFormCompetitionsController)
    private const string ADD_TIME_PICKER_LIST = '/en/add-form-competitions.json';
    private const string PICKER_EDITIONS = '/en/competition-picker/editions?q=';
    private const string PICKER_PREVIEW = '/en/competition-picker/series-preview?people=0&series=';
    private const string SITEMAP = '/sitemap-events.xml';
    private const string PARTNER_FINDER_GATE = '/en/partner-finder';
    // Replaced by last year (the clock's) - the past draft is dated in it
    private const string ARCHIVE = '/en/events/archive/{lastYear}';
    private const string QUIET_PINES_UNDER_RIVERBEND = "UPDATE competition_series SET organization_id = :riverbend WHERE id = '" . OrganizationFixture::SERIES_QUIET_PINES_DRAFT . "'";

    /**
     * @param self::COMPETITION|self::SERIES|self::ORGANIZATION $table
     * @param list<string> $setup SQL run first - puts the item where the surface shows it (`:riverbend` = its id)
     */
    #[DataProvider('provideSurfaces')]
    public function testADraftIsOnNoPublicSurface(string $table, string $id, string $url, null|string $viewer, string $needle, null|string $selector = null, array $setup = []): void
    {
        $browser = self::createClient();
        $url = str_replace('{lastYear}', (string) ((int) self::getContainer()->get(ClockInterface::class)->now()->format('Y') - 1), $url);

        foreach ($setup as $statement) {
            self::getContainer()->get(Connection::class)->executeStatement($statement, str_contains($statement, ':riverbend') ? ['riverbend' => OrganizationFixture::ORGANIZATION_RIVERBEND] : []);
        }

        if ($viewer !== null) {
            TestingLogin::asPlayer($browser, $viewer);
        }

        $this->setDraft($table, $id, false);
        self::assertStringContainsString($needle, $this->surface($browser, $url, $selector), 'The surface does not show the item once it is published - it is no canary. Pick a surface/item that does.');

        $this->setDraft($table, $id, true);
        self::assertStringNotContainsString($needle, $this->surface($browser, $url, $selector), 'A draft is shown on a public surface.');
    }

    /**
     * @return iterable<string, array{0: string, 1: string, 2: string, 3: null|string, 4: string, 5?: null|string, 6?: list<string>}>
     */
    public static function provideSurfaces(): iterable
    {
        $draftNight = [self::COMPETITION, OrganizationFixture::COMPETITION_DRAFT_NIGHT];
        $lanternDraft = [self::COMPETITION, OrganizationFixture::EDITION_LANTERN_DRAFT];
        $quietPines = [self::SERIES, OrganizationFixture::SERIES_QUIET_PINES_DRAFT];
        $harborClub = [self::ORGANIZATION, OrganizationFixture::ORGANIZATION_HARBOR_CLUB_DRAFT];
        $draftPast = [self::COMPETITION, OrganizationFixture::COMPETITION_DRAFT_PAST];

        // The events page: the agenda, the series directory and the search index embedded in the page - drafts nowhere,
        // the admins' view included
        foreach (['guest' => null, 'player' => PlayerFixture::PLAYER_REGULAR, 'admin' => PlayerFixture::PLAYER_ADMIN] as $who => $viewer) {
            yield "events page ({$who}) - draft one-time event" => [...$draftNight, self::EVENTS, $viewer, OrganizationFixture::COMPETITION_DRAFT_NIGHT_NAME];
            yield "events page ({$who}) - draft edition of a published series" => [...$lanternDraft, self::EVENTS, $viewer, OrganizationFixture::EDITION_LANTERN_DRAFT_NAME];
            yield "events page ({$who}) - edition of a draft series" => [...$quietPines, self::EVENTS, $viewer, OrganizationFixture::EDITION_QUIET_PINES_1_NAME];
            yield "events page ({$who}) - draft series in the series directory" => [...$quietPines, self::EVENTS, $viewer, OrganizationFixture::SERIES_QUIET_PINES_DRAFT_NAME];
        }

        // Waiting for approval AND a draft: the admins' "Waiting for approval" rows never list it
        yield 'events page (admin) - draft waiting for approval' => [self::COMPETITION, OrganizationFixture::COMPETITION_WILLOW_PENDING_DRAFT, self::EVENTS, PlayerFixture::PLAYER_ADMIN, OrganizationFixture::COMPETITION_WILLOW_PENDING_DRAFT_NAME];

        // The site search: events, series and organizers - drafts nowhere, the admins' view included (the needle is the
        // item's link: the names come back highlighted word by word)
        foreach (['guest' => null, 'player' => PlayerFixture::PLAYER_REGULAR, 'admin' => PlayerFixture::PLAYER_ADMIN] as $who => $viewer) {
            yield "site search ({$who}) - draft one-time event" => [...$draftNight, self::SITE_SEARCH . rawurlencode(OrganizationFixture::COMPETITION_DRAFT_NIGHT_NAME), $viewer, '/' . OrganizationFixture::COMPETITION_DRAFT_NIGHT_SLUG . '"'];
            yield "site search ({$who}) - draft edition of a published series" => [...$lanternDraft, self::SITE_SEARCH . rawurlencode(OrganizationFixture::EDITION_LANTERN_DRAFT_NAME), $viewer, '/' . OrganizationFixture::EDITION_LANTERN_DRAFT_SLUG . '"'];
            yield "site search ({$who}) - edition of a draft series" => [...$quietPines, self::SITE_SEARCH . rawurlencode(OrganizationFixture::EDITION_QUIET_PINES_1_NAME), $viewer, '/' . OrganizationFixture::EDITION_QUIET_PINES_1_SLUG . '"'];
            yield "site search ({$who}) - draft series" => [...$quietPines, self::SITE_SEARCH . rawurlencode(OrganizationFixture::SERIES_QUIET_PINES_DRAFT_NAME), $viewer, '/' . OrganizationFixture::SERIES_QUIET_PINES_DRAFT_SLUG . '"'];
            yield "site search ({$who}) - draft organization" => [...$harborClub, self::SITE_SEARCH . rawurlencode(OrganizationFixture::ORGANIZATION_HARBOR_CLUB_DRAFT_NAME), $viewer, '/' . OrganizationFixture::ORGANIZATION_HARBOR_CLUB_DRAFT_SLUG . '"'];
            yield "site search ({$who}) - past draft event" => [...$draftPast, self::SITE_SEARCH . rawurlencode(OrganizationFixture::COMPETITION_DRAFT_PAST_NAME), $viewer, '/old-harbor-draft-classic"'];
        }

        yield 'calendar view (guest) - draft one-time event' => [...$draftNight, self::EVENTS . '?view=calendar', null, OrganizationFixture::COMPETITION_DRAFT_NIGHT_NAME];

        // "Your events": PLAYER_REGULAR follows the series - a row from before it went back to draft
        yield '"Your events" (player) - edition of a followed draft series' => [...$quietPines, self::EVENTS, PlayerFixture::PLAYER_REGULAR, OrganizationFixture::EDITION_QUIET_PINES_1_NAME, '[data-ev-section="your"]'];

        foreach (['guest' => null, 'player' => PlayerFixture::PLAYER_REGULAR] as $who => $viewer) {
            yield "archive year ({$who}) - past draft event" => [...$draftPast, self::ARCHIVE, $viewer, OrganizationFixture::COMPETITION_DRAFT_PAST_NAME];
            yield "series page ({$who}) - draft edition of the series" => [...$lanternDraft, self::LANTERN_SERIES_PAGE, $viewer, OrganizationFixture::EDITION_LANTERN_DRAFT_NAME];
            yield "organizations directory ({$who}) - draft organization" => [...$harborClub, '/en/organizations', $viewer, OrganizationFixture::ORGANIZATION_HARBOR_CLUB_DRAFT_NAME];

            // The organization page: Coming up, What we run, Past - the draft series moved under Riverbend for it
            yield "organization page ({$who}) - Coming up: draft edition" => [...$lanternDraft, self::RIVERBEND_PAGE, $viewer, OrganizationFixture::EDITION_LANTERN_DRAFT_NAME, '[data-org-coming]'];
            yield "organization page ({$who}) - Coming up: edition of a draft series" => [...$quietPines, self::RIVERBEND_PAGE, $viewer, OrganizationFixture::EDITION_QUIET_PINES_1_NAME, '[data-org-coming]', [self::QUIET_PINES_UNDER_RIVERBEND]];
            yield "organization page ({$who}) - What we run: draft series card" => [...$quietPines, self::RIVERBEND_PAGE, $viewer, OrganizationFixture::SERIES_QUIET_PINES_DRAFT_NAME, '[data-org-run]', [self::QUIET_PINES_UNDER_RIVERBEND]];
            yield "organization page ({$who}) - Past: draft edition" => [...$lanternDraft, self::RIVERBEND_PAGE, $viewer, OrganizationFixture::EDITION_LANTERN_DRAFT_NAME, '[data-org-past]', [self::inThePast(OrganizationFixture::EDITION_LANTERN_DRAFT)]];
            yield "organization page ({$who}) - Past: edition of a draft series" => [...$quietPines, self::RIVERBEND_PAGE, $viewer, OrganizationFixture::EDITION_QUIET_PINES_1_NAME, '[data-org-past]', [self::QUIET_PINES_UNDER_RIVERBEND, self::inThePast(OrganizationFixture::EDITION_QUIET_PINES_1)]];

            // A published series of a draft organization: no "Organized by", no crumb
            yield "series page ({$who}) - \"Organized by\" a draft organization" => [...$harborClub, self::HARBOR_SERIES_PAGE, $viewer, OrganizationFixture::ORGANIZATION_HARBOR_CLUB_DRAFT_NAME, '.ev-organized-by'];
            yield "series page ({$who}) - crumb of a draft organization" => [...$harborClub, self::HARBOR_SERIES_PAGE, $viewer, OrganizationFixture::ORGANIZATION_HARBOR_CLUB_DRAFT_NAME, '.ev-crumbs'];

            // The events page's search index finds a series by its organization's name - never by a draft's
            yield "events page ({$who}) - search index: draft organization's name" => [...$harborClub, self::EVENTS, $viewer, mb_strtolower(OrganizationFixture::ORGANIZATION_HARBOR_CLUB_DRAFT_NAME), 'script[data-events-index]'];
            // Its organizer card, the search's first result (docs/features/events-page/README.md "Organizers")
            yield "events page ({$who}) - search: organizer card of a draft organization" => [...$harborClub, self::EVENTS . '?q=harbor', $viewer, OrganizationFixture::ORGANIZATION_HARBOR_CLUB_DRAFT_NAME, '[data-ev-section="search-organizers"]'];
            // ... and "by …" under a one-time event's agenda row - Riverbend Spring Open moved under the club for it
            yield "events page ({$who}) - agenda row \"by\" a draft organization" => [...$harborClub, self::EVENTS, $viewer, OrganizationFixture::ORGANIZATION_HARBOR_CLUB_DRAFT_NAME, '.ev-agenda', [
                "UPDATE competition SET organization_id = '" . OrganizationFixture::ORGANIZATION_HARBOR_CLUB_DRAFT . "' WHERE id = '" . OrganizationFixture::COMPETITION_RIVERBEND_OPEN . "'",
            ]];
        }

        // The partner finder's gate (docs/features/partner-finder.md "Part D as built"): its picker lists every event with a
        // finder - PartnerFinderEligibility::SQL_QUALIFIES, drafts never (Draft Night has solo rounds only - no finder anyway)
        foreach (['guest' => null, 'player' => PlayerFixture::PLAYER_REGULAR] as $who => $viewer) {
            yield "partner finder gate ({$who}) - draft edition of a published series" => [...$lanternDraft, self::PARTNER_FINDER_GATE, $viewer, OrganizationFixture::EDITION_LANTERN_DRAFT_NAME, '#pfg-event'];
            yield "partner finder gate ({$who}) - edition of a draft series" => [...$quietPines, self::PARTNER_FINDER_GATE, $viewer, OrganizationFixture::EDITION_QUIET_PINES_1_NAME, '#pfg-event'];
        }

        // A logo is inherited (EventLogo: own, else the series', else the organization's - docs/features/organizations/
        // README.md "Logos") only from an organization the viewer may see: a public series and a public one-time event under
        // a draft organization never show its logo - not in the header, the JSON-LD or the add form's picker
        // The needle is the file name: the picker's JSON writes a slash as \/
        $harborLogo = 'harbor-canary-logo.png';
        $harborWithLogo = ["UPDATE organization SET logo = 'organizations/{$harborLogo}' WHERE id = '" . OrganizationFixture::ORGANIZATION_HARBOR_CLUB_DRAFT . "'"];
        $openUnderHarbor = [...$harborWithLogo, "UPDATE competition SET organization_id = '" . OrganizationFixture::ORGANIZATION_HARBOR_CLUB_DRAFT . "' WHERE id = '" . OrganizationFixture::COMPETITION_RIVERBEND_OPEN . "'"];

        foreach (['guest' => null, 'player' => PlayerFixture::PLAYER_REGULAR] as $who => $viewer) {
            yield "series page ({$who}) - logo of a draft organization" => [...$harborClub, self::HARBOR_SERIES_PAGE, $viewer, $harborLogo, null, $harborWithLogo];
            yield "edition page ({$who}) - logo of a draft organization" => [...$harborClub, self::HARBOR_SERIES_PAGE . '/harbor-club-meet-1', $viewer, $harborLogo, null, $harborWithLogo];
            yield "event page ({$who}) - logo of a draft organization" => [...$harborClub, '/en/events/' . OrganizationFixture::COMPETITION_RIVERBEND_OPEN_SLUG, $viewer, $harborLogo, null, $openUnderHarbor];
        }

        yield 'add-time picker - logo of a draft organization on its public series' => [...$harborClub, self::ADD_TIME_PICKER_LIST, PlayerFixture::PLAYER_REGULAR, $harborLogo, null, $harborWithLogo];
        yield 'add-time picker - logo of a draft organization on its public one-time event' => [...$harborClub, self::ADD_TIME_PICKER_LIST, PlayerFixture::PLAYER_REGULAR, $harborLogo, null, $openUnderHarbor];

        // The puzzle of the draft event's round: "used at" (GetPuzzleSummary) - in the guests' part of the page
        yield 'puzzle page (guest) - draft event using the puzzle' => [...$draftNight, self::PUZZLE_PAGE, null, OrganizationFixture::COMPETITION_DRAFT_NIGHT_NAME];
        // ... and its round line in a signed-in player's Details (docs/features/events-page/high-frequency-series.md P24)
        yield 'puzzle page (player) - Details: draft event using the puzzle' => [...$draftNight, self::PUZZLE_PAGE, PlayerFixture::PLAYER_REGULAR, OrganizationFixture::COMPETITION_DRAFT_NIGHT_NAME, '#puzzleDetails'];

        // The analytics studio link of a round (analytics-studio.md §8, S4): its team sees the draft's page, never the link
        yield 'event page (team) - analytics studio link of a draft' => [...$draftNight, '/en/events/' . OrganizationFixture::COMPETITION_DRAFT_NIGHT_SLUG, PlayerFixture::PLAYER_WITH_STRIPE, '/analytics-studio/main-round'];

        // A single round's results shown on the event page (detail-pages.md "Results on the event page") are its team's
        // preview while it is a draft, like its results pages - testADraftsInlineResultsOnItsEventPageAreOnlyItsTeamsPreview

        // "Is this you?" of a scanned name tag (participant-linking.md §6.4, `?participant=`): its team sees the draft's page,
        // never the card - nobody joins or claims a draft
        yield 'event page (team) - "Is this you?" card of a draft' => [...$draftNight, '/en/events/' . OrganizationFixture::COMPETITION_DRAFT_NIGHT_SLUG . '?participant=018d0042-0000-0000-0000-0000000c1a1e', PlayerFixture::PLAYER_WITH_STRIPE, 'data-participant-claim-card', null, [
            "INSERT INTO competition_participant (id, name, country, competition_id, source) VALUES ('018d0042-0000-0000-0000-0000000c1a1e', 'Nora Nightowl', 'cz', '" . OrganizationFixture::COMPETITION_DRAFT_NIGHT . "', 'imported')",
        ]];

        // An organization's collection of a draft organization (organization-collections.md O12): its page answers like a
        // missing collection (a redirect, no surface for this provider) - OrganizationCollectionCanaryTest covers it

        // "Is it one of these?" while a new event is typed (creation-wizard.md "The same event twice"): events near its day
        // and series without a date - online here, so that no country has to be chosen
        $sameEvent = static fn (string $name): string => '/en/new-event/same?online=1&day=15.05.2027&name=' . rawurlencode($name);
        $onTheDay = static fn (string $id): string => "UPDATE competition SET is_online = true, date_from = '2027-05-15', date_to = '2027-05-15' WHERE id = '{$id}'";

        foreach (['player' => PlayerFixture::PLAYER_REGULAR, 'admin' => PlayerFixture::PLAYER_ADMIN] as $who => $viewer) {
            yield "same event ({$who}) - draft one-time event" => [...$draftNight, $sameEvent(OrganizationFixture::COMPETITION_DRAFT_NIGHT_NAME), $viewer, OrganizationFixture::COMPETITION_DRAFT_NIGHT_NAME, null, [$onTheDay(OrganizationFixture::COMPETITION_DRAFT_NIGHT)]];
            yield "same event ({$who}) - draft edition of a published series" => [...$lanternDraft, $sameEvent(OrganizationFixture::EDITION_LANTERN_DRAFT_NAME), $viewer, OrganizationFixture::EDITION_LANTERN_DRAFT_NAME, null, [$onTheDay(OrganizationFixture::EDITION_LANTERN_DRAFT)]];
            yield "same event ({$who}) - edition of a draft series" => [...$quietPines, $sameEvent(OrganizationFixture::EDITION_QUIET_PINES_1_NAME), $viewer, OrganizationFixture::EDITION_QUIET_PINES_1_NAME, null, [$onTheDay(OrganizationFixture::EDITION_QUIET_PINES_1)]];
            yield "same event ({$who}) - draft series without a date" => [...$quietPines, $sameEvent(OrganizationFixture::SERIES_QUIET_PINES_DRAFT_NAME), $viewer, OrganizationFixture::SERIES_QUIET_PINES_DRAFT_NAME, null, [
                "UPDATE competition SET date_from = NULL, date_to = NULL WHERE series_id = '" . OrganizationFixture::SERIES_QUIET_PINES_DRAFT . "'",
                "UPDATE competition_series SET is_online = true WHERE id = '" . OrganizationFixture::SERIES_QUIET_PINES_DRAFT . "'",
            ]];
        }

        yield 'sitemap - draft one-time event' => [...$draftNight, self::SITEMAP, null, '/en/events/' . OrganizationFixture::COMPETITION_DRAFT_NIGHT_SLUG . '<'];
        yield 'sitemap - draft edition' => [...$lanternDraft, self::SITEMAP, null, '/' . OrganizationFixture::EDITION_LANTERN_DRAFT_SLUG . '<'];
        yield 'sitemap - draft series and its editions' => [...$quietPines, self::SITEMAP, null, OrganizationFixture::SERIES_QUIET_PINES_DRAFT_SLUG];
        yield 'sitemap - draft organization' => [...$harborClub, self::SITEMAP, null, OrganizationFixture::ORGANIZATION_HARBOR_CLUB_DRAFT_SLUG];
        yield 'sitemap - past draft event' => [...$draftPast, self::SITEMAP, null, 'old-harbor-draft-classic'];

        // Leagues (leagues PUB): a member event turned draft holds every week it plays in - its teams' people are not
        // shown on any public league surface, and a league with no counted week leaves the sitemap
        $venueB = [self::COMPETITION, LeagueFixture::VENUE_B];
        $league = '/en/leagues/' . LeagueFixture::LEAGUE_PAIRS_SLUG;
        yield 'league page - draft member event' => [...$venueB, $league, null, 'Finn Marsh'];
        yield 'league page (player) - draft member event' => [...$venueB, $league, PlayerFixture::PLAYER_REGULAR, 'Finn Marsh'];
        yield 'league table fragment - draft member event' => [...$venueB, '/en/league-table/' . LeagueFixture::LEAGUE_PAIRS, null, 'Finn Marsh'];
        yield 'league JSON - draft member event' => [...$venueB, '/api/leagues/' . LeagueFixture::LEAGUE_PAIRS, null, 'Finn Marsh'];
        yield 'league embed - draft member event' => [...$venueB, '/embed/league/' . LeagueFixture::LEAGUE_PAIRS, null, 'Finn Marsh'];
        // The parts of a league (side-tables.md): a side's tables, everybody's and one date of it
        foreach (['?table=south', '?table=everybody', '?table=everybody&round=1'] as $query) {
            yield 'league page ' . $query . ' - draft member event' => [...$venueB, $league . $query, null, 'Finn Marsh', null, LeagueReaderPartsTest::sidesByVenueStatements()];
            yield 'league JSON ' . $query . ' - draft member event' => [...$venueB, '/api/leagues/' . LeagueFixture::LEAGUE_PAIRS . $query, null, 'Finn Marsh', null, LeagueReaderPartsTest::sidesByVenueStatements()];
        }
        // The overall table across the divisions (moving-divisions.md Part 3): a draft member event's weeks are in no
        // division's table, so in no overall either
        $overall = ["UPDATE league SET rules = jsonb_set(rules, '{overall}', '{\"key\": \"all_results\", \"params\": {}}') WHERE id = '" . LeagueFixture::LEAGUE_PAIRS . "'"];
        yield 'league page, overall table - draft member event' => [...$venueB, $league, null, 'Finn Marsh', '[data-league-overall]', $overall];
        yield 'league embed, overall table - draft member event' => [...$venueB, '/embed/league/' . LeagueFixture::LEAGUE_PAIRS, null, 'Finn Marsh', '[data-league-overall]', $overall];
        // The page's season facts box: the place of a draft member event's nights is not named
        // "Your puzzle" of the plan (puzzle-plan.md "Who sees the plan"): nothing of a night of a draft member event, not even
        // to a player of the team
        yield 'league page, your puzzle - a draft member event\'s night' => [...$venueB, $league, PlayerFixture::PLAYER_REGULAR, PuzzleFixture::PUZZLE_1000_01, '[data-league-your-puzzle]', LeagueFixture::yourPuzzle(LeagueFixture::VENUE_B, LeagueFixture::ENTRANT_NIGHT_OWLS, PlayerFixture::PLAYER_REGULAR)];

        // A team's people from day one (leagues UI2): a participant of a draft member event is not named on its team
        $roster = [
            "INSERT INTO competition_participant (id, name, source, competition_id) VALUES ('018d0060-0000-0000-0000-000000009921', 'Rory Roster', 'imported', '" . LeagueFixture::VENUE_B . "')",
            "INSERT INTO league_entrant_link (id, kind, via, created_at, substitute, league_id, entrant_id, participant_id) VALUES ('018d0060-0000-0000-0000-000000009922', 'linked', 'organiser', " . TestClock::SQL_NOW . ", false, '" . LeagueFixture::LEAGUE_PAIRS . "', '" . LeagueFixture::ENTRANT_PIECE_KEEPERS . "', '018d0060-0000-0000-0000-000000009921')",
        ];
        yield 'league page - a team\'s person of a draft member event' => [...$venueB, $league, null, 'Rory Roster', null, $roster];
        yield 'league page (player) - a team\'s person of a draft member event' => [...$venueB, $league, PlayerFixture::PLAYER_REGULAR, 'Rory Roster', null, $roster];
        yield 'league table fragment - a team\'s person of a draft member event' => [...$venueB, '/en/league-table/' . LeagueFixture::LEAGUE_PAIRS, null, 'Rory Roster', null, $roster];
        yield 'league JSON - a team\'s person of a draft member event' => [...$venueB, '/api/leagues/' . LeagueFixture::LEAGUE_PAIRS, null, 'Rory Roster', null, $roster];
        yield 'league embed - a team\'s person of a draft member event' => [...$venueB, '/embed/league/' . LeagueFixture::LEAGUE_PAIRS, null, 'Rory Roster', null, $roster];
        $oldMillPlace = ["UPDATE league_week_round SET place = 'Old Mill Back Room' WHERE round_id IN (SELECT id FROM competition_round WHERE competition_id = '" . LeagueFixture::VENUE_B . "')"];
        yield 'league page facts - place of a draft member event' => [...$venueB, $league, null, 'Old Mill Back Room', '[data-league-facts]', $oldMillPlace];
        // "Puzzles this season" (league-division-puzzles): a draft member event's night names no puzzle and feeds no
        // fastest team (Quick Corners' best week 2 time is at venue B; venue B's week 1 gets a puzzle of its own)
        $venueBPuzzle = ["INSERT INTO competition_round_puzzle (id, round_id, puzzle_id, hide_until_round_starts) VALUES ('018d0060-0000-0000-0000-000000009931', '" . LeagueFixture::round('b', 'competitive', 1) . "', '" . PuzzleFixture::PUZZLE_500_01 . "', false)"];
        yield 'league page puzzles - a draft member event\'s night' => [...$venueB, $league, null, 'data-league-puzzle="' . PuzzleFixture::PUZZLE_500_01 . '"', '[data-league-puzzles]', $venueBPuzzle];
        yield 'league table fragment puzzles - a draft member event\'s night' => [...$venueB, '/en/league-table/' . LeagueFixture::LEAGUE_PAIRS, PlayerFixture::PLAYER_REGULAR, 'data-league-puzzle="' . PuzzleFixture::PUZZLE_500_01 . '"', '[data-league-puzzles]', $venueBPuzzle];
        yield 'league page fastest teams - a draft member event\'s time' => [...$venueB, $league, null, 'Quick Corners', '[data-league-puzzles]'];
        yield 'sitemap - league with a draft member event' => [...$venueB, self::SITEMAP, null, '/en/leagues/' . LeagueFixture::LEAGUE_PAIRS_SLUG . '<'];
        // A public home series under a draft organization: the league JSON names no organization (the series page hides
        // that byline too)
        $underHarbor = ["UPDATE competition_series SET organization_id = '" . OrganizationFixture::ORGANIZATION_HARBOR_CLUB_DRAFT . "' WHERE id = '" . LeagueFixture::SERIES_BROOKFIELD . "'"];
        yield 'league JSON - draft organization of the home series' => [self::ORGANIZATION, OrganizationFixture::ORGANIZATION_HARBOR_CLUB_DRAFT, '/api/leagues/' . LeagueFixture::LEAGUE_PAIRS, null, OrganizationFixture::ORGANIZATION_HARBOR_CLUB_DRAFT_NAME, null, $underHarbor];
        yield 'sitemap - league of a draft series' => [self::SERIES, LeagueFixture::SERIES_BROOKFIELD, self::SITEMAP, null, '/en/leagues/' . LeagueFixture::LEAGUE_PAIRS_SLUG . '<'];

        // The add-time form's "Competition / event" picker (docs/features/events-page/high-frequency-series.md "The form"):
        // one-time events and series in the list the page fetches, editions only by typing (S1) or in a series' preview
        // list - and a ?competition= / ?series= pre-selection does not sneak one in
        yield 'add-time picker - draft one-time event' => [...$draftNight, self::ADD_TIME_PICKER_LIST, PlayerFixture::PLAYER_REGULAR, OrganizationFixture::COMPETITION_DRAFT_NIGHT_NAME];
        yield 'add-time picker - draft series' => [...$quietPines, self::ADD_TIME_PICKER_LIST, PlayerFixture::PLAYER_REGULAR, OrganizationFixture::SERIES_QUIET_PINES_DRAFT_NAME];
        yield 'add-time typed search (S1) - draft edition' => [...$lanternDraft, self::PICKER_EDITIONS . rawurlencode(OrganizationFixture::EDITION_LANTERN_DRAFT_NAME), PlayerFixture::PLAYER_REGULAR, OrganizationFixture::EDITION_LANTERN_DRAFT_NAME];
        yield 'add-time typed search (S1) - edition of a draft series' => [...$quietPines, self::PICKER_EDITIONS . rawurlencode(OrganizationFixture::EDITION_QUIET_PINES_1_NAME), PlayerFixture::PLAYER_REGULAR, OrganizationFixture::EDITION_QUIET_PINES_1_NAME];
        // The round hint of the unfinished-result switch names the round and its limit (unfinished-results-plan.md)
        yield 'add-time round hint - draft one-time event' => [...$draftNight, '/en/solving-time-round-hint?puzzlers=1&puzzle=' . PuzzleFixture::PUZZLE_3000 . '&competition=' . OrganizationFixture::COMPETITION_DRAFT_NIGHT, PlayerFixture::PLAYER_REGULAR, '"minutesLimit":90'];
        // "When was it?" names the event and its day (docs/features/event-day-hint.md) - the draft's round moved into the past
        yield 'add-time event day hint - draft one-time event' => [...$draftNight, '/en/solving-time-event-day-hint?people=0&puzzle=' . PuzzleFixture::PUZZLE_3000 . '&competition=' . OrganizationFixture::COMPETITION_DRAFT_NIGHT, PlayerFixture::PLAYER_REGULAR, OrganizationFixture::COMPETITION_DRAFT_NIGHT_NAME, null, [
            "UPDATE competition_round SET starts_at = " . TestClock::SQL_NOW . " - INTERVAL '10 days' WHERE id = '" . OrganizationFixture::ROUND_DRAFT_NIGHT . "'",
        ]];
        yield 'add-time series preview list - draft edition' => [...$lanternDraft, self::PICKER_PREVIEW . OrganizationFixture::SERIES_LANTERN_NIGHTS, PlayerFixture::PLAYER_REGULAR, OrganizationFixture::EDITION_LANTERN_DRAFT_NAME];
        yield 'add-time pre-selection - draft one-time event' => [...$draftNight, self::ADD_TIME . '?competition=' . OrganizationFixture::COMPETITION_DRAFT_NIGHT, PlayerFixture::PLAYER_REGULAR, OrganizationFixture::COMPETITION_DRAFT_NIGHT_NAME];
        yield 'add-time pre-selection - draft edition' => [...$lanternDraft, self::ADD_TIME . '?competition=' . OrganizationFixture::EDITION_LANTERN_DRAFT, PlayerFixture::PLAYER_REGULAR, OrganizationFixture::EDITION_LANTERN_DRAFT_NAME];
        yield 'add-time pre-selection - draft series' => [...$quietPines, self::ADD_TIME . '?series=' . OrganizationFixture::SERIES_QUIET_PINES_DRAFT, PlayerFixture::PLAYER_REGULAR, 'value="series:' . OrganizationFixture::SERIES_QUIET_PINES_DRAFT . '"'];
    }

    public function testApiV1ListsNoDraftAndAnswers404ForOne(): void
    {
        $browser = self::createClient();
        $token = OAuth2TestHelper::createAccessToken($browser, OAuth2ClientFixture::CONFIDENTIAL_CLIENT_ID, OAuth2ClientFixture::CONFIDENTIAL_CLIENT_ID);
        OAuth2TestHelper::addBearerToken($browser, $token);
        $detail = '/api/v1/competitions/' . OrganizationFixture::COMPETITION_DRAFT_NIGHT;

        $this->setDraft(self::COMPETITION, OrganizationFixture::COMPETITION_DRAFT_NIGHT, false);
        $browser->request('GET', '/api/v1/competitions');
        self::assertResponseIsSuccessful();
        self::assertStringContainsString(OrganizationFixture::COMPETITION_DRAFT_NIGHT, (string) $browser->getResponse()->getContent(), 'No canary: the published event is not listed.');
        $browser->request('GET', $detail);
        self::assertResponseIsSuccessful();

        $this->setDraft(self::COMPETITION, OrganizationFixture::COMPETITION_DRAFT_NIGHT, true);
        $browser->request('GET', '/api/v1/competitions');
        self::assertResponseIsSuccessful();
        self::assertStringNotContainsString(OrganizationFixture::COMPETITION_DRAFT_NIGHT, (string) $browser->getResponse()->getContent());
        $browser->request('GET', $detail);
        self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND);
    }

    /**
     * Result photos shown to others (docs/features/result-photos.md §4) follow the same rule for puzzles: a secret
     * competition puzzle before its reveal (`hide_until`) or a placeholder hidden by hand (`hide_image_until`) shows no
     * result photo to anybody but whoever may edit the result - the photo would show the puzzle. Revealed: shown.
     */
    public function testResultPhotosOfAHiddenPuzzleAreOnNoPublicSurfaceUntilTheReveal(): void
    {
        $browser = self::createClient();
        $connection = self::getContainer()->get(Connection::class);
        $timeId = PuzzleSolvingTimeFixture::TIME_08;
        $connection->executeStatement("UPDATE puzzle_solving_time SET finished_puzzle_photo = 'players/owner/secret-cover.jpg' WHERE id = :id", ['id' => $timeId]);
        $connection->executeStatement('INSERT INTO result_media (puzzle_solving_time_id, photos_public, updated_at) VALUES (:id, true, ' . TestClock::SQL_NOW . ')', ['id' => $timeId]);
        $puzzleId = $connection->fetchOne('SELECT puzzle_id FROM puzzle_solving_time WHERE id = :id', ['id' => $timeId]);
        $url = '/en/result/' . $timeId;
        self::assertIsString($puzzleId);
        $photoSurfaces = [
            'puzzle photos grid' => ['/en/puzzle/' . $puzzleId . '/photos', []],
            'player photos grid' => ['/en/player-profile/' . PlayerFixture::PLAYER_REGULAR . '/photos', []],
            'player profile photo row' => ['/en/player-profile/' . PlayerFixture::PLAYER_REGULAR, []],
            'player results' => ['/en/player-results/' . PlayerFixture::PLAYER_REGULAR, []],
            'player results, the next rows' => ['/en/player-result-rows/' . PlayerFixture::PLAYER_REGULAR . '?offset=0', []],
            // An event's Photos page (galleries E1) - the result moved into WJPC 2024 for it; the admin is its team
            'event photos page' => ['/en/events/wjpc-2024/photos', []],
        ];
        $connection->executeStatement('UPDATE puzzle_solving_time SET competition_id = :event WHERE id = :id', ['event' => CompetitionFixture::COMPETITION_WJPC_2024, 'id' => $timeId]);

        foreach ([null, PlayerFixture::PLAYER_ADMIN] as $viewer) {
            $browser->getCookieJar()->clear();
            if ($viewer !== null) {
                TestingLogin::asPlayer($browser, $viewer);
            }

            $connection->executeStatement('UPDATE puzzle SET hide_until = NULL, hide_image_until = NULL WHERE id = :id', ['id' => $puzzleId]);
            $browser->request('GET', $url);
            self::assertResponseIsSuccessful();
            self::assertStringContainsString('secret-cover.jpg', (string) $browser->getResponse()->getContent(), 'No canary: the revealed puzzle shows no photo.');
            // Phase 3: the "See all" grids of the puzzle and of the player, the player's profile row
            foreach ($photoSurfaces as $surface => [$surfaceUrl, $server]) {
                $browser->request('GET', $surfaceUrl, server: $server);
                self::assertResponseIsSuccessful($surface);
                self::assertStringContainsString('secret-cover.jpg', (string) $browser->getResponse()->getContent(), "No canary: the revealed puzzle's {$surface} shows no photo.");
            }

            foreach (['hide_until', 'hide_image_until'] as $column) {
                $connection->executeStatement("UPDATE puzzle SET {$column} = " . TestClock::SQL_NOW . " + INTERVAL '1 day' WHERE id = :id", ['id' => $puzzleId]);
                $browser->request('GET', $url);
                self::assertStringNotContainsString('secret-cover.jpg', (string) $browser->getResponse()->getContent(), "{$column} for " . ($viewer ?? 'a guest'));
                foreach ($photoSurfaces as $surface => [$surfaceUrl, $server]) {
                    $browser->request('GET', $surfaceUrl, server: $server);
                    self::assertStringNotContainsString('secret-cover.jpg', (string) $browser->getResponse()->getContent(), "{$surface}, {$column} for " . ($viewer ?? 'a guest'));
                }
                $connection->executeStatement("UPDATE puzzle SET {$column} = NULL WHERE id = :id", ['id' => $puzzleId]);
            }
        }

        // Whoever may edit the result keeps seeing it
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);
        $connection->executeStatement('UPDATE puzzle SET hide_until = ' . TestClock::SQL_NOW . " + INTERVAL '1 day' WHERE id = :id", ['id' => $puzzleId]);
        $browser->request('GET', $url);
        self::assertStringContainsString('secret-cover.jpg', (string) $browser->getResponse()->getContent());
    }

    /**
     * API v1's series list (GET /api/v1/series, docs/features/events-page/high-frequency-series.md "API v1") - the ids a
     * client links solving times to: a draft series is not among them
     */
    public function testApiV1SeriesListLeavesADraftSeriesOut(): void
    {
        $browser = self::createClient();
        $token = OAuth2TestHelper::createAccessToken($browser, OAuth2ClientFixture::CONFIDENTIAL_CLIENT_ID, OAuth2ClientFixture::CONFIDENTIAL_CLIENT_ID);
        OAuth2TestHelper::addBearerToken($browser, $token);

        $this->setDraft(self::SERIES, OrganizationFixture::SERIES_QUIET_PINES_DRAFT, false);
        $browser->request('GET', '/api/v1/series');
        self::assertResponseIsSuccessful();
        self::assertStringContainsString(OrganizationFixture::SERIES_QUIET_PINES_DRAFT, (string) $browser->getResponse()->getContent(), 'No canary: the published series is not listed.');

        $this->setDraft(self::SERIES, OrganizationFixture::SERIES_QUIET_PINES_DRAFT, true);
        $browser->request('GET', '/api/v1/series');
        self::assertResponseIsSuccessful();
        self::assertStringNotContainsString(OrganizationFixture::SERIES_QUIET_PINES_DRAFT, (string) $browser->getResponse()->getContent());
    }

    /**
     * The marketplace event select and its ?event= filter (GetMarketplaceEvents::SQL_QUALIFIES), the players page's
     * "upcoming events" figure and the admin menu's approval badge - counts and choices, checked at their read model.
     */
    public function testCountsAndChoicesLeaveDraftsOut(): void
    {
        self::createClient();
        $marketplace = self::getContainer()->get(GetMarketplaceEvents::class);
        $upcoming = self::getContainer()->get(GetUpcomingEventsCount::class);
        $adminCounts = self::getContainer()->get(GetAdminQueueCounts::class);

        $this->setDraft(self::COMPETITION, OrganizationFixture::COMPETITION_DRAFT_NIGHT, false);
        self::assertTrue($marketplace->qualifies(OrganizationFixture::COMPETITION_DRAFT_NIGHT), 'No canary: the published event is no marketplace event.');
        self::assertSame(OrganizationFixture::COMPETITION_DRAFT_NIGHT, $marketplace->byId(OrganizationFixture::COMPETITION_DRAFT_NIGHT)->competitionId);
        $publishedCount = $upcoming->forScope(CommunityScope::world());

        $this->setDraft(self::COMPETITION, OrganizationFixture::COMPETITION_DRAFT_NIGHT, true);
        self::assertFalse($marketplace->qualifies(OrganizationFixture::COMPETITION_DRAFT_NIGHT));
        self::assertSame($publishedCount - 1, $upcoming->forScope(CommunityScope::world()), 'The players page counts a draft among the upcoming events.');

        try {
            $marketplace->byId(OrganizationFixture::COMPETITION_DRAFT_NIGHT);
            self::fail('A draft is offered as a marketplace event.');
        } catch (CompetitionNotEligibleForMarketplace) {
            // A draft is no marketplace event
        }

        // Waiting for approval and drafts: counted once published, never before
        $draftCount = $adminCounts->forViewer(true)->competitionApprovals;
        $this->setDraft(self::COMPETITION, OrganizationFixture::COMPETITION_WILLOW_PENDING_DRAFT, false);
        $this->setDraft(self::ORGANIZATION, OrganizationFixture::ORGANIZATION_CEDAR_PENDING_DRAFT, false);
        self::assertSame((int) $draftCount + 2, $adminCounts->forViewer(true)->competitionApprovals, 'No canary: published pending items are not counted.');
    }

    /**
     * The puzzle database's "popular now" view (docs/features/puzzle-overview/popular-puzzles.md): a row's event chip and
     * "At events this week" name an event only while it is public - a draft one-time event, and an edition of a draft
     * series (its results belong to the series). Turned back into a draft after the entries were built, it is gone on
     * the very next read (the read-time guard); after the next refresh too.
     */
    public function testThePopularViewNamesNoDraftEvent(): void
    {
        self::createClient();
        self::quietFixtures();
        self::clearPopularCache();
        $popular = self::getContainer()->get(PopularPuzzles::class);

        try {
            foreach (
                [
                [self::COMPETITION, OrganizationFixture::COMPETITION_DRAFT_NIGHT, OrganizationFixture::COMPETITION_DRAFT_NIGHT, OrganizationFixture::COMPETITION_DRAFT_NIGHT_NAME],
                [self::SERIES, OrganizationFixture::SERIES_QUIET_PINES_DRAFT, OrganizationFixture::EDITION_QUIET_PINES_1, OrganizationFixture::SERIES_QUIET_PINES_DRAFT_NAME],
                ] as [$table, $draftId, $competitionId, $name]
            ) {
                self::quietFixtures();
                // "At events this week" names only an event that took place this week - the fixture's is still to come
                self::moveEventIntoThisWeek($competitionId);
                $puzzleId = self::seedPopularPuzzle('Draft canary puzzle ' . $table);
                self::seedPopularResults($puzzleId, self::seedPopularPlayers(6), competitionId: $competitionId);

                $this->setDraft($table, $draftId, false);
                $popular->refresh();
                // Picked, so the thin week is not swapped for all time
                $view = $popular->view(PopularWindow::Week);
                $row = array_values(array_filter($view->list->entries ?? [], static fn ($entry): bool => $entry->puzzle->puzzleId === $puzzleId))[0] ?? null;
                self::assertSame(PopularChipKind::Event, $row?->chip?->kind, 'No canary: the published event is not the chip.');
                self::assertSame($name, $row->chip->event?->name);
                self::assertSame($name, $view->strips->eventsThisWeek[0]->event->name ?? null, 'No canary: the published event is not at events this week.');

                $this->setDraft($table, $draftId, true);
                self::assertStringNotContainsString($name, serialize($popular->view(PopularWindow::Week)), 'A draft is named by the popular view (cached entries).');
                $popular->refresh();
                self::assertStringNotContainsString($name, serialize($popular->view(PopularWindow::Week)), 'A draft is named by the popular view (refreshed).');
            }
        } finally {
            self::clearPopularCache();
        }
    }

    /**
     * An event's tag is named after it: while the event is a draft, waits for approval or was rejected, its puzzle's page
     * and list row do not name it - for a guest, a player and the event's own organiser alike - and the Competition filter
     * finds nothing by it (GetTags::sqlMayBeNamed())
     */
    public function testTheTagOfAnEventThatIsNotPublicIsNamedNowhere(): void
    {
        $browser = self::createClient();
        $database = self::getContainer()->get(Connection::class);
        $tagId = Uuid::uuid7()->toString();
        $puzzleId = PuzzleFixture::PUZZLE_1000_04;
        $now = TestClock::SQL_NOW;
        $database->executeStatement("INSERT INTO tag (id, name) VALUES (:id, 'Canary Meadow Cup')", ['id' => $tagId]);
        $database->executeStatement('UPDATE competition SET tag_id = :tag WHERE id = :id', ['tag' => $tagId, 'id' => CompetitionFixture::COMPETITION_UNAPPROVED]);
        $database->executeStatement('INSERT INTO tag_puzzle (tag_id, puzzle_id) VALUES (:tag, :puzzle)', ['tag' => $tagId, 'puzzle' => $puzzleId]);
        $page = '/en/puzzle/' . $puzzleId;
        $list = '/en/puzzle-search-items?offset=0&search=' . rawurlencode('Puzzle 9');
        $filter = '/en/puzzle-search-items?offset=0&tag=' . $tagId;
        $row = static function (string $url) use ($browser, $puzzleId): string {
            $browser->request('GET', $url);
            self::assertResponseIsSuccessful();
            /** @var array{html: string} $answer */
            $answer = json_decode((string) $browser->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR);
            $found = (new Crawler($answer['html']))->filter('#puzzle-list-item-' . $puzzleId);

            return $found->count() > 0 ? $found->outerHtml() : '';
        };

        // The canary: once the event is public, all three know it
        $database->executeStatement("UPDATE competition SET approved_at = {$now} WHERE id = :id", ['id' => CompetitionFixture::COMPETITION_UNAPPROVED]);
        self::assertStringContainsString('Unapproved Puzzle Event', $this->surface($browser, $page, null), 'No canary: the puzzle page does not name the public event.');
        self::assertStringContainsString('Canary Meadow Cup', $row($list), 'No canary: the list row does not name the public event\'s tag.');
        self::assertNotSame('', $row($filter), 'No canary: the filter does not find the public event\'s puzzle.');

        $states = [
            'a draft' => 'is_draft = true',
            'waiting for approval' => 'approved_at = NULL, is_draft = false',
            'rejected' => "approved_at = {$now}, rejected_at = {$now}",
        ];

        foreach ($states as $state => $set) {
            $database->executeStatement("UPDATE competition SET {$set} WHERE id = :id", ['id' => CompetitionFixture::COMPETITION_UNAPPROVED]);

            // PLAYER_REGULAR organises this event
            foreach ([null, PlayerFixture::PLAYER_PRIVATE, PlayerFixture::PLAYER_REGULAR] as $viewer) {
                $viewer === null ? $browser->getCookieJar()->clear() : TestingLogin::asPlayer($browser, $viewer);

                self::assertDoesNotMatchRegularExpression('/Canary Meadow Cup|Unapproved Puzzle Event/', $this->surface($browser, $page, 'main'), "The puzzle page names an event that is {$state}.");
                $listRow = $row($list);
                self::assertNotSame('', $listRow);
                self::assertStringNotContainsString('Canary Meadow Cup', $listRow, "A list row names an event that is {$state}.");
                self::assertSame('', $row($filter), "The filter finds the puzzle of an event that is {$state}.");
            }
        }
    }

    /**
     * The same on the rendered page (`/en/puzzle`): a draft event is named neither by "At events this week" (nor its
     * card's place or logo), a row's chip, nor a row's "Used at N competitions" line (its tags, cached with the lists -
     * All time's first page included) - turned back into a draft after the refresh, the next render leaves it out; the
     * same for an event no longer approved
     */
    public function testThePuzzleDatabaseStartingViewNamesNoDraftEvent(): void
    {
        $browser = self::createClient();
        self::quietFixtures();
        self::clearPopularCache();
        $database = self::getContainer()->get(Connection::class);
        $name = OrganizationFixture::COMPETITION_DRAFT_NIGHT_NAME;
        $draftId = OrganizationFixture::COMPETITION_DRAFT_NIGHT;

        try {
            $this->setDraft(self::COMPETITION, $draftId, false);
            // "At events this week" names only an event that took place this week - the fixture's is still to come
            self::moveEventIntoThisWeek($draftId);

            // Its tag, named like the event (SetCompetitionPuzzles), on a week row and on All time's first row
            $tagId = Uuid::uuid7()->toString();
            $database->executeStatement('INSERT INTO tag (id, name) VALUES (:id, :name)', ['id' => $tagId, 'name' => $name]);
            $database->executeStatement('UPDATE competition SET tag_id = :tag WHERE id = :id', ['tag' => $tagId, 'id' => $draftId]);
            // The events card's place and logo
            $database->executeStatement("UPDATE competition SET location = 'Draftwood Hollow', logo = 'competitions/draft-canary-logo.png', is_online = false WHERE id = :id", ['id' => $draftId]);

            $weekRow = self::seedPopularPuzzle('Draft canary week row');
            self::seedPopularResults($weekRow, self::seedPopularPlayers(6), competitionId: $draftId);
            $allTimeRow = self::seedPopularPuzzle('Draft canary all time row');
            self::seedAllTimeSolvedCount($allTimeRow);

            foreach ([$weekRow, $allTimeRow] as $puzzleId) {
                $database->executeStatement('INSERT INTO tag_puzzle (tag_id, puzzle_id) VALUES (:tag, :puzzle)', ['tag' => $tagId, 'puzzle' => $puzzleId]);
            }

            self::getContainer()->get(PopularPuzzles::class)->refresh();

            // The canary: published, it is named - at events this week, the row's chip, All time's row
            $week = $browser->request('GET', '/en/puzzle?period=week');
            self::assertResponseIsSuccessful();
            self::assertStringContainsString($name, $week->filter('#popular-strip-events')->text(), 'No canary: the published event is not at events this week.');
            self::assertStringContainsString('Draftwood Hollow', $week->filter('#popular-strip-events')->text(), 'No canary: the card does not show its place.');
            self::assertStringContainsString('draft-canary-logo', $week->filter('#popular-strip-events')->html(), 'No canary: the card does not show its logo.');
            self::assertStringContainsString($name, $week->filter('#puzzle-list-item-' . $weekRow . ' [data-popular-chip="event"]')->attr('title') ?? '', 'No canary: the published event is not the row\'s chip.');
            $allTime = $browser->request('GET', '/en/puzzle?period=all-time');
            self::assertStringContainsString($name, $allTime->filter('#puzzle-list-item-' . $allTimeRow)->outerHtml(), 'No canary: All time\'s row does not name the published event\'s tag.');

            $this->setDraft(self::COMPETITION, $draftId, true);

            foreach (['/en/puzzle?period=week', '/en/puzzle?period=month', '/en/puzzle?period=all-time', '/en/puzzle'] as $url) {
                $html = $this->surface($browser, $url, null);
                self::assertStringNotContainsString($name, $html, "{$url} names a draft event (cached entries).");
                self::assertStringNotContainsString('Draftwood Hollow', $html, "{$url} shows a draft event's place.");
                self::assertStringNotContainsString('draft-canary-logo', $html, "{$url} shows a draft event's logo.");
            }

            // Published but no longer approved: the same
            $this->setDraft(self::COMPETITION, $draftId, false);
            $database->executeStatement('UPDATE competition SET approved_at = NULL WHERE id = :id', ['id' => $draftId]);
            $html = $this->surface($browser, '/en/puzzle?period=week', null);
            self::assertStringNotContainsString('Draftwood Hollow', $html, 'An unapproved event\'s place is shown.');
            self::assertStringNotContainsString('draft-canary-logo', $html, 'An unapproved event\'s logo is shown.');
        } finally {
            self::clearPopularCache();
        }
    }

    public function testTheApprovalQueueNeverListsADraft(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_ADMIN);

        $this->setDraft(self::COMPETITION, OrganizationFixture::COMPETITION_WILLOW_PENDING_DRAFT, false);
        $browser->request('GET', '/admin/competition-approvals');
        self::assertResponseIsSuccessful();
        self::assertStringContainsString(OrganizationFixture::COMPETITION_WILLOW_PENDING_DRAFT_NAME, (string) $browser->getResponse()->getContent(), 'No canary: the published pending event is not in the queue.');

        $this->setDraft(self::COMPETITION, OrganizationFixture::COMPETITION_WILLOW_PENDING_DRAFT, true);
        $browser->request('GET', '/admin/competition-approvals');
        self::assertResponseIsSuccessful();
        $content = (string) $browser->getResponse()->getContent();
        self::assertStringNotContainsString(OrganizationFixture::COMPETITION_WILLOW_PENDING_DRAFT_NAME, $content);
        self::assertStringNotContainsString(OrganizationFixture::ORGANIZATION_CEDAR_PENDING_DRAFT_NAME, $content);
    }

    public function testNobodyCanJoinADraft(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);

        foreach (['GET', 'POST'] as $method) {
            $browser->request($method, '/en/join-event/' . OrganizationFixture::COMPETITION_DRAFT_NIGHT, $method === 'POST' ? ['self_join' => '1'] : []);
            self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND);
        }

        // Its team neither: joining needs a publicly visible event (README P17)
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_WITH_STRIPE);
        $browser->request('GET', '/en/join-event/' . OrganizationFixture::COMPETITION_DRAFT_NIGHT);
        self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND);

        self::assertSame(0, self::getContainer()->get(Connection::class)->fetchOne(
            'SELECT COUNT(*) FROM competition_participant WHERE competition_id = :id',
            ['id' => OrganizationFixture::COMPETITION_DRAFT_NIGHT],
        ));
    }

    /**
     * "Your event is live" (docs/features/live-event-shortcut.md): a draft running today is its team's pill only - never
     * a participant's who may not edit it
     */
    public function testTheLiveEventPillNamesADraftOnlyToItsTeam(): void
    {
        $browser = self::createClient();
        $connection = self::getContainer()->get(Connection::class);
        $connection->executeStatement(
            "UPDATE competition_round SET starts_at = TIMESTAMP '2026-10-14 17:00:00', timezone = 'Europe/Prague' WHERE id = :id",
            ['id' => OrganizationFixture::ROUND_DRAFT_NIGHT],
        );
        $connection->executeStatement(
            "INSERT INTO competition_participant (id, name, competition_id, player_id, connected_at, source) VALUES (:id, 'Pat', :competition, :player, " . TestClock::SQL_NOW . ", 'self_joined')",
            ['id' => Uuid::uuid7()->toString(), 'competition' => OrganizationFixture::COMPETITION_DRAFT_NIGHT, 'player' => PlayerFixture::PLAYER_PRIVATE],
        );

        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_PRIVATE);
        self::assertStringNotContainsString(OrganizationFixture::COMPETITION_DRAFT_NIGHT_NAME, $this->surface($browser, '/en/faq', 'body > .live-event-pill'));

        // Its creator: the manage page of the draft
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_WITH_STRIPE);
        $pill = $this->surface($browser, '/en/faq', 'body > .live-event-pill');
        self::assertStringContainsString(OrganizationFixture::COMPETITION_DRAFT_NIGHT_NAME, $pill);
        self::assertStringContainsString('/en/manage-event/' . OrganizationFixture::COMPETITION_DRAFT_NIGHT, $pill);
    }

    public function testNobodyCanFollowADraftAndTheFlashNamesNone(): void
    {
        $browser = self::createClient();
        // Nobody - admins neither: a follow needs a publicly visible target
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_ADMIN);

        $this->postFollow($browser, '/en/follow-event', 'competition:' . OrganizationFixture::COMPETITION_DRAFT_NIGHT, json: true);
        self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND);

        $this->postFollow($browser, '/en/follow-event', 'series:' . OrganizationFixture::SERIES_QUIET_PINES_DRAFT, json: true);
        self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND);

        $this->postFollow($browser, '/en/follow-event', 'organization:' . OrganizationFixture::ORGANIZATION_HARBOR_CLUB_DRAFT, json: true);
        self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND);

        // Unfollowing a draft the player never followed: the flash does not tell its name
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);
        $this->postFollow($browser, '/en/unfollow-event', 'competition:' . OrganizationFixture::COMPETITION_DRAFT_NIGHT, return: '/en/events');
        self::assertResponseRedirects('/en/events');
        $browser->followRedirect();
        self::assertStringNotContainsString(OrganizationFixture::COMPETITION_DRAFT_NIGHT_NAME, (string) $browser->getResponse()->getContent());
        self::assertSelectorTextContains('[data-flash]', 'You no longer follow it.');

        // ... while a series they did follow before it went back to draft is theirs to know
        $this->postFollow($browser, '/en/unfollow-event', 'series:' . OrganizationFixture::SERIES_QUIET_PINES_DRAFT, return: '/en/events');
        $browser->followRedirect();
        self::assertSelectorTextContains('[data-flash]', 'You no longer follow ' . OrganizationFixture::SERIES_QUIET_PINES_DRAFT_NAME);
    }

    public function testTheApiRefusesATimeInARoundOfADraft(): void
    {
        $browser = self::createClient();
        PatTestHelper::addBearerToken($browser, PatTestHelper::createToken($browser, PlayerFixture::PLAYER_REGULAR));

        $browser->request(
            'POST',
            '/api/v1/me/solving-times',
            server: ['CONTENT_TYPE' => 'application/json'],
            content: (string) json_encode([
                'puzzle_id' => PuzzleFixture::PUZZLE_3000,
                'time' => '50:00',
                'round_id' => OrganizationFixture::ROUND_DRAFT_NIGHT,
            ]),
        );

        self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND);
        self::assertSame(0, self::getContainer()->get(Connection::class)->fetchOne(
            'SELECT COUNT(*) FROM puzzle_solving_time WHERE competition_id = :id',
            ['id' => OrganizationFixture::COMPETITION_DRAFT_NIGHT],
        ));
    }

    public function testAnOnlineDraftsJoinLinkWorksOnlyByItsToken(): void
    {
        $browser = self::createClient(server: ['HTTPS' => 'on']);
        $connection = self::getContainer()->get(Connection::class);
        $competitionId = OnlineRoundsFixture::COMPETITION_ONLINE_TEST_CUP;
        self::assertTrue((bool) $connection->fetchOne('SELECT is_draft FROM competition WHERE id = :id', ['id' => $competitionId]));
        self::getContainer()->get(MessageBusInterface::class)->dispatch(new EnableOnlineJoin($competitionId));
        $token = $connection->fetchOne('SELECT online_join_token FROM competition WHERE id = :id', ['id' => $competitionId]);
        self::assertIsString($token);
        $name = $connection->fetchOne('SELECT name FROM competition WHERE id = :id', ['id' => $competitionId]);
        self::assertIsString($name);

        $browser->request('GET', '/en/join/' . $token);
        self::assertResponseIsSuccessful();
        self::assertStringContainsString($name, (string) $browser->getResponse()->getContent());

        // Base58 includes 'x' and 'y': swap the last character for whichever of the two it is not, or a token
        // ending in 'x' would be "tampered" into itself (1 run in 58).
        $browser->request('GET', '/en/join/' . substr($token, 0, -1) . (str_ends_with($token, 'x') ? 'y' : 'x'));
        self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND);
        self::assertStringNotContainsString($name, (string) $browser->getResponse()->getContent());

        $browser->request('GET', '/en/events');
        self::assertStringNotContainsString($name, (string) $browser->getResponse()->getContent());
    }

    /**
     * The online venue (docs/features/online-competitions/venue.md §3, §8) never names a draft: not its event before or
     * after the passcode, not as the next date, not behind the lasting results link - and before the passcode it names a
     * draft organisation by nothing but "Online competition". The venue scene makes the online draft public first, then
     * turns it back into a draft.
     */
    public function testTheOnlineVenueNeverNamesADraft(): void
    {
        $browser = self::createClient(server: ['HTTPS' => 'on', 'HTTP_ORIGIN' => 'https://localhost']);
        $connection = self::getContainer()->get(Connection::class);
        OnlineVenueScene::build($connection, self::getContainer()->get(MessageBusInterface::class));
        OnlineVenueScene::addTeamRound($connection, self::getContainer()->get(MessageBusInterface::class), 'Secret pairs');
        // Its question about partners (the server's answer to the check-in step) names the round while it is public - else no canary
        $browser->request('POST', '/en/play/' . OnlineVenueScene::SLUG, ['_token' => 'csrf-token', 'act' => 'check_in', 'event' => OnlineVenueScene::COMPETITION, 'name' => 'Nova Newcomer', 'passcode' => OnlineVenueScene::PASSCODE, 'cf-turnstile-response' => TurnstileHttpMock::PASSING_VENUE_TOKEN]);
        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
        self::assertStringContainsString('Secret pairs', (string) $browser->getResponse()->getContent());
        $browser->getCookieJar()->clear();
        $connection->executeStatement('UPDATE competition SET is_draft = true WHERE id = :id', ['id' => OnlineVenueScene::COMPETITION]);
        $connection->executeStatement('UPDATE competition_round SET results_published_at = ' . TestClock::SQL_NOW . ' WHERE id = :id', ['id' => OnlineVenueScene::SOLO]);
        $connection->executeStatement('UPDATE competition_participant_round SET result_seconds = 3000 WHERE id = :id', ['id' => OnlineRoundsFixture::ENTRY_ANONYMOUS]);
        $name = 'Online Test Cup';

        $browser->request('GET', '/en/play/' . OnlineVenueScene::SLUG);
        self::assertResponseIsSuccessful();
        self::assertStringNotContainsString($name, (string) $browser->getResponse()->getContent());
        self::assertStringNotContainsString('Secret pairs', (string) $browser->getResponse()->getContent());

        $browser->request('POST', '/en/play/' . OnlineVenueScene::SLUG, ['_token' => 'csrf-token', 'action' => 'check_in', 'event' => OnlineVenueScene::COMPETITION, 'name' => 'Arthur Anonymous', 'passcode' => OnlineVenueScene::PASSCODE, 'cf-turnstile-response' => TurnstileHttpMock::PASSING_VENUE_TOKEN]);
        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
        self::assertStringNotContainsString($name, (string) $browser->getResponse()->getContent());
        self::assertStringNotContainsString('Secret pairs', (string) $browser->getResponse()->getContent());
        // ... nor the partner step's answer, nor a new name (the one the public event asked about its pairs above)
        foreach ([['name' => 'Nova Newcomer'], ['name' => 'Nova Newcomer', 'partner_step' => '1', 'teams_later' => '1']] as $extra) {
            $browser->request('POST', '/en/play/' . OnlineVenueScene::SLUG, $extra + ['_token' => 'csrf-token', 'act' => 'check_in', 'event' => OnlineVenueScene::COMPETITION, 'passcode' => OnlineVenueScene::PASSCODE, 'cf-turnstile-response' => TurnstileHttpMock::PASSING_VENUE_TOKEN]);
            self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
            self::assertStringNotContainsString($name, (string) $browser->getResponse()->getContent());
            self::assertStringNotContainsString('Secret pairs', (string) $browser->getResponse()->getContent());
        }

        // Later: not as the next date either
        $connection->executeStatement('UPDATE competition_round SET starts_at = ' . TestClock::SQL_NOW . " + INTERVAL '3 days' WHERE id = :id", ['id' => OnlineVenueScene::SOLO]);
        $browser->request('GET', '/en/play/' . OnlineVenueScene::SLUG);
        self::assertStringNotContainsString($name, (string) $browser->getResponse()->getContent());

        $browser->request('GET', '/play/' . OnlineVenueScene::SLUG . '/results');
        self::assertResponseIsSuccessful();
        self::assertStringNotContainsString($name, (string) $browser->getResponse()->getContent());

        // A draft organisation's name is not on the page before the passcode
        $connection->executeStatement('UPDATE organization SET is_draft = true WHERE id = :id', ['id' => OnlineVenueScene::ORGANIZATION]);
        $browser->request('GET', '/en/play/' . OnlineVenueScene::SLUG);
        self::assertStringNotContainsString(OrganizationFixture::ORGANIZATION_RIVERBEND_NAME, (string) $browser->getResponse()->getContent());
    }

    /**
     * "Send your time" on the venue (venue-parts.md §5): a draft's ended round is not offered and not named - neither
     * on the send page nor by the link on the venue's page
     */
    public function testSendingATimeAfterwardsNeverNamesADraft(): void
    {
        $browser = self::createClient(server: ['HTTPS' => 'on', 'HTTP_ORIGIN' => 'https://localhost']);
        $connection = self::getContainer()->get(Connection::class);
        OnlineVenueScene::build($connection, self::getContainer()->get(MessageBusInterface::class));
        UnofficialResultsScene::ended($connection);

        $browser->request('GET', '/en/play/' . OnlineVenueScene::SLUG . '/send-your-time');
        self::assertStringContainsString('Online Round', (string) $browser->getResponse()->getContent(), 'The published event is not offered - no canary.');

        $connection->executeStatement('UPDATE competition SET is_draft = true WHERE id = :id', ['id' => OnlineVenueScene::COMPETITION]);
        $browser->request('GET', '/en/play/' . OnlineVenueScene::SLUG . '/send-your-time');
        self::assertResponseIsSuccessful();
        $content = (string) $browser->getResponse()->getContent();
        self::assertStringNotContainsString('Online Test Cup', $content);
        self::assertStringNotContainsString('Online Round', $content);
        $browser->request('GET', '/en/play/' . OnlineVenueScene::SLUG);
        self::assertStringNotContainsString('data-unofficial-send-link', (string) $browser->getResponse()->getContent());
    }

    /**
     * The live board of an online round (venue-parts.md §2, `/api/compete/{token}/board`): behind a personal link (the
     * link is the right, as on the compete page - a draft's test run included), and its shared answer never names the
     * event, its round or its puzzle - so a draft has nothing to leak there
     */
    public function testTheLiveBoardOfADraftNamesNothingOfIt(): void
    {
        $browser = self::createClient();
        $database = self::getContainer()->get(Connection::class);
        $database->executeStatement('UPDATE competition SET is_draft = true WHERE id = :id', ['id' => OnlineRoundsFixture::COMPETITION_ONLINE_TEST_CUP]);
        $database->executeStatement('UPDATE competition_participant_round SET result_seconds = 900 WHERE id = :id', ['id' => OnlineRoundsFixture::ENTRY_ANONYMOUS]);
        self::getContainer()->get(\SpeedPuzzling\Web\Services\OnlineRounds\OnlineBoard::class)->forget(OnlineRoundsFixture::ROUND_ONLINE_SOLO);
        self::getContainer()->get(\SpeedPuzzling\Web\Services\OnlineRounds\OnlineAccessLight::class)->forget(OnlineRoundsFixture::TOKEN_CONNECTED);

        $browser->request('GET', '/api/compete/' . OnlineRoundsFixture::TOKEN_CONNECTED . '/board');
        $content = (string) $browser->getResponse()->getContent();

        if ($browser->getResponse()->isSuccessful()) {
            self::assertStringContainsString(OnlineRoundsFixture::PARTICIPANT_ANONYMOUS, $content, 'No row - no canary.');
        }

        foreach (['Online Test Cup', 'Online Round', OnlineRoundsFixture::COMPETITION_ONLINE_TEST_CUP, 'online-test-cup'] as $never) {
            self::assertStringNotContainsStringIgnoringCase($never, $content);
        }
    }

    /**
     * The lounge of an online event day (venue-parts.md §4, `/api/compete/{token}/venue` and `/lounge`): behind a personal
     * link like the board, and neither answer names the event, its round or carries the event's id (the lounge's key
     * holds it - it stays on the server) - a draft's test run included
     */
    public function testTheLoungeOfADraftNamesNothingOfIt(): void
    {
        $browser = self::createClient();
        $database = self::getContainer()->get(Connection::class);
        $database->executeStatement('UPDATE competition SET is_draft = true WHERE id = :id', ['id' => OnlineRoundsFixture::COMPETITION_ONLINE_TEST_CUP]);
        // The lounge is open: the round began half an hour ago, its clock not running - nobody is still solving
        $database->executeStatement("UPDATE competition_round SET starts_at = '2026-10-14 11:30:00', stopwatch_status = 'stopped', stopwatch_started_at = '2026-10-14 11:30:00', stopwatch_stopped_at = '2026-10-14 11:40:00' WHERE id = :id", ['id' => OnlineRoundsFixture::ROUND_ONLINE_SOLO]);
        $round = self::getContainer()->get(\SpeedPuzzling\Web\Repository\CompetitionRoundRepository::class)->get(OnlineRoundsFixture::ROUND_ONLINE_SOLO);
        $scope = \SpeedPuzzling\Web\Value\LiveVideoScope::hall($round)->value;
        $database->executeStatement(
            "INSERT INTO online_message (id, competition_id, round_id, channel, kind, participant_id, author_id, text, received_at, seq, scope, scope_seq)
             VALUES (gen_uuid_v7(), :competition, :round, 'lounge', 'text', :participant, NULL, 'Hello lounge', " . TestClock::SQL_NOW . ', NULL, :scope, 1)',
            ['competition' => OnlineRoundsFixture::COMPETITION_ONLINE_TEST_CUP, 'round' => OnlineRoundsFixture::ROUND_ONLINE_SOLO, 'participant' => OnlineRoundsFixture::PARTICIPANT_ANONYMOUS, 'scope' => $scope],
        );
        self::getContainer()->get(\SpeedPuzzling\Web\Services\OnlineRounds\OnlineAccessLight::class)->forget(OnlineRoundsFixture::TOKEN_CONNECTED);

        foreach (['venue', 'lounge'] as $endpoint) {
            $browser->request('GET', '/api/compete/' . OnlineRoundsFixture::TOKEN_CONNECTED . '/' . $endpoint);
            self::assertResponseIsSuccessful($endpoint);
            $content = (string) $browser->getResponse()->getContent();

            if ($endpoint === 'lounge') {
                self::assertStringContainsString('Hello lounge', $content, 'No line - no canary.');
            }

            foreach (['Online Test Cup', 'Online Round', OnlineRoundsFixture::COMPETITION_ONLINE_TEST_CUP, 'online-test-cup'] as $never) {
                self::assertStringNotContainsStringIgnoringCase($never, $content, $endpoint);
            }
        }
    }

    /**
     * "Watch the stage" and the studio's old watch addresses (venue-parts.md §3 "As built: S"; phase-1b.md §5
     * `online_watch`, `online_watch_people`, `online_watch_puzzle`): the page, its state, people and key - a page of an
     * event's own, so not a list: open to anybody once the event is published and allows spectators, a 404 for a guest
     * and a player off its team while it is a draft (or its series is). Both items get online timing with live video
     * and "Allow spectators" by SQL.
     */
    public function testTheWatchPageOfADraftIsNotThere(): void
    {
        $browser = self::createClient();
        $connection = self::getContainer()->get(Connection::class);
        $draftNight = [self::COMPETITION, OrganizationFixture::COMPETITION_DRAFT_NIGHT, OrganizationFixture::ROUND_DRAFT_NIGHT, OrganizationFixture::COMPETITION_DRAFT_NIGHT_NAME];

        // An edition of the draft series gets a round of its own
        $quietPinesRound = Uuid::uuid7()->toString();
        $connection->executeStatement(
            "INSERT INTO competition_round (id, competition_id, name, minutes_limit, starts_at, slug) VALUES (:id, :edition, 'Quiet Pines Round', 60, " . TestClock::SQL_NOW . " + INTERVAL '10 days', 'quiet-pines-round')",
            ['id' => $quietPinesRound, 'edition' => OrganizationFixture::EDITION_QUIET_PINES_1],
        );
        $quietPines = [self::SERIES, OrganizationFixture::SERIES_QUIET_PINES_DRAFT, $quietPinesRound, OrganizationFixture::EDITION_QUIET_PINES_1_NAME, OrganizationFixture::EDITION_QUIET_PINES_1];

        foreach ([[...$draftNight, OrganizationFixture::COMPETITION_DRAFT_NIGHT], $quietPines] as [$table, $id, $roundId, $name, $competitionId]) {
            $connection->executeStatement(
                "INSERT INTO online_round (id, round_id, enabled_at, detection_mode, video_enabled, participants_see_each_other, studio_enabled, recording_enabled, unfinished_measure, missing_piece_rule)
                 VALUES (:id, :round, " . TestClock::SQL_NOW . ", 'off', true, false, false, false, 'left', 'complete_required')",
                ['id' => Uuid::uuid7()->toString(), 'round' => $roundId],
            );
            // "Allow spectators" on: the studio's page moved to "Watch the stage" (venue-parts.md §3 "As built: S")
            $connection->executeStatement(
                'INSERT INTO online_stage_settings (id, competition_id, spectators_allowed, broadcast_enabled, stage_screen_share, changed_at) VALUES (:id, :competition, true, false, false, ' . TestClock::SQL_NOW . ')',
                ['id' => Uuid::uuid7()->toString(), 'competition' => $competitionId],
            );
            $page = '/en/online-rounds/' . $roundId . '/watch';
            $stage = '/en/online-competitions/' . $competitionId . '/stage/watch';

            $this->setDraft($table, $id, false);
            $browser->request('GET', $page);
            self::assertResponseStatusCodeSame(Response::HTTP_FOUND, 'the old address moves to the stage');
            self::assertStringContainsString($name, $this->surface($browser, $stage, null), 'No canary: the published event\'s stage page does not show it.');
            foreach (['GET' => [$stage . '/state', $stage . '/people', $page . '/people', $page . '/puzzle'], 'POST' => [$stage . '/token']] as $method => $urls) {
                foreach ($urls as $url) {
                    $browser->request($method, $url);
                    self::assertResponseIsSuccessful($url);
                }
            }

            $this->setDraft($table, $id, true);

            foreach ([null, PlayerFixture::PLAYER_REGULAR] as $viewer) {
                if ($viewer !== null) {
                    TestingLogin::asPlayer($browser, $viewer);
                }

                foreach ([$page, $stage] as $url) {
                    $browser->request('GET', $url);
                    self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND, 'A draft\'s watch page is public: ' . $url);
                    self::assertStringNotContainsString($name, (string) $browser->getResponse()->getContent());
                }

                $browser->request('GET', $stage . '/state');
                self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND, 'A draft shows its stage.');
                self::assertStringNotContainsString($name, (string) $browser->getResponse()->getContent());

                $browser->request('POST', $stage . '/token');
                self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND, 'A draft\'s stage hands out keys.');

                foreach ([$stage . '/people', $page . '/people'] as $url) {
                    $browser->request('GET', $url);
                    self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND, 'A draft says who is on its stage: ' . $url);
                }

                $browser->request('GET', $page . '/puzzle');
                self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND, 'A draft tells its puzzle to the watch page.');
            }

            // A guest again for the next item
            $browser->getCookieJar()->clear();
        }
    }

    /**
     * The partner finder of a draft is not there - for its team neither (PartnerFinderEligibility leaves drafts out).
     */
    public function testThePartnerFinderOfADraftIsNotThere(): void
    {
        $browser = self::createClient();
        $url = '/en/events/' . PartnerFinderFixture::COMPETITION_PARTNER_FINDER_OPEN_SLUG . '/partners';

        foreach ([null, PlayerFixture::PLAYER_REGULAR, PlayerFixture::PLAYER_ADMIN] as $viewer) {
            if ($viewer !== null) {
                TestingLogin::asPlayer($browser, $viewer);
            }

            $this->setDraft(self::COMPETITION, PartnerFinderFixture::COMPETITION_PARTNER_FINDER_OPEN, false);
            $browser->request('GET', $url);
            self::assertResponseIsSuccessful('published - or the test proves nothing');

            $this->setDraft(self::COMPETITION, PartnerFinderFixture::COMPETITION_PARTNER_FINDER_OPEN, true);
            $browser->request('GET', $url);
            self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND);
            $browser->request('GET', '/en/partners/' . PartnerFinderFixture::COMPETITION_PARTNER_FINDER_OPEN . '/list-me');
            self::assertResponseStatusCodeSame($viewer === null ? Response::HTTP_FOUND : Response::HTTP_NOT_FOUND);
        }
    }

    /**
     * An event's Photos page and its preview card (docs/features/galleries.md §3.3, E1): not there for a guest or a player
     * off the team while the event is a draft - nor the edition's of a draft series. The page is the team's preview.
     */
    public function testThePhotosPageOfADraftIsNotThere(): void
    {
        $browser = self::createClient();
        $pages = [
            [self::COMPETITION, OrganizationFixture::COMPETITION_DRAFT_NIGHT, '/en/events/' . OrganizationFixture::COMPETITION_DRAFT_NIGHT_SLUG . '/photos'],
            [self::SERIES, OrganizationFixture::SERIES_QUIET_PINES_DRAFT, '/en/series/' . OrganizationFixture::SERIES_QUIET_PINES_DRAFT_SLUG . '/' . OrganizationFixture::EDITION_QUIET_PINES_1_SLUG . '/photos'],
        ];
        // Their team's Official photos (E2): on the page once published, nowhere while a draft
        $connection = self::getContainer()->get(Connection::class);
        $officialPaths = [
            OrganizationFixture::COMPETITION_DRAFT_NIGHT => EventPhotoSeeding::pathOf($connection, EventPhotoSeeding::official($connection, OrganizationFixture::COMPETITION_DRAFT_NIGHT, PlayerFixture::PLAYER_WITH_STRIPE, 1)),
            OrganizationFixture::SERIES_QUIET_PINES_DRAFT => EventPhotoSeeding::pathOf($connection, EventPhotoSeeding::official($connection, OrganizationFixture::EDITION_QUIET_PINES_1, PlayerFixture::PLAYER_WITH_STRIPE, 1)),
        ];
        // A player's Community upload (E3): on its tab once published, nowhere while a draft
        $communityPaths = [
            OrganizationFixture::COMPETITION_DRAFT_NIGHT => EventPhotoSeeding::pathOf($connection, EventPhotoSeeding::community($connection, OrganizationFixture::COMPETITION_DRAFT_NIGHT, PlayerFixture::PLAYER_ADMIN)),
            OrganizationFixture::SERIES_QUIET_PINES_DRAFT => EventPhotoSeeding::pathOf($connection, EventPhotoSeeding::community($connection, OrganizationFixture::EDITION_QUIET_PINES_1, PlayerFixture::PLAYER_ADMIN)),
        ];

        foreach ([null, PlayerFixture::PLAYER_REGULAR] as $viewer) {
            if ($viewer !== null) {
                TestingLogin::asPlayer($browser, $viewer);
            }

            foreach ($pages as [$table, $id, $url]) {
                $this->setDraft($table, $id, false);
                $browser->request('GET', $url);
                self::assertResponseIsSuccessful('published - or the test proves nothing: ' . $url);
                self::assertStringContainsString($officialPaths[$id], (string) $browser->getResponse()->getContent(), 'published: its Official photo');
                $card = (string) parse_url((string) $browser->getCrawler()->filter('meta[property="og:image"]')->attr('content'), PHP_URL_PATH);
                self::assertStringStartsWith('/event-photos-card/', $card);
                $browser->request('GET', $url . '?view=community');
                self::assertStringContainsString($communityPaths[$id], (string) $browser->getResponse()->getContent(), 'published: its Community upload');

                $this->setDraft($table, $id, true);
                $browser->request('GET', $url);
                self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND, $url);
                self::assertStringNotContainsString($officialPaths[$id], (string) $browser->getResponse()->getContent());
                $browser->request('GET', $url . '?view=community');
                self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND, $url);
                self::assertStringNotContainsString($communityPaths[$id], (string) $browser->getResponse()->getContent());
                $browser->request('GET', $card);
                self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND, $card);
            }

            // By id (the ⋯ menu, the page editor): no redirect naming a draft's address - nor an unapproved event's
            // (PLAYER_REGULAR maintains that one: it is his to preview)
            $byId = [OrganizationFixture::COMPETITION_DRAFT_NIGHT, OrganizationFixture::EDITION_QUIET_PINES_1, ...($viewer === null ? [CompetitionFixture::COMPETITION_UNAPPROVED] : [])];
            foreach ($byId as $eventId) {
                $browser->request('GET', '/en/event-photos/' . $eventId);
                self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND, $eventId);
                self::assertNull($browser->getResponse()->headers->get('Location'));
            }
        }

        // Its team is led there
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_WITH_STRIPE);
        $browser->request('GET', '/en/event-photos/' . OrganizationFixture::COMPETITION_DRAFT_NIGHT);
        self::assertResponseRedirects('/en/events/' . OrganizationFixture::COMPETITION_DRAFT_NIGHT_SLUG . '/photos', Response::HTTP_FOUND);
    }

    /**
     * "Online timing for all dates" (venue-parts.md "As built: season") lists a series' drafts - to whoever may edit it only
     */
    public function testOnlineTimingForAllDatesOfASeriesIsOnlyItsTeams(): void
    {
        $browser = self::createClient();
        $page = '/en/online-series/' . OrganizationFixture::SERIES_RIVERBEND_VIRTUAL . '/timing';
        $this->setDraft(self::COMPETITION, OrganizationFixture::EDITION_VIRTUAL_NEXT, true);
        // Made up here: the debug error page quotes this test's own lines, so a name written in them would be found there
        $name = 'Draft ' . bin2hex(random_bytes(6));
        self::getContainer()->get(Connection::class)->update('competition', ['name' => $name], ['id' => OrganizationFixture::EDITION_VIRTUAL_NEXT]);

        $browser->request('GET', $page);
        self::assertResponseRedirects();
        self::assertStringNotContainsString($name, (string) $browser->getResponse()->getContent());
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);
        $browser->request('GET', $page);
        self::assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);
        self::assertStringNotContainsString($name, (string) $browser->getResponse()->getContent());

        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_WITH_STRIPE);
        $browser->request('GET', $page);
        self::assertResponseIsSuccessful();
        self::assertStringContainsString($name, (string) $browser->getResponse()->getContent());
    }

    /**
     * An event's Photos page, its event page's `hasPhotos` and its preview card (docs/features/galleries.md §9, §10.3 E1):
     * a catalogue puzzle a round of the event keeps secret (a manual reveal not made yet) is on none of them - for a guest
     * nor for the event's team - though the site-wide hide (`puzzle.hide_until`) is not set (`hides_everywhere` off). Once
     * revealed, it is back.
     */
    public function testAPuzzleARoundOfTheEventKeepsSecretIsNotOnItsPhotosPage(): void
    {
        $browser = self::createClient();
        $connection = self::getContainer()->get(Connection::class);
        $event = CompetitionFixture::COMPETITION_WJPC_2024;
        $round = CompetitionRoundFixture::ROUND_WJPC_QUALIFICATION;
        $timeId = PuzzleSolvingTimeFixture::TIME_09;
        $page = '/en/events/wjpc-2024/photos';
        $connection->executeStatement("UPDATE puzzle_solving_time SET finished_puzzle_photo = 'players/p/round-secret-cover.jpg' WHERE id = :id", ['id' => $timeId]);
        $connection->executeStatement('INSERT INTO result_media (puzzle_solving_time_id, photos_public, updated_at) VALUES (:id, true, ' . TestClock::SQL_NOW . ') ON CONFLICT (puzzle_solving_time_id) DO UPDATE SET photos_public = true', ['id' => $timeId]);
        $puzzleId = $connection->fetchOne('SELECT puzzle_id FROM puzzle_solving_time WHERE id = :id', ['id' => $timeId]);
        self::assertIsString($puzzleId);
        $connection->executeStatement(
            "INSERT INTO competition_round_puzzle (id, round_id, puzzle_id, unboxed, hide_until_round_starts, reveal_mode, hides_everywhere) SELECT :id, :round, :puzzle, false, false, 'automatic', false WHERE NOT EXISTS (SELECT 1 FROM competition_round_puzzle WHERE round_id = :round AND puzzle_id = :puzzle)",
            ['id' => Uuid::uuid7()->toString(), 'round' => $round, 'puzzle' => $puzzleId],
        );

        $shown = function (bool $expected, string $state) use ($browser, $page, $event): void {
            foreach ([null, PlayerFixture::PLAYER_ADMIN] as $viewer) {
                $browser->getCookieJar()->clear();
                if ($viewer !== null) {
                    TestingLogin::asPlayer($browser, $viewer);
                }

                $browser->request('GET', $page);
                self::assertResponseIsSuccessful();
                self::assertSame($expected, str_contains((string) $browser->getResponse()->getContent(), 'round-secret-cover.jpg'), "{$state}: the page for " . ($viewer ?? 'a guest'));
            }

            self::assertSame($expected, self::getContainer()->get(GetCompetitionEvents::class)->byId($event, withPhotos: true)->hasPhotos, "{$state}: hasPhotos");
            $facts = self::getContainer()->get(GetEventPhotos::class)->cardFacts($event);
            self::assertNotNull($facts);
            self::assertSame($expected ? ['players/p/round-secret-cover.jpg'] : [], $facts->covers, "{$state}: the card");
            self::assertSame($expected ? 1 : 0, $facts->count, "{$state}: the card's count");
        };

        $shown(true, 'Not secret - or the test proves nothing');

        $connection->executeStatement("UPDATE competition_round_puzzle SET hide_until_round_starts = true, reveal_mode = 'manual', reveal_at = NULL, hides_everywhere = false, unboxed = false WHERE round_id = :round AND puzzle_id = :puzzle", ['round' => $round, 'puzzle' => $puzzleId]);
        self::assertNull($connection->fetchOne('SELECT hide_until FROM puzzle WHERE id = :id', ['id' => $puzzleId]), 'Kept secret by the event only');
        $shown(false, 'Secret until the organiser reveals it');

        // "Reveal now" leaves a scheduled reveal behind
        $connection->executeStatement("UPDATE competition_round_puzzle SET reveal_mode = 'scheduled', reveal_at = " . TestClock::SQL_NOW . " - INTERVAL '1 minute' WHERE round_id = :round AND puzzle_id = :puzzle", ['round' => $round, 'puzzle' => $puzzleId]);
        $shown(true, 'Revealed');
    }

    private static function inThePast(string $competitionId): string
    {
        $today = TestClock::SQL_TODAY;

        return "UPDATE competition SET date_from = {$today} - 40, date_to = {$today} - 40 WHERE id = '{$competitionId}'";
    }

    /**
     * @param self::COMPETITION|self::SERIES|self::ORGANIZATION $table
     */
    /**
     * The public competitor pages, their state JSON (competition toolkit B4) and the competitor list (v2): a page of an
     * event's own, open to anybody once the event is published and has competitor pages on, a 404 for a guest and a
     * player off its team while it is a draft (or its series is) - and a scanned tag of a draft never redirects into it. Draft Night gets
     * competitor pages and an entry by SQL; Quiet Pines #1 (an edition of a draft series) a table page.
     */
    public function testTheCompetitorPagesOfADraftAreNotThere(): void
    {
        $browser = self::createClient();
        $connection = self::getContainer()->get(Connection::class);
        $draftNight = OrganizationFixture::COMPETITION_DRAFT_NIGHT;
        $participantId = Uuid::uuid7()->toString();
        $connection->executeStatement(
            'UPDATE competition SET competitor_pages = true WHERE id IN (:night, :pines)',
            ['night' => $draftNight, 'pines' => OrganizationFixture::EDITION_QUIET_PINES_1],
        );
        $connection->executeStatement(
            "INSERT INTO competition_participant (id, name, country, competition_id, source, registration_status) VALUES (:id, 'Nora Nightowl', 'cz', :competition, 'imported', 'registered')",
            ['id' => $participantId, 'competition' => $draftNight],
        );
        $connection->executeStatement(
            'INSERT INTO competition_participant_round (id, participant_id, round_id, table_number) VALUES (:id, :participant, :round, 3)',
            ['id' => Uuid::uuid7()->toString(), 'participant' => $participantId, 'round' => OrganizationFixture::ROUND_DRAFT_NIGHT],
        );

        $items = [
            [self::COMPETITION, $draftNight, ['/en/competitor/' . $draftNight . '/p/' . $participantId, '/en/competitor/' . $draftNight . '/t/3', '/competitor-state/' . $draftNight . '/p/' . $participantId, '/en/competitor/' . $draftNight], '/live/' . $draftNight . '/t/3'],
            [self::SERIES, OrganizationFixture::SERIES_QUIET_PINES_DRAFT, ['/en/competitor/' . OrganizationFixture::EDITION_QUIET_PINES_1 . '/t/1', '/competitor-state/' . OrganizationFixture::EDITION_QUIET_PINES_1 . '/t/1', '/en/competitor/' . OrganizationFixture::EDITION_QUIET_PINES_1], '/live/' . OrganizationFixture::EDITION_QUIET_PINES_1 . '/t/1'],
        ];

        foreach ($items as [$table, $id, $urls, $tag]) {
            foreach ([null, PlayerFixture::PLAYER_REGULAR] as $viewer) {
                $browser->restart();
                if ($viewer !== null) {
                    TestingLogin::asPlayer($browser, $viewer);
                }

                $this->setDraft($table, $id, false);
                foreach ($urls as $url) {
                    $browser->request('GET', $url);
                    self::assertResponseIsSuccessful('No canary: ' . $url . ' is not there once published');
                }
                $browser->request('GET', $tag);
                self::assertStringContainsString('/competitor/', (string) $browser->getResponse()->headers->get('Location'), 'No canary: ' . $tag);

                $this->setDraft($table, $id, true);
                foreach ($urls as $url) {
                    $browser->request('GET', $url);
                    self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND, 'A draft\'s competitor page is public: ' . $url);
                }
                $browser->request('GET', $tag);
                self::assertResponseRedirects('/en/events', null, 'A tag leads into a draft: ' . $tag);
            }
        }
    }

    /**
     * The competitor list and pages (competition toolkit v2 C1, C1b) of an event that is not publicly visible: an event
     * waiting for approval (or rejected) has none for a guest or a player off its team - list, person page, table page,
     * state JSON - and a scan of its tags (known or not) lands on the event page as before; its team sees them; once
     * approved everybody does.
     */
    public function testTheCompetitorPagesOfAnEventWaitingForApprovalAreItsTeamsOnly(): void
    {
        $browser = self::createClient();
        $connection = self::getContainer()->get(Connection::class);
        $competitionId = CompetitionFixture::COMPETITION_UNAPPROVED;
        $participantId = Uuid::uuid7()->toString();
        $connection->executeStatement('UPDATE competition SET competitor_pages = true WHERE id = :id', ['id' => $competitionId]);
        $connection->executeStatement(
            "INSERT INTO competition_participant (id, name, country, competition_id, source) VALUES (:id, 'Una Waiting', 'cz', :competition, 'imported')",
            ['id' => $participantId, 'competition' => $competitionId],
        );
        $urls = [
            '/en/competitor/' . $competitionId,
            '/en/competitor/' . $competitionId . '/p/' . $participantId,
            '/en/competitor/' . $competitionId . '/t/1',
            '/competitor-state/' . $competitionId . '/p/' . $participantId,
        ];
        $scans = ['/en/live/' . $competitionId . '/p/' . Uuid::uuid7()->toString(), '/en/live/' . $competitionId . '/p/' . $participantId, '/live/' . $competitionId . '/t/1'];

        foreach (['waiting for approval' => 'approved_at = NULL, rejected_at = NULL', 'rejected' => 'approved_at = ' . TestClock::SQL_NOW . ', rejected_at = ' . TestClock::SQL_NOW] as $state => $set) {
            $connection->executeStatement('UPDATE competition SET ' . $set . ' WHERE id = :id', ['id' => $competitionId]);

            foreach ([null, PlayerFixture::PLAYER_PRIVATE] as $viewer) {
                $browser->restart();
                if ($viewer !== null) {
                    TestingLogin::asPlayer($browser, $viewer);
                }

                foreach ($urls as $url) {
                    $browser->request('GET', $url);
                    self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND, "A competitor page of an event {$state} is public: {$url}");
                }

                foreach ($scans as $scan) {
                    $browser->request('GET', $scan);
                    self::assertStringNotContainsString('/competitor/', (string) $browser->getResponse()->headers->get('Location'), "A scan leads to a competitor page of an event {$state}: {$scan}");
                }
            }

            // Its team (the creator)
            $browser->restart();
            TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);
            foreach ($urls as $url) {
                $browser->request('GET', $url);
                self::assertResponseIsSuccessful("No canary: the team does not see {$url} of an event {$state}.");
            }
            $browser->request('GET', $urls[0]);
            self::assertStringContainsString('Una Waiting', (string) $browser->getResponse()->getContent());
        }

        $connection->executeStatement('UPDATE competition SET approved_at = ' . TestClock::SQL_NOW . ', rejected_at = NULL WHERE id = :id', ['id' => $competitionId]);
        $browser->restart();
        foreach ($urls as $url) {
            $browser->request('GET', $url);
            self::assertResponseIsSuccessful("No canary: {$url} of an approved event is not there.");
        }
        $browser->request('GET', $scans[0]);
        self::assertStringContainsString('/competitor/' . $competitionId . '?notice=tag_unknown', (string) $browser->getResponse()->headers->get('Location'));
        $browser->request('GET', $scans[1]);
        self::assertStringContainsString('/competitor/' . $competitionId . '/p/' . $participantId, (string) $browser->getResponse()->headers->get('Location'));
    }

    /**
     * The analytics studio's JSON and page (docs/features/competitions-management/analytics-studio.md §4): every answer of a round
     * of a draft - or of an edition of a draft series - is a 404 for everybody (the JSON has no viewer, so its team gets
     * one too), and an answer once published. Draft Night's "Main round"; Quiet Pines #1 gets a slugged round by SQL.
     */
    public function testTheAnalyticsStudioOfADraftIsNotThere(): void
    {
        $browser = self::createClient();
        $connection = self::getContainer()->get(Connection::class);
        $pinesRound = Uuid::uuid7()->toString();
        $connection->executeStatement(
            "INSERT INTO competition_round (id, competition_id, name, minutes_limit, starts_at, category, slug) SELECT :id, c.id, 'Pines round', 60, c.date_from, 'solo', 'pines-round' FROM competition c WHERE c.id = :competition",
            ['id' => $pinesRound, 'competition' => OrganizationFixture::EDITION_QUIET_PINES_1],
        );
        $answers = ['state', 'analytics', 'predictions', 'round-predictions'];
        // The page (S3) and the organisers' id-based link to it
        $items = [
            [self::COMPETITION, OrganizationFixture::COMPETITION_DRAFT_NIGHT, OrganizationFixture::ROUND_DRAFT_NIGHT, '/en/events/' . OrganizationFixture::COMPETITION_DRAFT_NIGHT_SLUG . '/analytics-studio/main-round'],
            [self::SERIES, OrganizationFixture::SERIES_QUIET_PINES_DRAFT, $pinesRound, '/en/series/' . OrganizationFixture::SERIES_QUIET_PINES_DRAFT_SLUG . '/' . OrganizationFixture::EDITION_QUIET_PINES_1_SLUG . '/analytics-studio/pines-round'],
        ];

        foreach ($items as [$table, $id, $roundId, $page]) {
            foreach ([null, PlayerFixture::PLAYER_WITH_STRIPE] as $viewer) {
                $browser->restart();
                if ($viewer !== null) {
                    TestingLogin::asPlayer($browser, $viewer);
                }

                $this->setDraft($table, $id, false);
                foreach ($answers as $answer) {
                    $browser->request('GET', '/analytics-studio/' . $roundId . '/' . $answer);
                    self::assertResponseIsSuccessful('No canary: the studio ' . $answer . ' of ' . $roundId . ' is not there once published');
                }
                $browser->request('GET', $page);
                self::assertResponseIsSuccessful('No canary: the studio page ' . $page . ' is not there once published');
                $browser->request('GET', '/en/analytics-studio/' . $roundId);
                self::assertResponseRedirects($page);

                $this->setDraft($table, $id, true);
                foreach ($answers as $answer) {
                    $browser->request('GET', '/analytics-studio/' . $roundId . '/' . $answer);
                    self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND, 'A draft\'s analytics studio answers: ' . $answer . ' of ' . $roundId);
                }
                foreach ([$page, '/en/analytics-studio/' . $roundId] as $url) {
                    $browser->request('GET', $url);
                    self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND, 'A draft\'s analytics studio page: ' . $url);
                }
            }
        }
    }

    /**
     * The public standings (competition toolkit A7): a published standing of Draft Night (its round's results published,
     * a ranked entry) is a page and a sitemap entry once the event is published - and a 404, out of the sitemap and not
     * linked while it is a draft, for a guest and a player off its team.
     */
    public function testTheStandingsOfADraftAreNotThere(): void
    {
        $browser = self::createClient();
        $connection = self::getContainer()->get(Connection::class);
        $draftNight = OrganizationFixture::COMPETITION_DRAFT_NIGHT;
        $participantId = Uuid::uuid7()->toString();
        $connection->executeStatement(
            "INSERT INTO competition_participant (id, name, country, competition_id, source, registration_status) VALUES (:id, 'Nora Nightowl', 'cz', :competition, 'imported', 'registered')",
            ['id' => $participantId, 'competition' => $draftNight],
        );
        $connection->executeStatement(
            'INSERT INTO competition_participant_round (id, participant_id, round_id, result_seconds, result_did_not_start) VALUES (:id, :participant, :round, 3000, false)',
            ['id' => Uuid::uuid7()->toString(), 'participant' => $participantId, 'round' => OrganizationFixture::ROUND_DRAFT_NIGHT],
        );
        $connection->executeStatement('UPDATE competition_round SET results_published_at = ' . TestClock::SQL_NOW . ' WHERE id = :id', ['id' => OrganizationFixture::ROUND_DRAFT_NIGHT]);
        $category = $connection->fetchOne('SELECT category FROM competition_round WHERE id = :id', ['id' => OrganizationFixture::ROUND_DRAFT_NIGHT]);
        assert(is_string($category));
        $standingId = PublishedStanding::insert($connection, $draftNight, 'night-overall', 'Night overall', $category, [OrganizationFixture::ROUND_DRAFT_NIGHT]);
        $url = '/en/events/' . OrganizationFixture::COMPETITION_DRAFT_NIGHT_SLUG . '/standings/night-overall';
        // The public JSON of the standing (public_standing_state, competition toolkit v2 S1)
        $json = '/api/competition-standings/' . $standingId;
        // The table fragment an open standing page reloads (public_standing_table, competition toolkit v2 S4)
        $fragment = '/en/standing-table/' . $standingId;
        // The embeddable standing for organisers' websites (standing_embed, real events L3)
        $embed = '/embed/standing/' . $standingId;

        foreach ([null, PlayerFixture::PLAYER_REGULAR] as $viewer) {
            $browser->restart();
            if ($viewer !== null) {
                TestingLogin::asPlayer($browser, $viewer);
            }

            $this->setDraft(self::COMPETITION, $draftNight, false);
            $browser->request('GET', $url);
            self::assertResponseIsSuccessful('No canary: the standing is not there once published');
            self::assertStringContainsString('Nora Nightowl', (string) $browser->getResponse()->getContent());
            $browser->request('GET', self::SITEMAP);
            self::assertStringContainsString($url . '<', (string) $browser->getResponse()->getContent(), 'No canary: the sitemap does not list the standing');
            $browser->request('GET', $json);
            self::assertResponseIsSuccessful('No canary: the standing JSON is not there once published');
            $browser->request('GET', $fragment);
            self::assertResponseIsSuccessful('No canary: the standing table fragment is not there once published');
            $browser->request('GET', $embed);
            self::assertResponseIsSuccessful('No canary: the standing embed is not there once published');
            self::assertStringContainsString('Nora Nightowl', (string) $browser->getResponse()->getContent());

            $this->setDraft(self::COMPETITION, $draftNight, true);
            $browser->request('GET', $url);
            self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND, 'A draft\'s standing is public');
            $browser->request('GET', $json);
            self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND, 'A draft\'s standing JSON is public');
            $browser->request('GET', $fragment);
            self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND, 'A draft\'s standing table fragment is public');
            $browser->request('GET', $embed);
            self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND, 'A draft\'s standing embed is public');
            self::assertStringNotContainsString('Nora Nightowl', (string) $browser->getResponse()->getContent());
            $browser->request('GET', self::SITEMAP);
            self::assertStringNotContainsString('/standings/night-overall', (string) $browser->getResponse()->getContent(), 'The sitemap lists a draft\'s standing');
        }
    }

    /**
     * One division of a round's published official results (`?division=`, shared-puzzles-and-divisions.md D5): Draft
     * Night's round with a division and a ranked entry in it - the filtered page once the event is published, a 404
     * while it is a draft, for a guest and a player off its team.
     */
    public function testOneDivisionOfADraftsRoundResultsIsNotThere(): void
    {
        $browser = self::createClient();
        $connection = self::getContainer()->get(Connection::class);
        $draftNight = OrganizationFixture::COMPETITION_DRAFT_NIGHT;
        $participantId = Uuid::uuid7()->toString();
        $division = Uuid::uuid7()->toString();
        $connection->executeStatement(
            "INSERT INTO competition_division (id, competition_id, name, short_name, position, created_at) VALUES (:id, :competition, 'Senior 55+', 'S', 0, " . TestClock::SQL_NOW . ')',
            ['id' => $division, 'competition' => $draftNight],
        );
        $connection->executeStatement(
            'INSERT INTO competition_round_division (id, round_id, division_id) VALUES (:id, :round, :division)',
            ['id' => Uuid::uuid7()->toString(), 'round' => OrganizationFixture::ROUND_DRAFT_NIGHT, 'division' => $division],
        );
        $connection->executeStatement(
            "INSERT INTO competition_participant (id, name, country, competition_id, source, registration_status) VALUES (:id, 'Nora Nightowl', 'cz', :competition, 'imported', 'registered')",
            ['id' => $participantId, 'competition' => $draftNight],
        );
        $connection->executeStatement(
            'INSERT INTO competition_participant_round (id, participant_id, round_id, result_seconds, result_did_not_start, division_id) VALUES (:id, :participant, :round, 3000, false, :division)',
            ['id' => Uuid::uuid7()->toString(), 'participant' => $participantId, 'round' => OrganizationFixture::ROUND_DRAFT_NIGHT, 'division' => $division],
        );
        $connection->executeStatement('UPDATE competition_round SET results_published_at = ' . TestClock::SQL_NOW . ' WHERE id = :id', ['id' => OrganizationFixture::ROUND_DRAFT_NIGHT]);
        $url = '/en/events/' . OrganizationFixture::COMPETITION_DRAFT_NIGHT_SLUG . '/results/main-round?division=S';

        foreach ([null, PlayerFixture::PLAYER_REGULAR] as $viewer) {
            $browser->restart();
            if ($viewer !== null) {
                TestingLogin::asPlayer($browser, $viewer);
            }

            $this->setDraft(self::COMPETITION, $draftNight, false);
            $crawler = $browser->request('GET', $url);
            self::assertResponseIsSuccessful('No canary: the division\'s results are not there once published');
            self::assertStringContainsString('Nora Nightowl', (string) $browser->getResponse()->getContent());
            self::assertCount(1, $crawler->filter('[data-official-division-count="1"]'), 'No canary: the page is not filtered to the division');

            $this->setDraft(self::COMPETITION, $draftNight, true);
            $browser->request('GET', $url);
            self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND, 'One division of a draft\'s round results is public');
        }
    }

    /**
     * A draft's round results page is its team's preview (organizer guide: preview the results before publishing): the
     * team reads the ranking under the draft banner, a guest and a player off its team get a 404 - and once published,
     * everybody reads it without the banner (the canary).
     */
    public function testADraftsRoundResultsAreOnlyItsTeamsPreview(): void
    {
        $browser = self::createClient();
        $connection = self::getContainer()->get(Connection::class);
        $draftNight = OrganizationFixture::COMPETITION_DRAFT_NIGHT;
        $participantId = Uuid::uuid7()->toString();
        $connection->executeStatement(
            "INSERT INTO competition_participant (id, name, country, competition_id, source, registration_status) VALUES (:id, 'Nora Nightowl', 'cz', :competition, 'imported', 'registered')",
            ['id' => $participantId, 'competition' => $draftNight],
        );
        $connection->executeStatement(
            'INSERT INTO competition_participant_round (id, participant_id, round_id, result_seconds, result_did_not_start) VALUES (:id, :participant, :round, 3000, false)',
            ['id' => Uuid::uuid7()->toString(), 'participant' => $participantId, 'round' => OrganizationFixture::ROUND_DRAFT_NIGHT],
        );
        $connection->executeStatement('UPDATE competition_round SET results_published_at = ' . TestClock::SQL_NOW . ' WHERE id = :id', ['id' => OrganizationFixture::ROUND_DRAFT_NIGHT]);
        $url = '/en/events/' . OrganizationFixture::COMPETITION_DRAFT_NIGHT_SLUG . '/results/main-round';

        $this->setDraft(self::COMPETITION, $draftNight, true);
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_WITH_STRIPE);
        $browser->request('GET', $url);
        self::assertResponseIsSuccessful('Its team cannot preview the draft\'s round results');
        self::assertStringContainsString('Nora Nightowl', (string) $browser->getResponse()->getContent());
        self::assertSelectorTextContains('[data-draft-banner]', 'only you and your team can see this page');

        foreach ([null, PlayerFixture::PLAYER_REGULAR] as $viewer) {
            $browser->restart();
            if ($viewer !== null) {
                TestingLogin::asPlayer($browser, $viewer);
            }

            $browser->request('GET', $url);
            self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND, 'A draft\'s round results are public');
        }

        $this->setDraft(self::COMPETITION, $draftNight, false);
        $browser->restart();
        $browser->request('GET', $url);
        self::assertResponseIsSuccessful('No canary: the round results are not there once published');
        self::assertStringContainsString('Nora Nightowl', (string) $browser->getResponse()->getContent());
        self::assertSelectorNotExists('[data-draft-banner]');
    }

    /**
     * The results a draft's event page shows inline (one round with results, detail-pages.md "Results on the event page")
     * follow its round results page: its team and admins preview them under the draft banner, never with "add my time";
     * a guest and a player off its team get the page's 404. Once published everybody reads them without the banner and a
     * signed-in player gets "add my time" (the canaries), and an event waiting for approval (published, not a draft)
     * shows its team none - as its results page.
     */
    public function testADraftsInlineResultsOnItsEventPageAreOnlyItsTeamsPreview(): void
    {
        $browser = self::createClient();
        $connection = self::getContainer()->get(Connection::class);
        $draftNight = OrganizationFixture::COMPETITION_DRAFT_NIGHT;
        // Over, so a public page would offer "add my time" on the round
        $connection->executeStatement("UPDATE competition SET date_from = " . TestClock::SQL_NOW . " - INTERVAL '2 days', date_to = " . TestClock::SQL_NOW . " - INTERVAL '2 days' WHERE id = :id", ['id' => $draftNight]);
        $connection->executeStatement("UPDATE competition_round SET starts_at = " . TestClock::SQL_NOW . " - INTERVAL '2 days' WHERE id = :id", ['id' => OrganizationFixture::ROUND_DRAFT_NIGHT]);
        $this->addPublishedResult($connection, $draftNight, OrganizationFixture::ROUND_DRAFT_NIGHT, 'Nora Nightowl');
        $url = '/en/events/' . OrganizationFixture::COMPETITION_DRAFT_NIGHT_SLUG;
        $inline = '[data-event-results-inline]';

        $this->setDraft(self::COMPETITION, $draftNight, true);

        foreach ([PlayerFixture::PLAYER_WITH_STRIPE, PlayerFixture::PLAYER_ADMIN] as $editor) {
            $browser->restart();
            TestingLogin::asPlayer($browser, $editor);
            $crawler = $browser->request('GET', $url);
            self::assertResponseIsSuccessful();
            self::assertSelectorExists('[data-draft-banner]');
            self::assertSelectorTextContains($inline, 'Nora Nightowl', 'The draft\'s team does not see its results on the event page');
            self::assertCount(0, $crawler->filter($inline . ' [data-round-add-time]'));
        }

        foreach ([null, PlayerFixture::PLAYER_REGULAR] as $viewer) {
            $browser->restart();
            if ($viewer !== null) {
                TestingLogin::asPlayer($browser, $viewer);
            }

            $browser->request('GET', $url);
            self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND, 'A draft\'s event page with its results is public');
        }

        $this->setDraft(self::COMPETITION, $draftNight, false);
        $browser->restart();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);
        $crawler = $browser->request('GET', $url);
        self::assertResponseIsSuccessful();
        self::assertSelectorNotExists('[data-draft-banner]');
        self::assertSelectorTextContains($inline, 'Nora Nightowl', 'No canary: the inline results are not there once published');
        self::assertCount(1, $crawler->filter($inline . ' [data-round-add-time]'), 'No canary: "add my time" is never there');

        // Published but waiting for approval: not public, no draft - no results for its team either (her name may stand
        // in the participant list, not her result)
        $connection->executeStatement('UPDATE competition SET approved_at = NULL WHERE id = :id', ['id' => $draftNight]);
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_WITH_STRIPE);
        $browser->request('GET', $url);
        self::assertResponseIsSuccessful();
        self::assertSelectorNotExists($inline);
        self::assertSelectorNotExists('[data-round-results-inline]');
    }

    /**
     * An edition of a draft series with two finished rounds: its page shows the latest round's top 3 above the rounds
     * (`data-event-results-first`) to the series' team as a preview, 404 to anybody else - and to everybody once the series
     * is published (the canary).
     */
    public function testTheTopThreeOnADraftEditionsPageAreOnlyItsTeamsPreview(): void
    {
        $browser = self::createClient();
        $connection = self::getContainer()->get(Connection::class);
        $edition = OrganizationFixture::EDITION_QUIET_PINES_1;
        $connection->executeStatement("UPDATE competition SET date_from = " . TestClock::SQL_NOW . " - INTERVAL '3 days', date_to = " . TestClock::SQL_NOW . " - INTERVAL '3 days' WHERE id = :id", ['id' => $edition]);
        $rounds = [];

        foreach (['first' => '3 days', 'second' => '2 days'] as $slug => $ago) {
            $roundId = Uuid::uuid7()->toString();
            $connection->executeStatement(
                "INSERT INTO competition_round (id, competition_id, name, minutes_limit, starts_at, slug) VALUES (:id, :edition, :name, 60, " . TestClock::SQL_NOW . " - INTERVAL '{$ago}', :slug)",
                ['id' => $roundId, 'edition' => $edition, 'name' => ucfirst($slug) . ' Pines round', 'slug' => $slug . '-pines-round'],
            );
            $connection->executeStatement(
                'INSERT INTO competition_round_puzzle (id, round_id, puzzle_id) VALUES (:id, :round, :puzzle)',
                ['id' => Uuid::uuid7()->toString(), 'round' => $roundId, 'puzzle' => PuzzleFixture::PUZZLE_500_01],
            );
            $rounds[] = $roundId;
        }

        $this->addPublishedResult($connection, $edition, $rounds[1], 'Pia Pinecone');
        $url = '/en/series/' . OrganizationFixture::SERIES_QUIET_PINES_DRAFT_SLUG . '/' . OrganizationFixture::EDITION_QUIET_PINES_1_SLUG;
        $preview = '[data-event-results-first]';

        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_WITH_STRIPE);
        $browser->request('GET', $url);
        self::assertResponseIsSuccessful();
        self::assertSelectorExists('[data-draft-banner]');
        self::assertSelectorTextContains($preview, 'Pia Pinecone', 'The draft series\' team does not see the edition\'s top 3');

        foreach ([null, PlayerFixture::PLAYER_REGULAR] as $viewer) {
            $browser->restart();
            if ($viewer !== null) {
                TestingLogin::asPlayer($browser, $viewer);
            }

            $browser->request('GET', $url);
            self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND, 'An edition of a draft series is public');
        }

        $this->setDraft(self::SERIES, OrganizationFixture::SERIES_QUIET_PINES_DRAFT, false);
        $browser->restart();
        $browser->request('GET', $url);
        self::assertResponseIsSuccessful();
        self::assertSelectorNotExists('[data-draft-banner]');
        self::assertSelectorTextContains($preview, 'Pia Pinecone', 'No canary: the top 3 is not there once published');
    }

    private function addPublishedResult(Connection $connection, string $competitionId, string $roundId, string $name): void
    {
        $participantId = Uuid::uuid7()->toString();
        $connection->executeStatement(
            "INSERT INTO competition_participant (id, name, country, competition_id, source, registration_status) VALUES (:id, :name, 'cz', :competition, 'imported', 'registered')",
            ['id' => $participantId, 'name' => $name, 'competition' => $competitionId],
        );
        $connection->executeStatement(
            'INSERT INTO competition_participant_round (id, participant_id, round_id, result_seconds, result_did_not_start) VALUES (:id, :participant, :round, 3000, false)',
            ['id' => Uuid::uuid7()->toString(), 'participant' => $participantId, 'round' => $roundId],
        );
        $connection->executeStatement('UPDATE competition_round SET results_published_at = ' . TestClock::SQL_NOW . ' WHERE id = :id', ['id' => $roundId]);
    }

    /**
     * The final classification across the bracket (`stages`, competition toolkit v2 S5) of an event turned into a draft:
     * its page, table fragment and JSON answer 404 and the sitemap leaves it out - for a guest and a player off its team.
     */
    public function testTheStagesStandingOfADraftIsNotThere(): void
    {
        $browser = self::createClient();
        $connection = self::getContainer()->get(Connection::class);
        $cup = OfficialResultsFixture::COMPETITION_RESULTS_CUP;
        DeclaredAdvancementStep::insert($connection, $cup, [OfficialResultsFixture::ROUND_GROUP_A, OfficialResultsFixture::ROUND_GROUP_B], [OfficialResultsFixture::ROUND_FINAL], qualifyCount: 2);
        $connection->executeStatement('UPDATE competition_round SET results_published_at = ' . TestClock::SQL_NOW . ' WHERE id = :id', ['id' => OfficialResultsFixture::ROUND_GROUP_B]);
        $standingId = PublishedStanding::insert($connection, $cup, 'classification', 'Classification', 'solo', [], mode: 'stages');
        $urls = ['/en/events/results-cup/standings/classification', '/en/standing-table/' . $standingId, '/api/competition-standings/' . $standingId];

        foreach ([null, PlayerFixture::PLAYER_REGULAR] as $viewer) {
            $browser->restart();
            if ($viewer !== null) {
                TestingLogin::asPlayer($browser, $viewer);
            }

            $this->setDraft(self::COMPETITION, $cup, false);
            foreach ($urls as $url) {
                $browser->request('GET', $url);
                self::assertResponseIsSuccessful('No canary: ' . $url);
            }
            self::assertStringContainsString('Anna Fast', (string) $browser->getResponse()->getContent());
            $browser->request('GET', self::SITEMAP);
            self::assertStringContainsString('/en/events/results-cup/standings/classification<', (string) $browser->getResponse()->getContent(), 'No canary: the sitemap does not list the classification');

            $this->setDraft(self::COMPETITION, $cup, true);
            foreach ($urls as $url) {
                $browser->request('GET', $url);
                self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND, 'A draft\'s classification is public: ' . $url);
            }
            $browser->request('GET', self::SITEMAP);
            self::assertStringNotContainsString('/standings/classification', (string) $browser->getResponse()->getContent(), 'The sitemap lists a draft\'s classification');
        }
    }

    /**
     * The public bracket (competition toolkit A9): Draft Night with a declared step (its round published, a qualified
     * entry) has a bracket page, a sitemap entry and a link on its page once published - and a 404, no sitemap entry
     * and no link while it is a draft, for a guest and a player off its team.
     */
    public function testTheBracketOfADraftIsNotThere(): void
    {
        $browser = self::createClient();
        $connection = self::getContainer()->get(Connection::class);
        $draftNight = OrganizationFixture::COMPETITION_DRAFT_NIGHT;
        $participantId = Uuid::uuid7()->toString();
        $connection->executeStatement(
            "INSERT INTO competition_participant (id, name, country, competition_id, source, registration_status) VALUES (:id, 'Nora Nightowl', 'cz', :competition, 'imported', 'registered')",
            ['id' => $participantId, 'competition' => $draftNight],
        );
        $connection->executeStatement(
            'INSERT INTO competition_participant_round (id, participant_id, round_id, result_seconds, result_did_not_start, qualified_at) VALUES (:id, :participant, :round, 3000, false, ' . TestClock::SQL_NOW . ')',
            ['id' => Uuid::uuid7()->toString(), 'participant' => $participantId, 'round' => OrganizationFixture::ROUND_DRAFT_NIGHT],
        );
        $connection->executeStatement('UPDATE competition_round SET results_published_at = ' . TestClock::SQL_NOW . ' WHERE id = :id', ['id' => OrganizationFixture::ROUND_DRAFT_NIGHT]);
        $finalId = Uuid::uuid7()->toString();
        $connection->executeStatement(
            "INSERT INTO competition_round (id, competition_id, name, starts_at, category) SELECT :id, competition_id, 'Night Final', starts_at + INTERVAL '2 hours', category FROM competition_round WHERE id = :round",
            ['id' => $finalId, 'round' => OrganizationFixture::ROUND_DRAFT_NIGHT],
        );
        DeclaredAdvancementStep::insert($connection, $draftNight, [OrganizationFixture::ROUND_DRAFT_NIGHT], [$finalId], qualifyCount: 1);
        $eventUrl = '/en/events/' . OrganizationFixture::COMPETITION_DRAFT_NIGHT_SLUG;
        $url = $eventUrl . '/bracket';

        foreach ([null, PlayerFixture::PLAYER_REGULAR] as $viewer) {
            $browser->restart();
            if ($viewer !== null) {
                TestingLogin::asPlayer($browser, $viewer);
            }

            $this->setDraft(self::COMPETITION, $draftNight, false);
            $browser->request('GET', $url);
            self::assertResponseIsSuccessful('No canary: the bracket is not there once published');
            self::assertStringContainsString('Nora Nightowl', (string) $browser->getResponse()->getContent());
            $browser->request('GET', $eventUrl);
            self::assertSelectorExists('[data-event-bracket-link]', 'No canary: the event page does not link the bracket');
            $browser->request('GET', self::SITEMAP);
            self::assertStringContainsString($url . '<', (string) $browser->getResponse()->getContent(), 'No canary: the sitemap does not list the bracket');

            $this->setDraft(self::COMPETITION, $draftNight, true);
            $browser->request('GET', $url);
            self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND, 'A draft\'s bracket is public');
            $browser->request('GET', self::SITEMAP);
            self::assertStringNotContainsString('/bracket<', (string) $browser->getResponse()->getContent(), 'The sitemap lists a draft\'s bracket');
        }
    }

    /**
     * The add form's kill switch ADD_FORM_LISTS_AFTER_PAGE off puts the whole event list back into the page - drafts
     * stay out of it there too
     */
    public function testTheAddFormWithItsEventListInThePageShowsNoDraft(): void
    {
        $this->overrideFeatureFlagEnv('ADD_FORM_LISTS_AFTER_PAGE', false);

        try {
            $browser = self::createClient();
            TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);

            foreach ([[self::COMPETITION, OrganizationFixture::COMPETITION_DRAFT_NIGHT, OrganizationFixture::COMPETITION_DRAFT_NIGHT_NAME], [self::SERIES, OrganizationFixture::SERIES_QUIET_PINES_DRAFT, OrganizationFixture::SERIES_QUIET_PINES_DRAFT_NAME]] as [$table, $id, $needle]) {
                $this->setDraft($table, $id, false);
                self::assertStringContainsString($needle, $this->surface($browser, self::ADD_TIME, null), 'The page with its list does not show the item once it is published - it is no canary.');

                $this->setDraft($table, $id, true);
                self::assertStringNotContainsString($needle, $this->surface($browser, self::ADD_TIME, null), 'A draft is in the add form\'s event list.');
            }
        } finally {
            $this->restoreFeatureFlagEnv();
        }
    }

    private static function moveEventIntoThisWeek(string $competitionId): void
    {
        $database = self::getContainer()->get(Connection::class);
        $database->executeStatement(
            'UPDATE competition SET date_from = CAST(' . TestClock::SQL_NOW . " AS DATE) - 2, date_to = CAST(" . TestClock::SQL_NOW . ' AS DATE) - 2 WHERE id = :id',
            ['id' => $competitionId],
        );
        $database->executeStatement(
            'UPDATE competition_round SET starts_at = ' . TestClock::SQL_NOW . " - INTERVAL '2 days' WHERE competition_id = :id",
            ['id' => $competitionId],
        );
    }

    /**
     * API v1's list of waiting results (hidden results P2): a result waiting for a round names the round and its event
     * to a co-puzzler only while the event is public - its tracker keeps seeing the round they picked.
     */
    public function testApiV1HiddenResultsNameNoDraftEvent(): void
    {
        $browser = self::createClient();
        $connection = self::getContainer()->get(Connection::class);
        $event = $connection->fetchAssociative(
            'SELECT c.id, c.name FROM competition c INNER JOIN competition_round r ON r.competition_id = c.id WHERE r.id = :id',
            ['id' => CompetitionRoundFixture::ROUND_WJPC_QUALIFICATION],
        );
        self::assertIsArray($event);
        self::assertIsString($event['id']);
        self::assertIsString($event['name']);
        $id = HiddenResultApiCanary::saveWaiting($browser, $connection, PlayerFixture::PLAYER_REGULAR, [PlayerFixture::PLAYER_WITH_FAVORITES], ['hidden_until_round_id' => CompetitionRoundFixture::ROUND_WJPC_QUALIFICATION]);
        self::assertStringContainsString($event['name'], HiddenResultApiCanary::listOf($browser, PlayerFixture::PLAYER_WITH_FAVORITES), 'No canary: the event is not named.');

        $this->setDraft(self::COMPETITION, $event['id'], true);

        $content = HiddenResultApiCanary::listOf($browser, PlayerFixture::PLAYER_WITH_FAVORITES);
        self::assertStringContainsString($id, $content);
        self::assertStringNotContainsString($event['name'], $content);
        self::assertStringNotContainsString($event['id'], $content);
        self::assertStringNotContainsString(CompetitionRoundFixture::ROUND_WJPC_QUALIFICATION, $content);
        self::assertStringContainsString(CompetitionRoundFixture::ROUND_WJPC_QUALIFICATION, HiddenResultApiCanary::listOf($browser, PlayerFixture::PLAYER_REGULAR));
    }

    private function setDraft(string $table, string $id, bool $isDraft): void
    {
        self::getContainer()->get(Connection::class)->executeStatement(
            "UPDATE {$table} SET is_draft = :isDraft WHERE id = :id",
            ['isDraft' => $isDraft ? 'true' : 'false', 'id' => $id],
        );
    }

    private function surface(KernelBrowser $browser, string $url, null|string $selector): string
    {
        $crawler = $browser->request('GET', $url);
        self::assertResponseIsSuccessful();

        if ($selector === null) {
            return (string) $browser->getResponse()->getContent();
        }

        $section = $crawler->filter($selector);

        return $section->count() > 0 ? $section->outerHtml() : '';
    }

    private function postFollow(KernelBrowser $browser, string $url, string $target, bool $json = false, string $return = ''): void
    {
        $server = ['HTTP_ORIGIN' => 'http://localhost'];

        if ($json) {
            $server['HTTP_ACCEPT'] = 'application/json';
        }

        $browser->request('POST', $url, ['_token' => 'csrf-token', 'target' => $target, 'return' => $return], server: $server);
    }

    /**
     * A league whose home series is a draft is a 404 on every public surface (leagues PUB), for its organiser too - and so
     * is an unpublished league, except the page itself for whoever may edit it (the organisers' preview - noindex,
     * private no-store; the fragment, JSON and embed stay 404); the home's page omits a league that is not published.
     */
    public function testTheLeagueOfADraftHomeAndAnUnpublishedLeagueAreNotThere(): void
    {
        $browser = self::createClient();
        $urls = ['/en/leagues/' . LeagueFixture::LEAGUE_PAIRS_SLUG, '/en/league-table/' . LeagueFixture::LEAGUE_PAIRS, '/api/leagues/' . LeagueFixture::LEAGUE_PAIRS, '/embed/league/' . LeagueFixture::LEAGUE_PAIRS];

        foreach ($urls as $url) {
            $browser->request('GET', $url);
            self::assertResponseIsSuccessful('No canary: ' . $url);
        }

        $this->setDraft(self::SERIES, LeagueFixture::SERIES_BROOKFIELD, true);
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_WITH_STRIPE);

        foreach ($urls as $url) {
            $browser->request('GET', $url);
            self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND, 'A league of a draft home is shown: ' . $url);
        }

        $this->setDraft(self::SERIES, LeagueFixture::SERIES_BROOKFIELD, false);
        $browser->request('GET', '/en/series/' . LeagueFixture::SERIES_BROOKFIELD_SLUG);
        self::assertStringContainsString('/en/leagues/' . LeagueFixture::LEAGUE_PAIRS_SLUG, (string) $browser->getResponse()->getContent(), 'No canary: the series page does not link its league.');

        self::getContainer()->get(Connection::class)->executeStatement('UPDATE league SET published_at = NULL WHERE id = :id', ['id' => LeagueFixture::LEAGUE_PAIRS]);
        $browser->request('GET', '/en/series/' . LeagueFixture::SERIES_BROOKFIELD_SLUG);
        self::assertStringNotContainsString('/en/leagues/' . LeagueFixture::LEAGUE_PAIRS_SLUG, (string) $browser->getResponse()->getContent(), 'The series page links an unpublished league.');

        // The organiser (signed in above): only the page, as the preview
        foreach ($urls as $url) {
            $browser->request('GET', $url);
            if ($url === $urls[0]) {
                self::assertResponseIsSuccessful('The organiser has no preview of the unpublished league.');
                self::assertSelectorExists('[data-league-preview-banner]');
                self::assertSelectorExists('meta[name="robots"][content="noindex, nofollow"]');
                continue;
            }
            self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND, 'An unpublished league is shown to its organiser: ' . $url);
        }

        // Anybody else: 404 everywhere
        foreach ([null, PlayerFixture::PLAYER_REGULAR] as $viewer) {
            $browser->restart();
            if ($viewer !== null) {
                TestingLogin::asPlayer($browser, $viewer);
            }

            foreach ($urls as $url) {
                $browser->request('GET', $url);
                self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND, 'An unpublished league is shown: ' . $url);
            }
        }
    }

    /**
     * The round page of a league night links the league's table (round-results.md "Divisions") - a published league only
     */
    public function testTheRoundPageOfALeagueNightLinksOnlyAPublishedLeague(): void
    {
        $browser = self::createClient();
        $browser->followRedirects();
        $url = '/en/events/maplewood-taproom-league-nights/results/week-1-competitive';
        $line = sprintf('[data-official-league="%s"]', LeagueFixture::LEAGUE_PAIRS_SLUG);

        $page = $browser->request('GET', $url);
        self::assertResponseIsSuccessful();
        self::assertCount(1, $page->filter($line), 'No canary: the league night does not link its league.');
        self::assertSame('This night counts in ' . LeagueFixture::LEAGUE_PAIRS_NAME . ' by the league\'s own rules. See the league table', $page->filter($line)->text());
        self::assertStringEndsWith('/en/leagues/' . LeagueFixture::LEAGUE_PAIRS_SLUG, (string) $page->filter($line . ' a')->attr('href'));

        self::getContainer()->get(Connection::class)->executeStatement('UPDATE league SET published_at = NULL WHERE id = :id', ['id' => LeagueFixture::LEAGUE_PAIRS]);
        $page = $browser->request('GET', $url);
        self::assertResponseIsSuccessful();
        self::assertCount(0, $page->filter('[data-official-league]'), 'The round page links an unpublished league.');
        self::assertStringNotContainsString(LeagueFixture::LEAGUE_PAIRS_SLUG, (string) $browser->getResponse()->getContent());
    }

    /**
     * A league whose home is an organization (leagues H): public while the organization is, a 404 on every public surface
     * (API v1 too) once it is a draft or still waits for approval - and its page no longer lists it.
     */
    public function testTheLeagueOfADraftOrUnapprovedOrganizationHomeIsNotThere(): void
    {
        $browser = self::createClient();
        PatTestHelper::addBearerToken($browser, PatTestHelper::createToken($browser, PlayerFixture::PLAYER_WITH_STRIPE));
        $database = self::getContainer()->get(Connection::class);
        $urls = ['/en/leagues/' . LeagueFixture::LEAGUE_PAIRS_SLUG, '/en/league-table/' . LeagueFixture::LEAGUE_PAIRS, '/api/leagues/' . LeagueFixture::LEAGUE_PAIRS, '/embed/league/' . LeagueFixture::LEAGUE_PAIRS, '/api/v1/leagues/' . LeagueFixture::LEAGUE_PAIRS];
        $moveTo = static fn (string $organization) => $database->executeStatement('UPDATE league SET series_id = NULL, organization_id = :organization WHERE id = :id', ['organization' => $organization, 'id' => LeagueFixture::LEAGUE_PAIRS]);

        $moveTo(OrganizationFixture::ORGANIZATION_RIVERBEND);
        foreach ($urls as $url) {
            $browser->request('GET', $url);
            self::assertResponseIsSuccessful('No canary: ' . $url);
        }
        $browser->request('GET', '/en/organizations/' . OrganizationFixture::ORGANIZATION_RIVERBEND_SLUG);
        self::assertStringContainsString('/en/leagues/' . LeagueFixture::LEAGUE_PAIRS_SLUG, (string) $browser->getResponse()->getContent(), 'No canary: the organization page does not link its league.');

        foreach ([OrganizationFixture::ORGANIZATION_HARBOR_CLUB_DRAFT, OrganizationFixture::ORGANIZATION_MAPLE_PENDING] as $hiddenHome) {
            $moveTo($hiddenHome);
            foreach ($urls as $url) {
                $browser->request('GET', $url);
                self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND, 'A league of a hidden organization is shown: ' . $url);
            }
            $browser->request('GET', '/api/v1/leagues');
            self::assertStringNotContainsString(LeagueFixture::LEAGUE_PAIRS, (string) $browser->getResponse()->getContent(), 'API v1 lists a league of a hidden organization.');
        }
    }

    /**
     * The league page and embed never name the draft organization of the home series either (the JSON: the provider).
     */
    public function testTheLeaguePageAndEmbedNeverNameADraftOrganizationOfTheHome(): void
    {
        $browser = self::createClient();
        $database = self::getContainer()->get(Connection::class);
        $database->executeStatement('UPDATE competition_series SET organization_id = :organization WHERE id = :id', ['organization' => OrganizationFixture::ORGANIZATION_HARBOR_CLUB_DRAFT, 'id' => LeagueFixture::SERIES_BROOKFIELD]);
        $this->setDraft(self::ORGANIZATION, OrganizationFixture::ORGANIZATION_HARBOR_CLUB_DRAFT, true);

        foreach (['/en/leagues/' . LeagueFixture::LEAGUE_PAIRS_SLUG, '/en/league-table/' . LeagueFixture::LEAGUE_PAIRS, '/embed/league/' . LeagueFixture::LEAGUE_PAIRS, '/api/leagues/' . LeagueFixture::LEAGUE_PAIRS] as $url) {
            foreach ([null, PlayerFixture::PLAYER_REGULAR] as $viewer) {
                $browser->restart();
                if ($viewer !== null) {
                    TestingLogin::asPlayer($browser, $viewer);
                }

                $content = $this->surface($browser, $url, null);
                self::assertStringContainsString('Corner Crew', $content, 'No canary: ' . $url);
                self::assertStringNotContainsString(OrganizationFixture::ORGANIZATION_HARBOR_CLUB_DRAFT_NAME, $content, 'A draft organization is named on a league surface: ' . $url);
            }
        }
    }

    /**
     * API v1 leagues (package API): an unpublished league and a league of a draft home are neither listed nor answered
     * (404); a draft organization of the home series is never named; a draft member event's people are not in the
     * tables.
     */
    public function testApiV1LeaguesLeaveDraftsOut(): void
    {
        $browser = self::createClient();
        PatTestHelper::addBearerToken($browser, PatTestHelper::createToken($browser, PlayerFixture::PLAYER_WITH_STRIPE));
        $list = function () use ($browser): string {
            $browser->request('GET', '/api/v1/leagues');
            self::assertResponseIsSuccessful();

            return (string) $browser->getResponse()->getContent();
        };
        $detail = '/api/v1/leagues/' . LeagueFixture::LEAGUE_PAIRS;

        self::assertStringContainsString(LeagueFixture::LEAGUE_PAIRS, $list(), 'No canary: the published league is not listed.');
        $browser->request('GET', $detail);
        self::assertStringContainsString('Finn Marsh', (string) $browser->getResponse()->getContent(), 'No canary: venue B\'s people are not in the tables.');

        foreach ([LeagueFixture::LEAGUE_RIVERBEND, LeagueFixture::LEAGUE_QUIET_PINES] as $hidden) {
            self::assertStringNotContainsString($hidden, $list());
            $browser->request('GET', '/api/v1/leagues/' . $hidden);
            self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND);
        }

        // A draft member event: its people are not in the tables
        $this->setDraft(self::COMPETITION, LeagueFixture::VENUE_B, true);
        $browser->request('GET', $detail);
        self::assertResponseIsSuccessful();
        self::assertStringNotContainsString('Finn Marsh', (string) $browser->getResponse()->getContent());
        $this->setDraft(self::COMPETITION, LeagueFixture::VENUE_B, false);

        // The home series under a draft organization: listed and answered, the organization never named
        self::getContainer()->get(Connection::class)->executeStatement('UPDATE competition_series SET organization_id = :organization WHERE id = :id', ['organization' => OrganizationFixture::ORGANIZATION_HARBOR_CLUB_DRAFT, 'id' => LeagueFixture::SERIES_BROOKFIELD]);
        $this->setDraft(self::ORGANIZATION, OrganizationFixture::ORGANIZATION_HARBOR_CLUB_DRAFT, true);
        $listed = $list();
        self::assertStringContainsString(LeagueFixture::LEAGUE_PAIRS, $listed, 'No canary');
        self::assertStringNotContainsString(OrganizationFixture::ORGANIZATION_HARBOR_CLUB_DRAFT_NAME, $listed);
        $browser->request('GET', $detail);
        self::assertResponseIsSuccessful();
        self::assertStringNotContainsString(OrganizationFixture::ORGANIZATION_HARBOR_CLUB_DRAFT_NAME, (string) $browser->getResponse()->getContent());

        // A draft home series: neither listed nor answered
        $this->setDraft(self::SERIES, LeagueFixture::SERIES_BROOKFIELD, true);
        self::assertStringNotContainsString(LeagueFixture::LEAGUE_PAIRS, $list());
        $browser->request('GET', $detail);
        self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND);
    }

    /**
     * The head every league surface reads carries the names of the draft member events - for the organiser's publish
     * question only. A league names its member events on no public surface, published ones neither, so the control is the
     * head itself: it holds the name, the surfaces never do.
     */
    public function testTheLeagueSurfacesNeverNameADraftMemberEvent(): void
    {
        $browser = self::createClient();
        $this->setDraft(self::COMPETITION, LeagueFixture::VENUE_B, true);
        $head = self::getContainer()->get(GetLeaguePublicHead::class)->byId(LeagueFixture::LEAGUE_PAIRS);
        self::assertSame([LeagueFixture::VENUE_B => LeagueFixture::VENUE_B_NAME], $head->draftMemberNames, 'No canary: the head does not carry the name.');

        foreach ([null, PlayerFixture::PLAYER_REGULAR] as $viewer) {
            if ($viewer !== null) {
                TestingLogin::asPlayer($browser, $viewer);
            }

            foreach (['/en/leagues/' . LeagueFixture::LEAGUE_PAIRS_SLUG, '/en/league-table/' . LeagueFixture::LEAGUE_PAIRS, '/api/leagues/' . LeagueFixture::LEAGUE_PAIRS, '/embed/league/' . LeagueFixture::LEAGUE_PAIRS] as $url) {
                $content = $this->surface($browser, $url, null);
                // The other venue's team: the answer is the league's table, not an empty one
                self::assertStringContainsString('Corner Crew', $content, 'No canary: ' . $url);
                self::assertStringNotContainsString(LeagueFixture::VENUE_B_NAME, $content, 'A league surface names a draft member event: ' . $url);
                self::assertStringNotContainsString(LeagueFixture::VENUE_B, $content, 'A league surface carries the id of a draft member event: ' . $url);
            }
        }
    }

    /**
     * A member event turned draft after a guest's league page was cached (leagues PUB): the cache key holds the member
     * events public now, so the next guest never gets the cached page with the draft's teams - the visibility is not
     * signalled, it is read on every request.
     */
    public function testADraftMemberEventIsNotCountedAlsoAfterTheLeaguePageWasCached(): void
    {
        $browser = self::createClient();
        $browser->disableReboot();
        self::getContainer()->set('competition_standings_cache', new TraceableAdapter(new FilesystemAdapter('lgd_' . bin2hex(random_bytes(6)), 0, sys_get_temp_dir() . '/league-draft-canary')));

        foreach (['/en/leagues/' . LeagueFixture::LEAGUE_PAIRS_SLUG, '/api/leagues/' . LeagueFixture::LEAGUE_PAIRS, '/embed/league/' . LeagueFixture::LEAGUE_PAIRS] as $url) {
            $this->setDraft(self::COMPETITION, LeagueFixture::VENUE_B, false);
            $browser->request('GET', $url);
            self::assertStringContainsString('Finn Marsh', (string) $browser->getResponse()->getContent(), 'No canary: ' . $url);

            $this->setDraft(self::COMPETITION, LeagueFixture::VENUE_B, true);
            $browser->request('GET', $url);
            self::assertResponseIsSuccessful();
            self::assertStringNotContainsString('Finn Marsh', (string) $browser->getResponse()->getContent(), 'A cached league answer still shows a draft member event: ' . $url);
        }
    }

    /**
     * A personal claim link of a draft's participant (docs/features/competitions-management/participant-linking.md §6.5,
     * D17 draft rule): tokens can be prepared before publishing, but the claim page names neither the person nor the
     * event to a guest or a player off the team - the one "not valid" text with a 404 - and shows both once published.
     * Draft Night and Quiet Pines #1 (an edition of a draft series) get a participant with a link by SQL.
     */
    public function testTheClaimLinkOfADraftNamesNothing(): void
    {
        $browser = self::createClient();
        $connection = self::getContainer()->get(Connection::class);
        $items = [
            [self::COMPETITION, OrganizationFixture::COMPETITION_DRAFT_NIGHT, 'DraftNightC1aimToken22', 'Nora Nightowl'],
            [self::SERIES, OrganizationFixture::SERIES_QUIET_PINES_DRAFT, 'QuietPinesC1aimToken22', 'Pia Pinecone'],
        ];
        $competitions = [OrganizationFixture::COMPETITION_DRAFT_NIGHT, OrganizationFixture::EDITION_QUIET_PINES_1];

        foreach ($items as $index => [, , $token, $name]) {
            $connection->executeStatement(
                "INSERT INTO competition_participant (id, name, country, competition_id, source, claim_token) VALUES (:id, :name, 'cz', :competition, 'imported', :token)",
                ['id' => Uuid::uuid7()->toString(), 'name' => $name, 'competition' => $competitions[$index], 'token' => $token],
            );
        }

        foreach ($items as [$table, $id, $token, $name]) {
            foreach ([null, PlayerFixture::PLAYER_REGULAR] as $viewer) {
                $browser->restart();
                if ($viewer !== null) {
                    TestingLogin::asPlayer($browser, $viewer);
                }

                $this->setDraft($table, $id, false);
                $browser->request('GET', '/en/claim/' . $token);
                self::assertResponseIsSuccessful('No canary: the claim link of ' . $name . ' is not there once published');
                self::assertStringContainsString($name, (string) $browser->getResponse()->getContent(), 'No canary: ' . $name);

                $this->setDraft($table, $id, true);
                $browser->request('GET', '/en/claim/' . $token);
                self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND, 'A draft\'s claim link is public: ' . $name);
                self::assertStringNotContainsString($name, (string) $browser->getResponse()->getContent(), 'A draft\'s claim link names the person');
            }
        }
    }

    /**
     * "Something changed" (docs/features/event-changed.md): the bell line and the push of somebody going there
     */
    public function testWhatChangedAtADraftIsNotInTheBell(): void
    {
        $browser = self::createClient();
        $connection = self::getContainer()->get(Connection::class);
        $ids = ['event' => OrganizationFixture::COMPETITION_DRAFT_NIGHT, 'player' => PlayerFixture::PLAYER_REGULAR, 'row' => Uuid::uuid7()->toString(), 'line' => Uuid::uuid7()->toString()];
        $connection->executeStatement("UPDATE competition SET location = 'Canary Hall' WHERE id = ?", [$ids['event']]);
        $connection->insert('competition_participant', ['id' => $ids['row'], 'name' => 'Regular', 'competition_id' => $ids['event'], 'player_id' => $ids['player'], 'source' => 'self_joined']);
        $connection->executeStatement("INSERT INTO notification (id, player_id, type, notified_at, target_competition_participant_id) VALUES (?, ?, 'EventChanged', " . TestClock::SQL_NOW . ', ?)', [$ids['line'], $ids['player'], $ids['row']]);
        $connection->insert('event_as_told', ['id' => Uuid::uuid7()->toString(), 'player_id' => $ids['player'], 'competition_id' => $ids['event'], 'notification_id' => $ids['line'], 'changes' => '[{"kind": "place", "round": null, "day": false}]']);
        TestingLogin::asPlayer($browser, $ids['player']);

        foreach ([false, true] as $draft) {
            $this->setDraft(self::COMPETITION, $ids['event'], $draft);
            $browser->request('GET', '/en/notifications');
            self::assertResponseIsSuccessful();
            self::assertSame($draft ? 0 : 1, substr_count((string) $browser->getResponse()->getContent(), 'New place: Canary Hall'), $draft ? 'What changed at a draft is in the bell' : 'No canary: the line is not there');
        }
    }

    /**
     * The card of a competition round on the lock screen (docs/features/mobile-apps/lock-screen.md "A round")
     */
    public function testARoundOfADraftHasNoCardOnTheLockScreen(): void
    {
        self::createClient();
        $people = fn (): array => self::getContainer()->get(GetRoundCard::class)->people(CompetitionRoundFixture::ROUND_WJPC_FINAL);
        self::assertNotSame([], $people(), 'No canary: nobody has a card');

        $this->setDraft(self::COMPETITION, CompetitionFixture::COMPETITION_WJPC_2024, true);
        self::assertSame([], $people(), 'A draft is on a lock screen');
    }

    /**
     * Puzzled 2026, the story page (docs/features/puzzled-2026.md): the events of the year are tickets - never a draft,
     * in the owner's own story, an admin's preview of it, nor the owner's opt-in public page
     */
    public function testThePuzzledStoryShowsNoDraftEvent(): void
    {
        $browser = self::createClient();
        YearRecapSeeding::result(self::getContainer()->get(Connection::class), PlayerFixture::PLAYER_REGULAR, PuzzleFixture::PUZZLE_1000_04, '2026-06-06 10:00:00', competitionId: OrganizationFixture::COMPETITION_DRAFT_NIGHT);

        foreach ([PlayerFixture::PLAYER_REGULAR => '/en/puzzled/2026', PlayerFixture::PLAYER_ADMIN => '/en/puzzled/2026?as=player1'] as $viewer => $url) {
            TestingLogin::asPlayer($browser, $viewer);

            $this->setDraft(self::COMPETITION, OrganizationFixture::COMPETITION_DRAFT_NIGHT, false);
            self::assertStringContainsString(OrganizationFixture::COMPETITION_DRAFT_NIGHT_NAME, $this->surface($browser, $url, null), 'The story does not show the event once it is published - it is no canary.');

            $this->setDraft(self::COMPETITION, OrganizationFixture::COMPETITION_DRAFT_NIGHT, true);
            self::assertStringNotContainsString(OrganizationFixture::COMPETITION_DRAFT_NIGHT_NAME, $this->surface($browser, $url, null), 'A draft event is a ticket of the story.');
        }

        // The owner's opt-in public page, watched by a guest (docs/features/puzzled-2026.md "The public page")
        self::getContainer()->get(Connection::class)->executeStatement('UPDATE player_year_recap SET public_page_enabled = true WHERE player_id = :id', ['id' => PlayerFixture::PLAYER_REGULAR]);
        $browser->getCookieJar()->clear();
        $this->setDraft(self::COMPETITION, OrganizationFixture::COMPETITION_DRAFT_NIGHT, false);
        self::assertStringContainsString(OrganizationFixture::COMPETITION_DRAFT_NIGHT_NAME, $this->surface($browser, '/en/puzzled/2026/player1', null), 'The public page does not show the event once it is published - it is no canary.');
        $this->setDraft(self::COMPETITION, OrganizationFixture::COMPETITION_DRAFT_NIGHT, true);
        self::assertStringNotContainsString(OrganizationFixture::COMPETITION_DRAFT_NIGHT_NAME, $this->surface($browser, '/en/puzzled/2026/player1', null), 'A draft event is a ticket of the public page.');
    }

    /**
     * An event's collection (docs/features/collections/event-collections.md): while the event or its series is a draft
     * there is no list, no adding page and no "Pick one for us" for anybody off its team, and "Add to event…" does not name
     * the event - whatever the list's own settings say.
     */
    public function testTheCollectionOfADraftIsNotThere(): void
    {
        $browser = self::createClient();
        $connection = self::getContainer()->get(Connection::class);
        $targets = [
            [self::COMPETITION, OrganizationFixture::COMPETITION_DRAFT_NIGHT, EventCollectionSeeding::ofEvent($connection, OrganizationFixture::COMPETITION_DRAFT_NIGHT, 'everybody'), OrganizationFixture::COMPETITION_DRAFT_NIGHT_NAME],
            [self::SERIES, OrganizationFixture::SERIES_QUIET_PINES_DRAFT, EventCollectionSeeding::ofSeries($connection, OrganizationFixture::SERIES_QUIET_PINES_DRAFT, 'everybody'), OrganizationFixture::SERIES_QUIET_PINES_DRAFT_NAME],
            [self::SERIES, OrganizationFixture::SERIES_QUIET_PINES_DRAFT, EventCollectionSeeding::ofEvent($connection, OrganizationFixture::EDITION_QUIET_PINES_1, 'everybody'), OrganizationFixture::EDITION_QUIET_PINES_1_NAME],
        ];
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);

        foreach ($targets as [$table, $id, $collectionId, $name]) {
            EventCollectionSeeding::entry($connection, $collectionId, PlayerFixture::PLAYER_REGULAR, PuzzleFixture::PUZZLE_9000);
            $urls = [
                '/en/event-puzzles/' . $collectionId,
                '/en/event-puzzles/' . $collectionId . '/add',
                '/en/what-to-solve-next?event_collection=' . $collectionId . '&seed=abcd1234',
            ];
            $modal = function () use ($browser): string {
                $browser->request('POST', '/en/selected-puzzles/add-to-event', ['puzzleIds' => [PuzzleFixture::PUZZLE_500_01]], server: ['HTTP_TURBO_FRAME' => 'modal-frame']);
                self::assertResponseIsSuccessful();

                return (string) $browser->getResponse()->getContent();
            };

            $this->setDraft($table, $id, false);
            foreach ($urls as $url) {
                $browser->request('GET', $url);
                self::assertResponseIsSuccessful('published - or the test proves nothing: ' . $url);
            }
            self::assertStringContainsString($name, $modal());

            $this->setDraft($table, $id, true);
            foreach ($urls as $url) {
                $browser->request('GET', $url);
                self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND, $url);
            }
            self::assertStringNotContainsString($name, $modal());
        }
    }

    /**
     * A ranking over time (leagues/ranking.md): an event that turns into a draft takes its points along - from the table, a
     * person's opened lines, the JSON and the embed - before anything is counted again.
     */
    public function testADraftEventMakesNoPointsInARankingOverTime(): void
    {
        $browser = self::createClient();
        $browser->disableReboot();
        $data = $this->rankingData();
        $data->event('Spring Open', '2026-03-07 10:00:00', ['Robin Vale' => 1800]);
        $event = $data->event('Summer Secret', '2026-06-06 10:00:00', ['Robin Vale' => 1800, 'Dana Draft' => 1900])['event'];
        $ranking = $data->ranking();
        $page = $data->published($ranking);
        $lines = (string) $browser->request('GET', $page)->filter('[data-ranking-rows] turbo-frame')->first()->attr('src');
        $urls = [$page => 'Dana Draft', $lines => 'Summer Secret', '/api/leagues/' . $ranking => 'Dana Draft', '/embed/league/' . $ranking => 'Dana Draft'];

        foreach ($urls as $url => $secret) {
            $browser->request('GET', $url);
            self::assertStringContainsString($secret, (string) $browser->getResponse()->getContent(), 'No canary: ' . $url);
        }

        $this->setDraft(self::COMPETITION, $event, true);
        self::getContainer()->get(LeagueSnapshots::class)->changed($ranking);

        foreach ([null, PlayerFixture::PLAYER_ADMIN] as $viewer) {
            if ($viewer !== null) {
                TestingLogin::asPlayer($browser, $viewer);
            }

            foreach ($urls as $url => $secret) {
                $browser->request('GET', $url);
                self::assertResponseIsSuccessful($url);
                self::assertStringNotContainsString($secret, (string) $browser->getResponse()->getContent(), $url);
            }
        }

        $data->database->executeStatement('UPDATE organization SET is_draft = true WHERE id = :id', ['id' => OrganizationFixture::ORGANIZATION_RIVERBEND]);

        foreach (array_keys($urls) as $url) {
            $browser->request('GET', $url);
            self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND, 'The ranking of a draft organization is shown: ' . $url);
        }
    }

    /**
     * A shared time-lapse video of a draft event (venue.md §5 "Watching"): published, a guest and a signed-in stranger
     * watch it; as a draft nobody but its owner does
     */
    public function testATimelapseVideoOfADraftEventIsNotThere(): void
    {
        foreach (OnlineTimelapseScene::env() as $name => $value) {
            $this->overrideFeatureFlagEnvValue($name, $value);
        }

        try {
            $browser = self::createClient();
            $published = OnlineTimelapseScene::seed(self::getContainer());
            $browser->request('GET', OnlineTimelapseScene::watchPage($published));
            self::assertResponseIsSuccessful('Published, a guest watches it - else the canary proves nothing');

            $draft = OnlineTimelapseScene::seed(self::getContainer(), draft: true);

            foreach ([null, PlayerFixture::PLAYER_ADMIN] as $viewer) {
                $browser->getCookieJar()->clear();

                if ($viewer !== null) {
                    TestingLogin::asPlayer($browser, $viewer);
                }

                $browser->request('GET', OnlineTimelapseScene::watchPage($draft));
                self::assertResponseStatusCodeSame(404);
                $browser->request('GET', OnlineTimelapseScene::watchPage($published));
                self::assertResponseStatusCodeSame(404, 'The other video of the same event is gone with it');
            }

            // Its owner still watches her own
            TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);
            $browser->request('GET', OnlineTimelapseScene::watchPage($draft));
            self::assertResponseIsSuccessful();
        } finally {
            $this->restoreFeatureFlagEnv();
        }
    }

    /**
     * Giveaways of an online event (venue-parts.md §6): nothing of a draft's giveaways on its pages - they 404 for
     * anybody outside its team - and nothing anywhere else
     */
    public function testTheGiveawaysOfADraftAreNotThere(): void
    {
        $browser = self::createClient();
        $database = self::getContainer()->get(Connection::class);
        OnlineGiveawaysScene::seed($database, title: 'Draft Spring Giveaway');

        $browser->request('GET', OnlineGiveawaysScene::RESULTS_PAGE);
        self::assertStringContainsString('Draft Spring Giveaway', (string) $browser->getResponse()->getContent(), 'Published, the giveaway shows - else no canary');

        $database->executeStatement('UPDATE competition SET is_draft = true WHERE id = :id', ['id' => OnlineGiveawaysScene::COMPETITION]);
        $giveaways = self::getContainer()->get(GetPublicOnlineGiveaways::class);
        self::assertSame([], $giveaways->ofCompetition(OnlineGiveawaysScene::COMPETITION), 'The read itself leaves a draft out');

        foreach ([null, PlayerFixture::PLAYER_REGULAR] as $viewer) {
            if ($viewer !== null) {
                TestingLogin::asPlayer($browser, $viewer);
            }

            foreach ([OnlineGiveawaysScene::EVENT_PAGE, OnlineGiveawaysScene::RESULTS_PAGE] as $page) {
                $browser->request('GET', $page);
                // The draft's pages are its team's preview only (DraftNotVisible) - the 404 carries nothing of the event
                self::assertResponseStatusCodeSame(404, $page);
            }
        }
    }

    /**
     * The online venue's stage (venue-parts.md §3) of a draft event reaches no participant's page - only its hosts see
     * it, on the Studio's Stage tab (OnlineStageEndpointsTest). Whoever has a personal link of the test run hears its hosts
     * (decided 2026-12-29): the answer holds that they are on air, their ids in the hall and when the last of them counts
     * as gone (a page that died signals nothing) - and nothing else, no other moment of the stage either
     */
    public function testADraftEventsStageReachesNoParticipant(): void
    {
        $browser = self::createClient();
        $browser->disableReboot();
        OnlineStageScene::seed(self::getContainer(), PlayerFixture::PLAYER_ADMIN);

        // Somebody else of the team reloads their page: a moment of the stage that comes sooner than the host's end
        $presence = self::getContainer()->get(StagePresence::class);
        $nowMs = TestClock::timestamp() * 1000;
        $presence->beat(OnlineStageScene::COMPETITION, '2026-10-14', PlayerFixture::PLAYER_WITH_STRIPE, true, false, $nowMs);
        $presence->away(OnlineStageScene::COMPETITION, '2026-10-14', PlayerFixture::PLAYER_WITH_STRIPE, true, false, $nowMs);
        OnlineStageScene::forget(self::getContainer());

        foreach ([OnlineStageScene::READ, OnlineStageScene::READ_GUEST] as $read) {
            $browser->request('GET', $read);
            self::assertStringContainsString('"scene":"host"', (string) $browser->getResponse()->getContent(), "{$read}: published, the stage shows - else no canary");
            self::assertStringContainsString('"changesAtMs":' . ($nowMs + StagePresence::AWAY_GRACE_MS), (string) $browser->getResponse()->getContent(), "{$read}: the sooner moment is there - else no canary");
        }

        self::getContainer()->get(Connection::class)->executeStatement('UPDATE competition SET is_draft = true WHERE id = :id', ['id' => OnlineStageScene::COMPETITION]);
        self::getContainer()->get(\Doctrine\ORM\EntityManagerInterface::class)->clear();
        OnlineStageScene::forget(self::getContainer());

        foreach ([OnlineStageScene::READ, OnlineStageScene::READ_GUEST] as $read) {
            $browser->request('GET', $read);
            self::assertResponseIsSuccessful();
            $answer = json_decode((string) $browser->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR);
            self::assertIsArray($answer);
            self::assertNull($answer['stage'], $read);
            self::assertSame([], array_diff(array_keys($answer), ['stage', 'live', 'voices', 'changesAtMs', 'serverNowMs']), 'The voices alone: ' . $read);
            // The stage's own next moment is the reloading page's, sooner (seen above while published)
            self::assertSame($nowMs + StagePresence::GONE_AFTER_MS, $answer['changesAtMs'], 'The hosts\' end, no other moment of the stage: ' . $read);
        }

        // Nobody on the Stage: no moment at all, though the other page is still there
        $presence->left(OnlineStageScene::COMPETITION, '2026-10-14', PlayerFixture::PLAYER_ADMIN, $nowMs);
        OnlineStageScene::forget(self::getContainer());

        foreach ([OnlineStageScene::READ, OnlineStageScene::READ_GUEST] as $read) {
            $browser->request('GET', $read);
            $answer = json_decode((string) $browser->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR);
            self::assertIsArray($answer);
            self::assertSame([false, [], null], [$answer['live'], $answer['voices'], $answer['changesAtMs']], $read);
        }
    }

    /**
     * A draft event's stage while its round runs: no stage, so no puzzle camera either (venue-parts.md §3 "As built:
     * A0" - the Stage shows none anyway; the Broadcast's Live (B) brings its own case)
     */
    public function testADraftEventsStageGivesNoPuzzleCamera(): void
    {
        $browser = self::createClient();
        $browser->disableReboot();
        OnlineStageScene::seed(self::getContainer(), PlayerFixture::PLAYER_ADMIN);
        OnlineStageScene::live(self::getContainer(), PlayerFixture::PLAYER_ADMIN, PlayerFixture::PLAYER_ADMIN);
        $browser->request('GET', OnlineStageScene::READ);
        self::assertStringContainsString('"live":true', (string) $browser->getResponse()->getContent(), 'published, the stage shows - else no canary');

        self::getContainer()->get(Connection::class)->executeStatement('UPDATE competition SET is_draft = true WHERE id = :id', ['id' => OnlineStageScene::COMPETITION]);
        self::getContainer()->get(\Doctrine\ORM\EntityManagerInterface::class)->clear();
        OnlineStageScene::forget(self::getContainer());
        $browser->request('GET', OnlineStageScene::READ);
        self::assertResponseIsSuccessful();
        $content = (string) $browser->getResponse()->getContent();
        self::assertStringContainsString('"stage":null', $content);
        self::assertStringNotContainsString('"wall"', $content);
        self::assertStringNotContainsStringIgnoringCase(OnlineRoundsFixture::PARTICIPANT_ANONYMOUS, $content);
    }

    /**
     * The Broadcast's program page for OBS (venue-parts.md §3 "As built: B", `online_program*`): its link opens it once the
     * event is published; while it is a draft every part of it is a 404 - the page, its state, its people and its key
     */
    public function testTheProgramPageOfADraftIsNotThere(): void
    {
        $browser = self::createClient();
        $competition = OnlineRoundsFixture::COMPETITION_ONLINE_TEST_CUP;
        $bus = self::getContainer()->get(\Symfony\Component\Messenger\MessageBusInterface::class);
        $this->setDraft(self::COMPETITION, $competition, false);
        $bus->dispatch(new \SpeedPuzzling\Web\Message\ChangeOnlineStageSettings($competition, PlayerFixture::PLAYER_ADMIN, \SpeedPuzzling\Web\Value\StageSwitch::Broadcast, true));
        $link = \SpeedPuzzling\Web\Value\BroadcastLinkToken::generate();
        $bus->dispatch(new \SpeedPuzzling\Web\Message\RegenerateProgramToken($competition, PlayerFixture::PLAYER_ADMIN, $link->hash));
        $page = '/program/' . $link->token;

        self::assertStringContainsString('Online Test Cup', $this->surface($browser, $page, 'title'), 'No canary: the published event\'s program does not name it.');
        $browser->request('GET', $page . '/state');
        self::assertResponseIsSuccessful();

        $this->setDraft(self::COMPETITION, $competition, true);
        self::getContainer()->get(\Doctrine\ORM\EntityManagerInterface::class)->clear();

        foreach (['GET' => ['', '/state', '/people'], 'POST' => ['/key']] as $method => $paths) {
            foreach ($paths as $path) {
                $browser->request($method, $page . $path);
                self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND, 'A draft\'s program answers ' . $path);
                self::assertStringNotContainsString('Online Test Cup', (string) $browser->getResponse()->getContent());
            }
        }
    }

    /**
     * "Watch the broadcast" (venue-parts.md §3 "As built: B"): the organiser's stream beside the live results - open to
     * anybody once the event is published with its Broadcast on and a YouTube link, a 404 for a guest and a player off its
     * team while it is a draft (or its series is), its state too, and the old studio address leads nowhere then. Both items
     * get online timing with live video, the Broadcast and a link by SQL; spectators are not allowed.
     */
    public function testTheBroadcastWatchPageOfADraftIsNotThere(): void
    {
        $browser = self::createClient();
        $connection = self::getContainer()->get(Connection::class);
        $draftNight = [self::COMPETITION, OrganizationFixture::COMPETITION_DRAFT_NIGHT, OrganizationFixture::ROUND_DRAFT_NIGHT, OrganizationFixture::COMPETITION_DRAFT_NIGHT_NAME, OrganizationFixture::COMPETITION_DRAFT_NIGHT];
        $quietPinesRound = Uuid::uuid7()->toString();
        $connection->executeStatement(
            "INSERT INTO competition_round (id, competition_id, name, minutes_limit, starts_at, slug) VALUES (:id, :edition, 'Quiet Pines Round', 60, " . TestClock::SQL_NOW . " + INTERVAL '10 days', 'quiet-pines-round')",
            ['id' => $quietPinesRound, 'edition' => OrganizationFixture::EDITION_QUIET_PINES_1],
        );
        $quietPines = [self::SERIES, OrganizationFixture::SERIES_QUIET_PINES_DRAFT, $quietPinesRound, OrganizationFixture::EDITION_QUIET_PINES_1_NAME, OrganizationFixture::EDITION_QUIET_PINES_1];

        foreach ([$draftNight, $quietPines] as [$table, $id, $roundId, $name, $competitionId]) {
            $connection->executeStatement(
                "INSERT INTO online_round (id, round_id, enabled_at, detection_mode, video_enabled, participants_see_each_other, studio_enabled, recording_enabled, unfinished_measure, missing_piece_rule)
                 VALUES (:id, :round, " . TestClock::SQL_NOW . ", 'off', true, false, false, false, 'left', 'complete_required')",
                ['id' => Uuid::uuid7()->toString(), 'round' => $roundId],
            );
            $connection->executeStatement(
                "INSERT INTO online_stage_settings (id, competition_id, spectators_allowed, broadcast_enabled, stage_screen_share, youtube_url, changed_at) VALUES (:id, :competition, false, true, false, :link, " . TestClock::SQL_NOW . ')',
                ['id' => Uuid::uuid7()->toString(), 'competition' => $competitionId, 'link' => BroadcastWatchScene::LINK],
            );
            $watch = '/en/online-competitions/' . $competitionId . '/broadcast/watch';
            $old = '/en/online-rounds/' . $roundId . '/watch';

            $eventPage = $table === self::COMPETITION ? '/en/events/' . OrganizationFixture::COMPETITION_DRAFT_NIGHT_SLUG : null;

            $this->setDraft($table, $id, false);
            self::assertStringContainsString($name, $this->surface($browser, $watch, null), 'No canary: the published event\'s broadcast page does not show it.');

            // The event page's "Watch the broadcast" (RoundsTimelineBuilder): on the published page, never on a draft's
            if ($eventPage !== null) {
                self::assertStringContainsString('data-round-watch-broadcast', $this->surface($browser, $eventPage, null), 'No canary: the published event page has no "Watch the broadcast".');
            }

            $browser->request('GET', $watch . '/state');
            self::assertResponseIsSuccessful();
            $browser->request('GET', $old);
            self::assertResponseStatusCodeSame(Response::HTTP_FOUND, 'the old address moves to the broadcast');

            $this->setDraft($table, $id, true);

            if ($eventPage !== null) {
                TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_WITH_STRIPE);
                $browser->request('GET', $eventPage);
                self::assertResponseIsSuccessful('the team sees its draft');
                self::assertStringNotContainsString('data-round-watch-broadcast', (string) $browser->getResponse()->getContent(), 'A draft\'s page links its broadcast');
                $browser->getCookieJar()->clear();
            }

            foreach ([null, PlayerFixture::PLAYER_REGULAR] as $viewer) {
                if ($viewer !== null) {
                    TestingLogin::asPlayer($browser, $viewer);
                }

                foreach ([$watch, $watch . '/state', $old] as $url) {
                    $browser->request('GET', $url);
                    self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND, 'A draft\'s broadcast is public: ' . $url);
                    self::assertStringNotContainsString($name, (string) $browser->getResponse()->getContent(), $url);
                    // (the constant, never the id itself here: the test page of an error quotes these lines)
                    self::assertStringNotContainsString(BroadcastWatchScene::VIDEO, (string) $browser->getResponse()->getContent(), $url);
                }
            }

            $browser->getCookieJar()->clear();
        }
    }

    /**
     * A commentator seat's page by link (venue-parts.md §3 "As built: B" B3, `online_broadcast_seat*`): opens once the event
     * is published; while it is a draft every part of it is a 404 - the page, its state, its people and its key
     */
    public function testACommentatorSeatOfADraftIsNotThere(): void
    {
        $browser = self::createClient();
        $competition = OnlineRoundsFixture::COMPETITION_ONLINE_TEST_CUP;
        $bus = self::getContainer()->get(\Symfony\Component\Messenger\MessageBusInterface::class);
        $this->setDraft(self::COMPETITION, $competition, false);
        $bus->dispatch(new \SpeedPuzzling\Web\Message\ChangeOnlineStageSettings($competition, PlayerFixture::PLAYER_ADMIN, \SpeedPuzzling\Web\Value\StageSwitch::Broadcast, true));
        $day = self::getContainer()->get(\SpeedPuzzling\Web\Services\Stage\StageDays::class)->pick($competition, null);
        self::assertNotNull($day);
        $link = \SpeedPuzzling\Web\Value\BroadcastLinkToken::generate();
        $bus->dispatch(new \SpeedPuzzling\Web\Message\AddBroadcastSeat(\Ramsey\Uuid\Uuid::uuid7()->toString(), $competition, $day->scope, PlayerFixture::PLAYER_ADMIN, null, 'Commentary', $link->hash));
        $page = '/broadcast-seat/' . $link->token;

        self::assertStringContainsString('Online Test Cup', $this->surface($browser, $page, 'title'), 'No canary: the published event\'s seat does not name it.');
        $browser->request('GET', $page . '/state');
        self::assertResponseIsSuccessful();

        $this->setDraft(self::COMPETITION, $competition, true);
        self::getContainer()->get(\Doctrine\ORM\EntityManagerInterface::class)->clear();

        foreach (['GET' => ['', '/state', '/people'], 'POST' => ['/key']] as $method => $paths) {
            foreach ($paths as $path) {
                $browser->request($method, $page . $path);
                self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND, 'A draft\'s seat answers ' . $path);
                self::assertStringNotContainsString('Online Test Cup', (string) $browser->getResponse()->getContent());
            }
        }
    }
}
