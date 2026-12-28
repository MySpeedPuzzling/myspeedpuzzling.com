<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller;

use SpeedPuzzling\Web\Tests\TestClock;
use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\DataProvider;
use SpeedPuzzling\Web\Tests\DataFixtures\CompetitionFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\CompetitionRoundFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleSolvingTimeFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\TagFixture;
use SpeedPuzzling\Web\Value\DifficultyTier;
use SpeedPuzzling\Web\Tests\TestingLogin;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;

final class EventDetailControllerTest extends WebTestCase
{
    public function testAnonymousUserCanAccessPage(): void
    {
        $browser = self::createClient();

        $browser->request('GET', '/en/events/wjpc-2024');

        $this->assertResponseIsSuccessful();
    }

    public function testLoggedInUserCanAccessPage(): void
    {
        $browser = self::createClient();

        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);

        $browser->request('GET', '/en/events/wjpc-2024');

        $this->assertResponseIsSuccessful();
    }

    public function testAddMyTimeLinkIsShownToLoggedInPlayerOnStartedEvent(): void
    {
        $browser = self::createClient();

        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);

        // Euro Jigsaw Jam is approved and live today
        $browser->request('GET', '/en/events/euro-jigsaw-jam');

        $this->assertResponseIsSuccessful();
        $this->assertSelectorExists(self::addTimeLinkSelector(CompetitionFixture::COMPETITION_RECURRING_ONLINE));
    }

    public function testAddMyTimeLinkIsHiddenFromAnonymousVisitor(): void
    {
        $browser = self::createClient();

        $browser->request('GET', '/en/events/euro-jigsaw-jam');

        $this->assertResponseIsSuccessful();
        $this->assertSelectorNotExists(self::addTimeLinkSelector(CompetitionFixture::COMPETITION_RECURRING_ONLINE));
    }

    public function testAddMyTimeLinkIsHiddenOnUpcomingEvent(): void
    {
        $browser = self::createClient();

        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);

        // WJPC 2024 starts in 30 days
        $browser->request('GET', '/en/events/wjpc-2024');

        $this->assertResponseIsSuccessful();
        $this->assertSelectorNotExists(self::addTimeLinkSelector(CompetitionFixture::COMPETITION_WJPC_2024));
    }

    public function testConnectedParticipantSeesTheyAreGoingAndCanChange(): void
    {
        $browser = self::createClient();

        // PLAYER_REGULAR is connected to 'John Regular' of WJPC 2024, 'Jane Unconnected' is still unclaimed
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);

        $browser->request('GET', '/en/events/wjpc-2024');

        $this->assertResponseIsSuccessful();
        $this->assertSelectorTextContains('[data-testid="you-are-going"]', "You're going!");
        $this->assertSelectorTextContains(
            sprintf('a.btn-outline-secondary[href="/en/join-event/%s"]', CompetitionFixture::COMPETITION_WJPC_2024),
            'Change',
        );
        $this->assertSelectorExists(sprintf('form[action="/en/leave-event/%s"]', CompetitionFixture::COMPETITION_WJPC_2024));
    }

    public function testAfterTheEventWhoWasGoingReadsOnlyThatTheyWereOnTheList(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);
        self::getContainer()->get(Connection::class)->executeStatement(
            "UPDATE competition SET date_from = '2024-09-18', date_to = '2024-09-22' WHERE id = :id",
            ['id' => CompetitionFixture::COMPETITION_WJPC_2024],
        );

        $browser->request('GET', '/en/events/wjpc-2024');

        $this->assertResponseIsSuccessful();
        $this->assertSelectorTextSame('[data-testid="you-were-on-the-list"]', 'You were on the list.');
        $this->assertSelectorNotExists('[data-testid="you-are-going"]');
        $this->assertSelectorNotExists('#taking-part .btn-delete');
        $this->assertSelectorTextContains(sprintf('#taking-part a[href="/en/join-event/%s"]', CompetitionFixture::COMPETITION_WJPC_2024), 'Change');
    }

    /** Nobody goes to an event that is over: "I was there", and the page for picking a name speaks of no joining */
    public function testAfterTheEventIWasThere(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_ADMIN);
        $connection = self::getContainer()->get(Connection::class);
        $event = ['id' => CompetitionFixture::COMPETITION_WJPC_2024];
        $connection->executeStatement("UPDATE competition SET date_from = '2024-09-18', date_to = '2024-09-22' WHERE id = :id", $event);

        $crawler = $browser->request('GET', '/en/events/wjpc-2024');
        $link = $crawler->filter(sprintf('#taking-part a[href="/en/join-event/%s"]', CompetitionFixture::COMPETITION_WJPC_2024));
        self::assertSame('I was there', trim($link->text()));

        $crawler = $browser->click($link->link());
        $page = $crawler->filter('main')->text();
        self::assertStringContainsString('This is me', $page);
        self::assertStringNotContainsStringIgnoringCase('join', $page);

        $browser->submit($crawler->filter('input[name="self_join"]')->ancestors()->filter('form')->form());

        $this->assertResponseRedirects('/en/events/wjpc-2024');
        $page = $browser->followRedirect()->filter('body')->text();
        self::assertStringContainsString("You're on this event's list now.", $page);
        self::assertStringContainsString('You were on the list.', $page);
    }

    /** Linked by mistake, and the list has no free name to change to: "Not me" is the way out */
    public function testAfterTheEventNotMeTakesSomebodyOffTheList(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);
        $connection = self::getContainer()->get(Connection::class);
        $event = ['id' => CompetitionFixture::COMPETITION_WJPC_2024];
        $connection->executeStatement("UPDATE competition SET date_from = '2024-09-18', date_to = '2024-09-22' WHERE id = :id", $event);
        $connection->executeStatement('UPDATE competition_participant SET deleted_at = ' . TestClock::SQL_NOW . ' WHERE competition_id = :id AND player_id IS NULL', $event);

        $crawler = $browser->request('GET', '/en/events/wjpc-2024');
        $this->assertSelectorNotExists(sprintf('#taking-part a[href="/en/join-event/%s"]', CompetitionFixture::COMPETITION_WJPC_2024));
        $question = static fn (Crawler $page): null|string => $page->filter('form[action="/en/leave-event/' . CompetitionFixture::COMPETITION_WJPC_2024 . '"]')->attr('data-turbo-confirm');
        self::assertSame('Were you not there? The event leaves your profile. You can add it again with “I was there”.', $question($crawler));

        // An online event does not ask
        $connection->executeStatement('UPDATE competition SET is_online = true WHERE id = :id', $event);
        self::assertNull($question($browser->request('GET', '/en/events/wjpc-2024')));

        $browser->submit($crawler->filter('[data-testid="not-on-the-list"]')->form());

        $this->assertResponseRedirects('/en/events/wjpc-2024');
        self::assertSame(0, $connection->fetchOne(
            'SELECT count(*) FROM competition_participant WHERE competition_id = :id AND player_id = :player AND deleted_at IS NULL',
            [...$event, 'player' => PlayerFixture::PLAYER_REGULAR],
        ));
        $crawler = $browser->followRedirect();
        $this->assertSelectorNotExists('[data-testid="you-were-on-the-list"]');
        self::assertStringContainsString("You are not on this event's list any more.", $crawler->filter('body')->text());
    }

    public function testPlayerNotGoingIsOfferedImGoing(): void
    {
        $browser = self::createClient();

        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_ADMIN);

        $browser->request('GET', '/en/events/wjpc-2024');

        $this->assertResponseIsSuccessful();
        $this->assertSelectorNotExists('[data-testid="you-are-going"]');
        $this->assertSelectorTextContains(
            sprintf('a.btn-primary[href="/en/join-event/%s"]', CompetitionFixture::COMPETITION_WJPC_2024),
            "I'm going!",
        );
        $this->assertSelectorNotExists(sprintf('form[action="/en/leave-event/%s"]', CompetitionFixture::COMPETITION_WJPC_2024));
    }

    public function testMemberSeesDifficultyOfEventPuzzles(): void
    {
        $browser = self::createClient();

        // Event puzzles are the ones carrying the event's tag - no fixture puzzle has one
        $connection = self::getContainer()->get(Connection::class);
        $connection->executeStatement(
            'INSERT INTO tag_puzzle (tag_id, puzzle_id) VALUES (:tagId, :puzzleId)',
            ['tagId' => TagFixture::TAG_WJPC, 'puzzleId' => PuzzleFixture::PUZZLE_500_01],
        );
        $connection->executeStatement(
            "INSERT INTO puzzle_difficulty (puzzle_id, difficulty_score, difficulty_tier, confidence, sample_size, computed_at)
             VALUES (:puzzleId, 1.4, :tier, 'high', 30, " . TestClock::SQL_NOW . ")
             ON CONFLICT (puzzle_id) DO UPDATE SET difficulty_tier = EXCLUDED.difficulty_tier",
            ['puzzleId' => PuzzleFixture::PUZZLE_500_01, 'tier' => DifficultyTier::Hard->value],
        );

        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_WITH_STRIPE);

        $browser->request('GET', '/en/events/wjpc-2024');

        $this->assertResponseIsSuccessful();
        // The puzzle is in a round: a compact item there, with its difficulty for members
        $this->assertSelectorExists(sprintf('[data-round-puzzle="%s"] use[href$="#diff-hard"]', PuzzleFixture::PUZZLE_500_01));
    }

    public function testTaggedPuzzlesOfARoundShowInTheirRound(): void
    {
        $browser = self::createClient();

        $connection = self::getContainer()->get(Connection::class);
        foreach ([PuzzleFixture::PUZZLE_1000_01, PuzzleFixture::PUZZLE_500_01] as $puzzleId) {
            $connection->executeStatement(
                'INSERT INTO tag_puzzle (tag_id, puzzle_id) VALUES (:tagId, :puzzleId)',
                ['tagId' => TagFixture::TAG_WJPC, 'puzzleId' => $puzzleId],
            );
        }

        $crawler = $browser->request('GET', '/en/events/wjpc-2024');

        $this->assertResponseIsSuccessful();
        // Each in its round (the timeline), not again as a card below
        $this->assertSelectorExists(sprintf('#round-%s [data-round-puzzle="%s"]', CompetitionRoundFixture::ROUND_WJPC_QUALIFICATION, PuzzleFixture::PUZZLE_500_01));
        $this->assertSelectorExists(sprintf('#round-%s [data-round-puzzle="%s"]', CompetitionRoundFixture::ROUND_WJPC_FINAL, PuzzleFixture::PUZZLE_1000_01));
        // Each round links to its results
        $this->assertSelectorExists(sprintf('#round-%s a[href="/en/events/wjpc-2024/results/qualification-round"]', CompetitionRoundFixture::ROUND_WJPC_QUALIFICATION));
        self::assertCount(0, $crawler->filter('[id^="puzzle-list-item-"]'));
    }

    public function testRoundChipsAreShownWhenParticipantsAreAssignedToRounds(): void
    {
        $browser = self::createClient();

        $crawler = $browser->request('GET', '/en/events/wjpc-2024');

        $this->assertResponseIsSuccessful();
        $pill = $crawler->filter(sprintf('.filter-pill[data-live-filter-param="%s"]', CompetitionRoundFixture::ROUND_WJPC_QUALIFICATION));
        self::assertCount(1, $pill);
        self::assertSame('Qualification Round', $pill->text());
    }

    public function testRoundChipsAreHiddenWhenNobodyIsAssignedToARound(): void
    {
        $browser = self::createClient();

        self::getContainer()->get(Connection::class)->executeStatement('DELETE FROM competition_participant_round');

        $browser->request('GET', '/en/events/wjpc-2024');

        $this->assertResponseIsSuccessful();
        $this->assertSelectorNotExists(sprintf('[data-live-filter-param="%s"]', CompetitionRoundFixture::ROUND_WJPC_QUALIFICATION));
    }

    public function testUpcomingEventTitleIsItsFullName(): void
    {
        $browser = self::createClient();

        // WJPC 2024 starts in 30 days and its name carries the year
        $crawler = $browser->request('GET', '/en/events/wjpc-2024');

        $this->assertResponseIsSuccessful();
        self::assertSame('WJPC 2024 – MySpeedPuzzling', $crawler->filter('title')->text());
        // Upcoming events keep date + location in the meta description
        self::assertStringContainsString('in Prague', self::metaDescription($crawler));
    }

    public function testUpcomingEventWithoutYearInNameGetsTheYear(): void
    {
        $browser = self::createClient();
        $connection = self::getContainer()->get(Connection::class);
        $connection->executeStatement(
            "UPDATE competition SET name = 'Czech National Championship' WHERE id = :id",
            ['id' => CompetitionFixture::COMPETITION_CZECH_NATIONALS_2024],
        );

        $crawler = $browser->request('GET', '/en/events/czech-nationals-2024');

        $this->assertResponseIsSuccessful();
        self::assertSame(
            sprintf('Czech National Championship %s – MySpeedPuzzling', self::startYear(CompetitionFixture::COMPETITION_CZECH_NATIONALS_2024)),
            $crawler->filter('title')->text(),
        );
        // The heading stays the organiser's name
        self::assertSame('Czech National Championship', trim($crawler->filter('h1')->text()));
    }

    public function testPastEventTitleSaysResults(): void
    {
        $browser = self::createClient();
        self::moveToThePast(CompetitionFixture::COMPETITION_WJPC_2024);

        $crawler = $browser->request('GET', '/en/events/wjpc-2024');

        $this->assertResponseIsSuccessful();
        self::assertSame('WJPC 2024 Results – MySpeedPuzzling', $crawler->filter('title')->text());
        self::assertSame('WJPC 2024', trim($crawler->filter('h1')->text()));
    }

    public function testPastEventWithoutYearInNameGetsTheYearAndResults(): void
    {
        $browser = self::createClient();
        self::moveToThePast(CompetitionFixture::COMPETITION_WJPC_2024);
        self::getContainer()->get(Connection::class)->executeStatement(
            "UPDATE competition SET name = 'Puzzle Marathon' WHERE id = :id",
            ['id' => CompetitionFixture::COMPETITION_WJPC_2024],
        );

        $crawler = $browser->request('GET', '/en/events/wjpc-2024');

        $this->assertResponseIsSuccessful();
        self::assertSame(
            sprintf('Puzzle Marathon %s Results – MySpeedPuzzling', self::startYear(CompetitionFixture::COMPETITION_WJPC_2024)),
            $crawler->filter('title')->text(),
        );
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function providePastEventTitleInEveryLocale(): iterable
    {
        yield 'en' => ['/en/events/wjpc-2024', 'WJPC 2024 Results – MySpeedPuzzling'];
        yield 'cs' => ['/eventy/wjpc-2024', 'WJPC 2024 – výsledky – MySpeedPuzzling'];
        yield 'de' => ['/de/veranstaltungen/wjpc-2024', 'WJPC 2024 Ergebnisse – MySpeedPuzzling'];
        yield 'es' => ['/es/eventos/wjpc-2024', 'Resultados WJPC 2024 – MySpeedPuzzling'];
        yield 'fr' => ['/fr/evenements/wjpc-2024', 'Résultats WJPC 2024 – MySpeedPuzzling'];
        yield 'ja' => ['/ja/イベント/wjpc-2024', 'WJPC 2024 結果 – MySpeedPuzzling'];
    }

    #[DataProvider('providePastEventTitleInEveryLocale')]
    public function testPastEventTitleIsLocalized(string $url, string $expectedTitle): void
    {
        $browser = self::createClient();
        self::moveToThePast(CompetitionFixture::COMPETITION_WJPC_2024);

        $crawler = $browser->request('GET', $url);

        $this->assertResponseIsSuccessful();
        self::assertSame($expectedTitle, $crawler->filter('title')->text());
    }

    public function testUndatedEventTitleIsJustItsName(): void
    {
        $browser = self::createClient();
        self::getContainer()->get(Connection::class)->executeStatement(
            'UPDATE competition SET date_from = NULL, date_to = NULL WHERE id = :id',
            ['id' => CompetitionFixture::COMPETITION_RECURRING_ONLINE],
        );

        $crawler = $browser->request('GET', '/en/events/euro-jigsaw-jam');

        $this->assertResponseIsSuccessful();
        self::assertSame('Euro Jigsaw Jam – MySpeedPuzzling', $crawler->filter('title')->text());
    }

    public function testPastEventMetaDescriptionSaysHowManyResultsThereAre(): void
    {
        $browser = self::createClient();
        self::moveToThePast(CompetitionFixture::COMPETITION_WJPC_2024);
        $resultsCount = self::getContainer()->get(Connection::class)->fetchOne(
            'SELECT COUNT(*) FROM puzzle_solving_time WHERE competition_id = :id AND suspicious = false',
            ['id' => CompetitionFixture::COMPETITION_WJPC_2024],
        );
        self::assertIsNumeric($resultsCount);
        self::assertGreaterThan(1, (int) $resultsCount, 'Fixtures link several WJPC 2024 times');

        $crawler = $browser->request('GET', '/en/events/wjpc-2024');

        $this->assertResponseIsSuccessful();
        $description = self::metaDescription($crawler);
        self::assertStringStartsWith('WJPC 2024 results: ', $description);
        self::assertStringContainsString(sprintf('%d times added by puzzlers', (int) $resultsCount), $description);
        self::assertStringContainsString('in Prague', $description);
    }

    public function testPastEventWithoutResultsIsNamedLikeAnUpcomingOne(): void
    {
        $browser = self::createClient();
        // Over, but nobody added a result to it here - a "Results" title would disappoint searchers
        self::moveToThePast(CompetitionFixture::COMPETITION_CZECH_NATIONALS_2024);

        $crawler = $browser->request('GET', '/en/events/czech-nationals-2024');

        $this->assertResponseIsSuccessful();
        self::assertSame('Czech National Championship 2024 – MySpeedPuzzling', $crawler->filter('title')->text());
        self::assertStringStartsWith('Czech National Championship 2024 — speed puzzling competition on ', self::metaDescription($crawler));
    }

    public function testEventJsonLdImageIsTheStrippedLargeLogo(): void
    {
        $browser = self::createClient();

        // Approved, running, with a logo
        $browser->request('GET', '/en/events/api-reveal-test-competition');

        $this->assertResponseIsSuccessful();
        $event = self::jsonLdOfType((string) $browser->getResponse()->getContent(), 'Event');
        self::assertIsString($event['image'] ?? null);
        // The large stripped preset, never the uploaded original (may carry EXIF/GPS)
        self::assertStringEndsWith('/preset:puzzle_large/plain/api-reveal-logo.png', $event['image']);
    }

    public function testEventWithoutTaggedPuzzlesListsThePuzzlesOfItsRounds(): void
    {
        $browser = self::createClient();

        // No fixture puzzle carries the WJPC tag - the qualification and final rounds have two puzzles each
        $crawler = $browser->request('GET', '/en/events/wjpc-2024');

        $this->assertResponseIsSuccessful();
        self::assertEqualsCanonicalizing(
            [PuzzleFixture::PUZZLE_500_01, PuzzleFixture::PUZZLE_500_02],
            $crawler->filter(sprintf('#round-%s [data-round-puzzle]', CompetitionRoundFixture::ROUND_WJPC_QUALIFICATION))->each(static fn (Crawler $item): string => (string) $item->attr('data-round-puzzle')),
        );
        self::assertEqualsCanonicalizing(
            [PuzzleFixture::PUZZLE_1000_01, PuzzleFixture::PUZZLE_1000_02],
            $crawler->filter(sprintf('#round-%s [data-round-puzzle]', CompetitionRoundFixture::ROUND_WJPC_FINAL))->each(static fn (Crawler $item): string => (string) $item->attr('data-round-puzzle')),
        );
        $this->assertSelectorNotExists('[id^="puzzle-list-item-"]');
        $this->assertSelectorTextNotContains('main', 'No puzzles here');
    }

    public function testEventWithoutRoundsListsThePuzzlesPeopleLoggedTimesFor(): void
    {
        $browser = self::createClient();
        $connection = self::getContainer()->get(Connection::class);
        // Euro Jigsaw Jam has neither a tag nor rounds
        $connection->executeStatement(
            'UPDATE puzzle_solving_time SET competition_id = :competitionId WHERE id = :timeId',
            ['competitionId' => CompetitionFixture::COMPETITION_RECURRING_ONLINE, 'timeId' => PuzzleSolvingTimeFixture::TIME_01],
        );
        $puzzleId = $connection->fetchOne(
            'SELECT puzzle_id FROM puzzle_solving_time WHERE id = :timeId',
            ['timeId' => PuzzleSolvingTimeFixture::TIME_01],
        );
        self::assertIsString($puzzleId);

        $crawler = $browser->request('GET', '/en/events/euro-jigsaw-jam');

        $this->assertResponseIsSuccessful();
        self::assertSame(
            ['puzzle-list-item-' . $puzzleId],
            $crawler->filter('[id^="puzzle-list-item-"]')->each(static fn (Crawler $item): string => (string) $item->attr('id')),
        );
    }

    public function testEventWithoutAnyPuzzlesSaysSo(): void
    {
        $browser = self::createClient();

        $browser->request('GET', '/en/events/unapproved-puzzle-event');

        $this->assertResponseIsSuccessful();
        $this->assertSelectorNotExists('[id^="puzzle-list-item-"]');
        $this->assertSelectorTextContains('main', 'No puzzles here');
    }

    public function testResultsByRoundLinksEveryRoundWithResults(): void
    {
        $browser = self::createClient();

        $crawler = $browser->request('GET', '/en/events/wjpc-2024');

        $this->assertResponseIsSuccessful();
        self::assertSame(
            ['/en/events/wjpc-2024/results/qualification-round', '/en/events/wjpc-2024/results/final-round'],
            $crawler->filter('[data-round-results-link]')->each(static fn (Crawler $link): string => (string) $link->attr('href')),
        );
        $this->assertSelectorExists(sprintf('#round-%s [data-round-results-link]', CompetitionRoundFixture::ROUND_WJPC_QUALIFICATION));
    }

    public function testRoundWithoutResultsIsNotListed(): void
    {
        $browser = self::createClient();
        self::getContainer()->get(Connection::class)->executeStatement(
            'UPDATE puzzle_solving_time SET competition_round_id = NULL WHERE competition_round_id = :roundId',
            ['roundId' => CompetitionRoundFixture::ROUND_WJPC_FINAL],
        );

        $crawler = $browser->request('GET', '/en/events/wjpc-2024');

        $this->assertResponseIsSuccessful();
        self::assertSame(
            ['/en/events/wjpc-2024/results/qualification-round'],
            $crawler->filter('[data-round-results-link]')->each(static fn (Crawler $link): string => (string) $link->attr('href')),
        );
    }

    public function testEventThatIsNotPublicLinksNoRoundResults(): void
    {
        $browser = self::createClient();
        // Its round results pages answer 404
        self::getContainer()->get(Connection::class)->executeStatement(
            'UPDATE competition SET approved_at = NULL WHERE id = :id',
            ['id' => CompetitionFixture::COMPETITION_WJPC_2024],
        );

        $browser->request('GET', '/en/events/wjpc-2024');

        $this->assertResponseIsSuccessful();
        $this->assertSelectorNotExists('[data-round-results-link]');
        $this->assertSelectorNotExists('a[href^="/en/events/wjpc-2024/results/"]');
    }

    private static function addTimeLinkSelector(string $competitionId): string
    {
        return sprintf('a[href$="?competition=%s"]', $competitionId);
    }

    private static function moveToThePast(string $competitionId): void
    {
        self::getContainer()->get(Connection::class)->executeStatement(
            "UPDATE competition SET date_from = " . TestClock::SQL_NOW . " - INTERVAL '10 days', date_to = " . TestClock::SQL_NOW . " - INTERVAL '8 days' WHERE id = :id",
            ['id' => $competitionId],
        );
    }

    private static function startYear(string $competitionId): string
    {
        $dateFrom = self::getContainer()->get(Connection::class)->fetchOne(
            'SELECT date_from FROM competition WHERE id = :id',
            ['id' => $competitionId],
        );
        self::assertIsString($dateFrom);

        return new DateTimeImmutable($dateFrom)->format('Y');
    }

    public function testEventShowsItsDescriptionAsPlainText(): void
    {
        $browser = self::createClient();
        self::getContainer()->get(Connection::class)->executeStatement(
            'UPDATE competition SET description = :description WHERE id = :id',
            [
                'id' => CompetitionFixture::COMPETITION_WJPC_2024,
                'description' => "Three days in Prague\n<script>alert('x')</script>",
            ],
        );

        $crawler = $browser->request('GET', '/en/events/wjpc-2024');

        $this->assertResponseIsSuccessful();
        $description = $crawler->filter('[data-event-description]');
        self::assertCount(1, $description);
        self::assertSame("Three days in Prague <script>alert('x')</script>", $description->text());
        self::assertCount(1, $description->filter('br'));
        self::assertCount(0, $description->filter('script'));
        self::assertStringNotContainsString("<script>alert('x')</script>", (string) $browser->getResponse()->getContent());
    }

    public function testOnlineEventSaysOnlineOnceAndIsAVirtualLocation(): void
    {
        $browser = self::createClient();

        // An older online event: its location is still "Online"
        $crawler = $browser->request('GET', '/en/events/euro-jigsaw-jam');

        $this->assertResponseIsSuccessful();
        $header = $crawler->filter('main h1')->ancestors()->first();
        self::assertSame(1, substr_count($header->text(), 'Online'));

        $event = self::jsonLdOfType((string) $browser->getResponse()->getContent(), 'Event');
        self::assertIsArray($event['location'] ?? null);
        self::assertSame('VirtualLocation', $event['location']['@type'] ?? null);
        self::assertSame('https://schema.org/OnlineEventAttendanceMode', $event['eventAttendanceMode'] ?? null);
    }

    private static function metaDescription(Crawler $crawler): string
    {
        return (string) $crawler->filter('meta[name="description"]')->attr('content');
    }

    /**
     * @return array<mixed>
     */
    private static function jsonLdOfType(string $html, string $type): array
    {
        preg_match_all('/<script type="application\/ld\+json">(.*?)<\/script>/s', $html, $matches);

        foreach ($matches[1] as $json) {
            $decoded = json_decode($json, true, flags: JSON_THROW_ON_ERROR);

            if (is_array($decoded) && ($decoded['@type'] ?? null) === $type) {
                return $decoded;
            }
        }

        self::fail(sprintf('No %s JSON-LD on the page', $type));
    }
}
