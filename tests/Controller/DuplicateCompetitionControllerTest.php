<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller;

use DateTimeImmutable;
use DateTimeZone;
use Doctrine\DBAL\Connection;
use IntlDateFormatter;
use SpeedPuzzling\Web\Tests\DataFixtures\EventsPageFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\OfficialResultsFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\LeagueFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\OnlineRoundsFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\OrganizationFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\TestingLogin;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * "Duplicate" (docs/features/competitions-management/README.md "Duplicating an event"): signed in, COMPETITION_EDIT,
 * the stateless CSRF token on POST. GET asks for the new date (+ name, proposed for a series' next edition), POST makes
 * the copy on that date - a 303 to the new draft's edit page with a flash naming the date, 422 without a date; offered
 * in the ⋯ menu and on the edit page as a link.
 */
final class DuplicateCompetitionControllerTest extends WebTestCase
{
    private const string PATH = '/en/duplicate-event/' . OfficialResultsFixture::COMPETITION_RESULTS_CUP;

    public function testAGuestIsSentToSignIn(): void
    {
        $browser = self::createClient();

        $browser->request('POST', self::PATH, ['_token' => 'csrf-token'], server: ['HTTP_ORIGIN' => 'http://localhost']);

        self::assertResponseRedirects();
        self::assertStringContainsString('/login', (string) $browser->getResponse()->headers->get('Location'));
    }

    public function testAPlayerWhoCannotEditTheEventIsRefused(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);
        $before = $this->copies();

        $browser->request('POST', self::PATH, ['_token' => 'csrf-token'], server: ['HTTP_ORIGIN' => 'http://localhost']);

        self::assertResponseStatusCodeSame(403);
        self::assertSame($before, $this->copies());
    }

    public function testARequestFromAnotherSiteIsRefused(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_WITH_STRIPE);
        $before = $this->copies();

        $browser->request('POST', self::PATH, ['_token' => 'csrf-token'], server: ['HTTP_ORIGIN' => 'https://evil.example']);

        self::assertResponseStatusCodeSame(403);
        self::assertSame($before, $this->copies());
    }

    public function testTheOrganiserIsAskedForTheNewDateAndTheName(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_WITH_STRIPE);

        $browser->request('GET', self::PATH);

        self::assertResponseIsSuccessful();
        self::assertSelectorExists('form[data-duplicate-form][action^="' . self::PATH . '"] input.date-picker[name="dateFrom"][required]');
        // A one-time event: no date proposed, the same name
        self::assertInputValueSame('dateFrom', '');
        self::assertInputValueSame('name', 'Results Cup');
        self::assertSelectorTextContains('[data-source-date]', 'Copy of');
        self::assertSelectorExists('[data-what-moves]');
        // No `pick` round - nothing about formats
        self::assertSelectorNotExists('[data-duplicate-formats-reset]');
    }

    /**
     * Competition toolkit G3: rounds are copied without puzzles, so a `pick` round's copy is "One result for the round" -
     * the form and a flash after the copy say which round had which format.
     */
    public function testAPickRoundsFormatIsSaidToResetOnTheFormAndAfterTheCopy(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_WITH_STRIPE);
        $connection = self::getContainer()->get(Connection::class);
        $connection->executeStatement(
            "UPDATE competition_round SET puzzle_format = 'pick', puzzles_to_solve = 1 WHERE id = :id",
            ['id' => OfficialResultsFixture::ROUND_GROUP_A],
        );
        $name = self::text($connection->fetchOne('SELECT name FROM competition_round WHERE id = :id', ['id' => OfficialResultsFixture::ROUND_GROUP_A]));
        $puzzles = self::number($connection->fetchOne('SELECT COUNT(*) FROM competition_round_puzzle WHERE round_id = :id', ['id' => OfficialResultsFixture::ROUND_GROUP_A]));
        $format = $puzzles > 1
            ? $this->trans('competition_toolkit.round_format.name.pick', ['%count%' => '1', '%puzzles%' => (string) $puzzles])
            : $this->trans('competition_toolkit.round_format.name.all', ['%count%' => (string) $puzzles]);
        $line = $this->trans('event_duplicate.formats.round', ['%round%' => $name, '%format%' => $format]);

        $browser->request('GET', self::PATH);

        self::assertResponseIsSuccessful();
        self::assertSelectorCount(1, '[data-duplicate-formats-reset] li[data-duplicate-format-round]');
        self::assertSelectorTextSame('[data-duplicate-format-round="' . OfficialResultsFixture::ROUND_GROUP_A . '"]', $line);

        $browser->request('POST', self::PATH, ['_token' => 'csrf-token', 'dateFrom' => '2031-05-01', 'name' => 'Results Cup Pick'], server: ['HTTP_ORIGIN' => 'http://localhost']);

        self::assertResponseStatusCodeSame(303);
        /** @var Session $session */
        $session = $browser->getRequest()->getSession();
        // One message says all that is left to do
        self::assertSame([], $session->getFlashBag()->peek('warning'));
        self::assertStringContainsString($this->trans('event_duplicate.flash_formats'), self::text($session->getFlashBag()->peek('success')[0] ?? null));

        // The copy's round is `total` - it has no puzzles to pick from
        $copyFormats = $connection->fetchFirstColumn("SELECT cr.puzzle_format FROM competition_round cr INNER JOIN competition c ON c.id = cr.competition_id WHERE c.name = 'Results Cup Pick'");
        self::assertNotSame([], $copyFormats);
        self::assertSame(['total'], array_values(array_unique(array_map(self::text(...), $copyFormats))));
    }

    /**
     * spws-wizard.md package D: puzzle labels and puzzles unboxed on their own go with the puzzles - the form lists them
     * per round, a flash says it again after the copy; the page says what each round keeps
     */
    public function testPuzzleLabelsAndOwnUnboxedMarksAreSaidNotToBeCopied(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_WITH_STRIPE);
        $connection = self::getContainer()->get(Connection::class);
        $roundPuzzle = self::text($connection->fetchOne('SELECT id FROM competition_round_puzzle WHERE round_id = :id ORDER BY id LIMIT 1', ['id' => OfficialResultsFixture::ROUND_GROUP_A]));
        $connection->executeStatement("UPDATE competition_round_puzzle SET label = 'Challenge 4', unboxed = true WHERE id = :id", ['id' => $roundPuzzle]);
        $name = self::text($connection->fetchOne('SELECT name FROM competition_round WHERE id = :id', ['id' => OfficialResultsFixture::ROUND_GROUP_A]));
        $line = $this->trans('event_duplicate.puzzle_marks.round', [
            '%round%' => $name,
            '%marks%' => $this->trans('event_duplicate.puzzle_marks.labels', ['%count%' => '1']) . ', ' . $this->trans('event_duplicate.puzzle_marks.unboxed', ['%count%' => '1']),
        ]);

        $browser->request('GET', self::PATH);

        self::assertResponseIsSuccessful();
        self::assertSelectorExists('[data-duplicate-kept]');
        self::assertSelectorCount(1, '[data-duplicate-puzzle-marks] li');
        self::assertSelectorTextSame('[data-duplicate-puzzle-marks-round="' . OfficialResultsFixture::ROUND_GROUP_A . '"]', $line);
        self::assertSame('1 puzzle label', $this->trans('event_duplicate.puzzle_marks.labels', ['%count%' => '1']));

        $browser->request('POST', self::PATH, ['_token' => 'csrf-token', 'dateFrom' => '2031-05-01', 'name' => 'Results Cup Marks'], server: ['HTTP_ORIGIN' => 'http://localhost']);

        self::assertResponseStatusCodeSame(303);
        /** @var Session $session */
        $session = $browser->getRequest()->getSession();
        self::assertStringContainsString($this->trans('event_duplicate.flash_marks'), self::text($session->getFlashBag()->peek('success')[0] ?? null));
    }

    public function testOnlineTimingIsSaidToComeAlongOnlyWhereThereIsAny(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_ADMIN);

        $browser->request('GET', '/en/duplicate-event/' . OnlineRoundsFixture::COMPETITION_ONLINE_TEST_CUP);
        self::assertResponseIsSuccessful();
        self::assertSelectorTextSame('[data-duplicate-online]', $this->trans('event_duplicate.online.comes'));
        self::assertSelectorTextSame('[data-duplicate-online-again]', $this->trans('event_duplicate.online.again'));
        self::assertSelectorNotExists('[data-duplicate-slides]', 'no slide on its stage');
        self::assertSelectorNotExists('[data-duplicate-door], [data-duplicate-lounge], [data-duplicate-lounge-closed], [data-duplicate-lounge-again], [data-duplicate-collection], [data-duplicate-league]');

        // A deck on the stage comes along too (DuplicateCompetitionHandler::copySlides())
        self::getContainer()->get(Connection::class)->executeStatement(
            "INSERT INTO online_slide (id, competition_id, position, not_before_start, path, bytes, width, height, added_at) VALUES (gen_uuid_v7(), :c, 0, false, 'private/online-slides/x/a.jpg', 1, 16, 9, '2026-10-14 12:00:00')",
            ['c' => OnlineRoundsFixture::COMPETITION_ONLINE_TEST_CUP],
        );
        $browser->request('GET', '/en/duplicate-event/' . OnlineRoundsFixture::COMPETITION_ONLINE_TEST_CUP);
        self::assertSelectorTextSame('[data-duplicate-slides]', $this->trans('event_duplicate.slides_come'));

        // The event's own door, its lounge closed before the start and with slow chat, and the puzzles people bring
        $connection = self::getContainer()->get(Connection::class);
        $online = ['c' => OnlineRoundsFixture::COMPETITION_ONLINE_TEST_CUP];
        $connection->executeStatement("UPDATE competition SET online_door = '{\"who\": \"list\"}' WHERE id = :c", $online);
        $connection->executeStatement("INSERT INTO online_lounge (id, competition_id, scope, chat, hands_forced, closed_at) VALUES (gen_uuid_v7(), :c, 'hall:' || :c || ':2026-11-04', 'slow', false, '2026-11-04 17:00:00')", $online);
        $connection->executeStatement("INSERT INTO event_collection (id, competition_id, enabled, changed_at, who_can_add, who_can_see, created_at) VALUES (gen_uuid_v7(), :c, true, '2026-10-01 10:00:00', 'attendees', 'everybody', '2026-10-01 10:00:00')", $online);
        $browser->request('GET', '/en/duplicate-event/' . OnlineRoundsFixture::COMPETITION_ONLINE_TEST_CUP);
        self::assertSelectorTextSame('[data-duplicate-door]', $this->trans('event_duplicate.online.door'));
        self::assertSelectorTextSame('[data-duplicate-lounge]', $this->trans('event_duplicate.online.lounge'));
        self::assertSelectorTextSame('[data-duplicate-lounge-closed]', $this->trans('event_duplicate.online.lounge_closed'));
        self::assertSelectorNotExists('[data-duplicate-lounge-again]');
        self::assertSelectorTextSame('[data-duplicate-collection]', $this->trans('event_duplicate.again_collection'));

        // Closed only after the round had started: the copy's lounge is open again, and the page says so
        $connection->executeStatement("UPDATE competition_round SET stopwatch_status = 'running', stopwatch_started_at = '2026-11-04 16:30:00', stopwatch_first_started_at = '2026-11-04 16:30:00' WHERE competition_id = :c", $online);
        $browser->request('GET', '/en/duplicate-event/' . OnlineRoundsFixture::COMPETITION_ONLINE_TEST_CUP);
        self::assertSelectorNotExists('[data-duplicate-lounge-closed]');
        self::assertSelectorTextSame('[data-duplicate-lounge-again]', $this->trans('event_duplicate.online.lounge_again'));

        // Nights of a league: the copy's rounds are in no week of it
        $browser->request('GET', '/en/duplicate-event/' . LeagueFixture::VENUE_A);
        self::assertSelectorTextSame('[data-duplicate-league]', $this->trans('event_duplicate.again_league'));

        $browser->request('GET', self::PATH);
        self::assertSelectorNotExists('[data-duplicate-online], [data-duplicate-online-again], [data-duplicate-slides]');
    }

    public function testTheNextEditionOfASeriesIsProposedWithTheNextNumberAndTheSameGap(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_ADMIN);
        $connection = self::getContainer()->get(Connection::class);
        $session2 = new DateTimeImmutable(self::text($connection->fetchOne('SELECT date_from FROM competition WHERE id = :id', ['id' => EventsPageFixture::EDITION_HARBOR_2])));
        $session1 = new DateTimeImmutable(self::text($connection->fetchOne('SELECT date_from FROM competition WHERE id = :id', ['id' => EventsPageFixture::EDITION_HARBOR_1])));
        $gap = (int) $session1->diff($session2)->format('%a');

        $browser->request('GET', '/en/duplicate-event/' . EventsPageFixture::EDITION_HARBOR_2);

        self::assertResponseIsSuccessful();
        // "Session 2" → "Session 3", one gap after it
        self::assertInputValueSame('name', 'Session 3');
        self::assertInputValueSame('dateFrom', $session2->modify(sprintf('+%d days', $gap))->format('Y-m-d'));
    }

    public function testTheCopyIsMadeOnTheNewDateWithItsRoundsAndRegistrationMoved(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_WITH_STRIPE);
        $connection = self::getContainer()->get(Connection::class);
        $connection->executeStatement(
            "UPDATE competition SET registration_opens_at = '2030-01-01 08:00:00', registration_closes_at = '2030-01-20 20:00:00' WHERE id = :id",
            ['id' => OfficialResultsFixture::COMPETITION_RESULTS_CUP],
        );
        $sourceFrom = new DateTimeImmutable(self::text($connection->fetchOne('SELECT date_from FROM competition WHERE id = :id', ['id' => OfficialResultsFixture::COMPETITION_RESULTS_CUP])));
        $newDay = $sourceFrom->modify('+21 days');
        $before = $this->copies();

        $browser->request('POST', self::PATH, ['_token' => 'csrf-token', 'dateFrom' => $newDay->format('Y-m-d'), 'name' => 'Results Cup II'], server: ['HTTP_ORIGIN' => 'http://localhost']);

        self::assertResponseStatusCodeSame(303);
        self::assertSame($before, $this->copies());

        /** @var array{id: string, date_from: string, date_to: string, registration_opens_at: string, registration_closes_at: string, is_draft: bool} $copy */
        $copy = $connection->fetchAssociative("SELECT id, date_from, date_to, registration_opens_at, registration_closes_at, is_draft FROM competition WHERE name = 'Results Cup II'");
        // A copy with rounds opens its rounds page - a round's time or who competes is what a copy changes most
        self::assertResponseRedirects('/en/manage-event-rounds/' . $copy['id']);
        self::assertTrue($copy['is_draft']);
        self::assertSame($newDay->format('Y-m-d'), substr($copy['date_from'], 0, 10));
        self::assertSame($newDay->format('Y-m-d'), substr($copy['date_to'], 0, 10));
        self::assertSame('2030-01-22 08:00:00', $copy['registration_opens_at']);
        self::assertSame('2030-02-10 20:00:00', $copy['registration_closes_at']);

        $sourceStarts = $connection->fetchFirstColumn('SELECT starts_at FROM competition_round WHERE competition_id = :id ORDER BY starts_at', ['id' => OfficialResultsFixture::COMPETITION_RESULTS_CUP]);
        $copyStarts = $connection->fetchFirstColumn('SELECT starts_at FROM competition_round WHERE competition_id = :id ORDER BY starts_at', ['id' => $copy['id']]);
        self::assertCount(5, $copyStarts);

        // Three weeks later at the same time of day in the rounds' zone (Brno)
        $prague = new DateTimeZone('Europe/Prague');

        foreach ($sourceStarts as $index => $start) {
            self::assertSame(
                (new DateTimeImmutable(self::text($start), new DateTimeZone('UTC')))->setTimezone($prague)->modify('+21 days')->format('Y-m-d H:i'),
                (new DateTimeImmutable(self::text($copyStarts[$index]), new DateTimeZone('UTC')))->setTimezone($prague)->format('Y-m-d H:i'),
            );
        }

        $formatted = (new IntlDateFormatter('en_GB', IntlDateFormatter::LONG, IntlDateFormatter::NONE, 'UTC'))->format($newDay);
        self::assertIsString($formatted);
        self::assertSame([$this->trans('event_duplicate.flash_dated_rounds', ['%date%' => $formatted])], $this->flashes($browser));

        $crawler = $browser->followRedirect();
        self::assertResponseIsSuccessful();
        self::assertSelectorCount(5, 'a[href^="/en/edit-event-round/"]');
        $editLink = (string) $crawler->filter('[data-edit-event-link]')->attr('href');
        self::assertStringStartsWith('/en/edit-event/' . $copy['id'], $editLink);

        $browser->request('GET', $editLink);
        self::assertResponseIsSuccessful();
        self::assertSelectorExists('a[data-duplicate-link][href^="/en/duplicate-event/' . $copy['id'] . '"]');
    }

    public function testWithoutADateTheFormComesBackWith422(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_WITH_STRIPE);
        $before = $this->copies();

        $browser->request('POST', self::PATH, ['_token' => 'csrf-token', 'dateFrom' => '', 'name' => 'Results Cup'], server: ['HTTP_ORIGIN' => 'http://localhost']);

        self::assertResponseStatusCodeSame(422);
        self::assertSelectorExists('form[data-duplicate-form]');
        // The notice on top; organizer_landing_controller.js goes on to the first wrong field
        self::assertSelectorTextContains('[data-controller~="organizer-landing"] [data-organizer-refused]', $this->trans('organizer.not_saved'));
        self::assertSelectorTextContains('form[data-duplicate-form]', $this->trans('event_duplicate.form.date_required'));
        // The field that is seen is the date picker's own: it takes the red edge from the options
        self::assertStringContainsString('is-invalid', (string) $browser->getCrawler()->filter('[data-duplicate-form] input[name="dateFrom"]')->attr('data-datepicker-options'));
        self::assertSame($before, $this->copies());
    }

    public function testAPlayerWhoCannotEditTheEventCannotOpenTheForm(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);

        $browser->request('GET', self::PATH);

        self::assertResponseStatusCodeSame(403);
    }

    public function testTheManageMenuOffersIt(): void
    {
        $browser = self::createClient();
        // On the team of the organization the series is under
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_WITH_FAVORITES);

        $browser->request('GET', '/en/event-actions/competition/' . OrganizationFixture::EDITION_LANTERN_1);

        self::assertResponseIsSuccessful();
        self::assertSelectorExists('a[data-duplicate][href^="/en/duplicate-event/' . OrganizationFixture::EDITION_LANTERN_1 . '"]');
    }

    private function copies(): int
    {
        return self::number(self::getContainer()->get(Connection::class)->fetchOne("SELECT COUNT(*) FROM competition WHERE name = 'Results Cup'"));
    }

    /**
     * @return list<mixed>
     */
    private function flashes(KernelBrowser $browser): array
    {
        /** @var Session $session */
        $session = $browser->getRequest()->getSession();

        return array_values($session->getFlashBag()->peek('success'));
    }

    /**
     * @param array<string, string> $parameters
     */
    private function trans(string $key, array $parameters = []): string
    {
        return self::getContainer()->get(TranslatorInterface::class)->trans($key, $parameters);
    }

    private static function text(mixed $value): string
    {
        self::assertIsString($value);

        return $value;
    }

    private static function number(mixed $value): int
    {
        self::assertIsNumeric($value);

        return (int) $value;
    }
}
