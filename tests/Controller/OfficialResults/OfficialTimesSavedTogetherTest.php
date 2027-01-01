<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller\OfficialResults;

use Doctrine\DBAL\Connection;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Message\AddPuzzleSolvingTime;
use SpeedPuzzling\Web\Tests\DataFixtures\OfficialResultsFixture as F;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\TestClock;
use SpeedPuzzling\Web\Tests\TestingLogin;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\DomCrawler\Field\ChoiceFormField;
use Symfony\Component\DomCrawler\Form;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * Several official times saved at once from "Your official times" (official-results.md "Several at once") - on the Results
 * Cup with weeks added to it, each with a puzzle nobody has solved. PLAYER_ADMIN is Anna.
 */
final class OfficialTimesSavedTogetherTest extends WebTestCase
{
    private const string LIST_URL = '/en/your-official-times/' . F::COMPETITION_RESULTS_CUP;
    private const string ANNA = PlayerFixture::PLAYER_ADMIN;

    private KernelBrowser $browser;

    protected function setUp(): void
    {
        $this->browser = self::createClient();
        // Only the weeks below
        $this->database()->executeStatement('UPDATE competition_round SET results_published_at = NULL WHERE competition_id = :event', ['event' => F::COMPETITION_RESULTS_CUP]);
        TestingLogin::asPlayer($this->browser, self::ANNA);
    }

    public function testNineOfTenAreSavedAndTheTenthIsRefused(): void
    {
        for ($week = 1; $week <= 10; $week++) {
            $this->week($week, 3000 + $week);
        }

        // Somebody follows Anna
        $this->database()->executeStatement('UPDATE player SET favorite_players = :players WHERE id = :id', ['players' => json_encode([self::ANNA], JSON_THROW_ON_ERROR), 'id' => PlayerFixture::PLAYER_REGULAR]);

        $list = $this->browser->request('GET', self::LIST_URL);
        self::assertSame(range(1, 10), self::weeks($list, '[data-own-official-times-ticks]'));
        self::assertCount(10, $list->filter('input[name="times[]"][checked]'));
        self::assertCount(0, $list->filter('input[name="first_tries[]"][checked]'));
        self::assertCount(0, $list->filter('[data-own-official-times-list]'));
        // Above the first row and once more under the last one
        self::assertSame(['Add these 10 times', 'Add these 10 times'], $list->filter('.own-times-button-counted')->each(static fn (Crawler $label): string => $label->text()));

        // While the page stands open, a time is typed on the fifth puzzle by hand
        $this->typeATime(self::puzzle(5), '0:50:12');
        self::assertSame(1, $this->bellsAbout('puzzle_id', self::puzzle(5)), 'The follower hears of a typed one.');
        $form = $list->filter('[data-own-official-times-together]')->form();
        self::tick($form, 'first_tries', 2);
        $this->browser->submit($form);
        self::assertResponseStatusCodeSame(303);
        $answer = $this->browser->followRedirect();

        self::assertCount(1, $answer->filter('[role="status"][data-own-official-times-saved]'), 'Said once, above the rows.');
        // Turbo brings the answer into view, whichever button was tapped
        self::assertCount(1, $answer->filter('#own-official-times[autoscroll] > [data-own-official-times-saved]:first-child'));
        self::assertSelectorTextContains('[data-own-official-times-saved] .is-done', '9 of your times are on your profile now.');
        self::assertSelectorTextContains('[data-own-official-times-saved] .is-waiting', '1 of your times could not be added. Please add it with its own button.');
        self::assertSame('/en/player-results/' . self::ANNA . '?sort=newest', $answer->filter('[data-own-official-times-saved] a')->attr('href'));
        self::assertSame([1, 2, 3, 4, 6, 7, 8, 9, 10], self::weeks($answer, '[data-own-official-times-ticks]'), 'The saved ones stay where they stood.');
        self::assertCount(9, $answer->filter('[data-own-official-times-ticks] [data-official-on-profile]'));
        self::assertSame([5], self::weeks($answer, '[data-own-official-times-list]'));
        // "Show me" leads to it
        self::assertSame('#own-official-time-not-added', $answer->filter('[data-own-official-times-saved] .is-waiting a')->attr('href'));
        self::assertStringEndsWith('05', (string) $answer->filter('#own-official-time-not-added')->attr('data-own-official-time'));
        self::assertCount(0, $answer->filter('input[name="times[]"]'));

        $saved = $this->saved();
        self::assertSame([1, 2, 3, 4, 6, 7, 8, 9, 10], array_keys($saved));

        foreach ($saved as $week => $row) {
            self::assertSame(3000 + $week, $row['seconds_to_solve']);
            self::assertSame(self::round($week), $row['competition_round_id']);
            self::assertSame($row['round_day'], $row['solved_day']);
            self::assertSame($week === 2, $row['first_attempt']);
        }

        self::assertSame(1, $this->resultsWith('puzzle_id', self::puzzle(5)), 'The one typed by hand, no second one.');
        self::assertSame(0, $this->bellsAbout('created_via', 'official_entry'), 'No bell for each.');

        // Said once
        $again = $this->browser->request('GET', self::LIST_URL);
        self::assertSelectorNotExists('[data-own-official-times-saved]');
        self::assertSame([5], self::weeks($again, '[data-own-official-times-list]'));

        // The button tapped twice: the second request finds everything done and says the same
        $this->browser->submit($form);
        $this->browser->followRedirect();
        self::assertSelectorTextContains('[data-own-official-times-saved] .is-done', '9 of your times are on your profile now.');
        self::assertCount(9, $this->saved());
    }

    /**
     * Each of these is refused by the server alone, whatever a browser sends
     */
    public function testWhatChangedMeanwhileOrIsNotTheirsIsNotSaved(): void
    {
        $this->week(1, 3001);
        $this->week(2, 3002);
        $this->week(3, 3003);
        $list = $this->browser->request('GET', self::LIST_URL);
        $token = (string) $list->filter('[data-own-official-times-together] input[name="_token"]')->attr('value');
        $mine = self::choices($list);
        self::assertCount(3, $mine);

        // The organiser corrects the first one, Ben's own entry is sent as the second, the third is no choice at all
        $this->database()->executeStatement('UPDATE competition_participant_round SET result_seconds = 2999 WHERE id = :id', ['id' => self::entry(1)]);
        $this->entryOf(2, F::PARTICIPANT_BEN, 3500);
        $bens = str_replace([self::entry(2), 's3002'], [self::entry(2, 1), 's3500'], $mine[1]);
        self::assertNotSame($mine[1], $bens);
        $this->send($token, [$mine[0], $bens, 'team:nobody', 's']);
        self::assertSelectorTextContains('[data-own-official-times-saved]', '2 of your times could not be added.');
        self::assertSelectorTextNotContains('[data-own-official-times-saved]', 'button');
        self::assertSame([], $this->saved());

        // Its token is too old
        $this->send('old', $mine);
        self::assertSelectorTextContains('[data-own-official-times-saved] .is-problem', 'please try again');
        self::assertSame([], $this->saved());

        // Taken back into a draft, and an online event: no list and nothing saved
        foreach (['approved_at = NULL, rejected_at = NULL', 'approved_at = ' . TestClock::SQL_NOW . ', is_online = true'] as $change) {
            $this->database()->executeStatement("UPDATE competition SET {$change} WHERE id = :id", ['id' => F::COMPETITION_RESULTS_CUP]);
            $this->browser->request('POST', self::LIST_URL, ['_token' => $token, 'times' => $mine]);
            self::assertResponseStatusCodeSame(404);
            self::assertSame([], $this->saved());
        }

        // Public again: nothing is said about what was sent meanwhile
        $this->database()->executeStatement('UPDATE competition SET is_online = false WHERE id = :id', ['id' => F::COMPETITION_RESULTS_CUP]);
        self::assertCount(0, $this->browser->request('GET', self::LIST_URL)->filter('[data-own-official-times-saved]'));
        self::assertResponseIsSuccessful();
    }

    /**
     * A time about which the add form would ask has its own button only
     */
    public function testATimeThatRaisesAQuestionHasNoTick(): void
    {
        for ($week = 1; $week <= 9; $week++) {
            $this->week($week, 3000 + $week);
        }

        // 1 and 2 stay. 3: a result of another year. 4: with a partner who saved it. 5: waits to be shown, in no event.
        $this->typeATime(self::puzzle(3), '1:10:00', '-400 days');
        $this->typeATime(self::puzzle(4), '1:10:00', '-400 days', PlayerFixture::PLAYER_REGULAR_USER_ID, ['#admin']);
        $this->database()->executeStatement(
            "INSERT INTO hidden_result (id, member_player_ids, kind, payload, release_at, status, created_at, player_id, puzzle_id) VALUES (:id, '[]', 'time', :payload, " . TestClock::SQL_NOW . " + INTERVAL '3 days', 'waiting', " . TestClock::SQL_NOW . ', :player, :puzzle)',
            ['id' => Uuid::uuid7()->toString(), 'payload' => json_encode(['time' => '01:10:00', 'competition_id' => Uuid::uuid7()->toString(), 'group_players' => []], JSON_THROW_ON_ERROR), 'player' => self::ANNA, 'puzzle' => self::puzzle(5)],
        );
        // 6: the organiser's sheet was imported too, nobody claimed the same time. 7: far too fast. 8: a night whose day is not known
        $this->typeATime(self::puzzle(6), '0:50:06');
        $this->database()->executeStatement("UPDATE puzzle_solving_time SET player_id = NULL, created_via = 'event_import', competition_id = :event WHERE puzzle_id = :puzzle", ['event' => F::COMPETITION_RESULTS_CUP, 'puzzle' => self::puzzle(6)]);
        $this->database()->executeStatement('UPDATE competition_participant_round SET result_seconds = 240 WHERE id = :id', ['id' => self::entry(7)]);
        $this->database()->executeStatement('UPDATE competition_round SET day_known = false WHERE id = :id', ['id' => self::round(8)]);
        // 9 and 10: two rounds on one puzzle
        $this->week(10, 3010, puzzle: 9);
        // 11: an unfinished one asks nothing
        $this->week(11, null, placed: 412);

        $list = $this->browser->request('GET', self::LIST_URL);
        self::assertSame([1, 2, 11], self::weeks($list, '[data-own-official-times-ticks]'));
        self::assertSame([3, 4, 5, 6, 7, 8, 9, 10], self::weeks($list, '[data-own-official-times-list]'));
        self::assertCount(8, $list->filter('[data-own-official-times-list] [data-official-add-to-profile]'));
        self::assertSelectorTextSame('h2.part-title', 'One by one');

        // "All of them were my first try", as without a script
        $form = $list->filter('[data-own-official-times-together]')->form();
        $all = $form['all_first_tries'];
        self::assertInstanceOf(ChoiceFormField::class, $all);
        $all->tick();
        $this->browser->submit($form);
        $this->browser->followRedirect();
        self::assertSelectorTextContains('[data-own-official-times-saved]', '3 of your times are on your profile now.');
        $saved = $this->saved();
        self::assertSame([1, 2, 11], array_keys($saved));
        self::assertSame([true, true, true], array_column($saved, 'first_attempt'));
        self::assertNull($saved[11]['seconds_to_solve']);
        self::assertSame(412, $saved[11]['pieces_placed']);
    }

    /**
     * Twenty at once: the twenty-first waits for the next time, ticked then. One time alone keeps its own button
     */
    public function testNoMoreThanTwentyAtOnce(): void
    {
        for ($week = 1; $week <= 22; $week++) {
            $this->week($week, 3000 + $week);
        }

        $list = $this->browser->request('GET', self::LIST_URL);
        self::assertCount(22, $list->filter('input[name="times[]"]'));
        self::assertCount(20, $list->filter('input[name="times[]"][checked]'));
        self::assertSelectorTextContains('[data-own-official-times-together]', 'Up to 20 at once');

        $this->send((string) $list->filter('input[name="_token"]')->attr('value'), self::choices($list));
        self::assertSelectorTextContains('[data-own-official-times-saved]', '20 of your times are on your profile now.');
        self::assertCount(20, $this->saved());
        $list = $this->browser->request('GET', self::LIST_URL);
        self::assertCount(2, $list->filter('input[name="times[]"][checked]'));
        self::assertCount(1, $list->filter('.own-times-button'));
        self::assertSelectorNotExists('input[name="all_first_tries"]');

        $this->typeATime(self::puzzle(21), '0:50:21');
        $list = $this->browser->request('GET', self::LIST_URL);
        self::assertCount(0, $list->filter('input[name="times[]"]'));
        self::assertSelectorNotExists('h2.part-title');
        self::assertSame([21, 22], self::weeks($list, '[data-own-official-times-list]'));
    }

    /**
     * @param list<string> $times
     */
    private function send(string $token, array $times): void
    {
        $this->browser->request('POST', self::LIST_URL, ['_token' => $token, 'times' => $times]);
        self::assertResponseRedirects(self::LIST_URL, 303);
        $this->browser->followRedirect();
    }

    private static function tick(Form $form, string $name, int $week): void
    {
        $fields = $form[$name];
        self::assertIsArray($fields);

        // In the order of the rows
        $field = $fields[$week - 1] ?? null;
        self::assertInstanceOf(ChoiceFormField::class, $field);
        $field->tick();
    }

    /**
     * @return list<string>
     */
    private static function choices(Crawler $list): array
    {
        return $list->filter('input[name="times[]"]')->each(static fn (Crawler $box): string => (string) $box->attr('value'));
    }

    /**
     * @return list<int> in the order of the page
     */
    private static function weeks(Crawler $page, string $list): array
    {
        return $page->filter($list . ' [data-own-official-time]')->each(
            static fn (Crawler $row): int => (int) substr((string) $row->attr('data-own-official-time'), -2),
        );
    }

    /**
     * @return array<int, array{seconds_to_solve: null|int, pieces_placed: null|int, competition_round_id: string, first_attempt: bool, solved_day: string, round_day: string}> by week
     */
    private function saved(): array
    {
        /** @var list<array{puzzle_id: string, seconds_to_solve: null|int, pieces_placed: null|int, competition_round_id: string, first_attempt: bool, solved_day: string, round_day: string}> $rows */
        $rows = $this->database()->fetchAllAssociative(
            "SELECT pst.puzzle_id, pst.seconds_to_solve, pst.pieces_placed, pst.competition_round_id, pst.first_attempt, pst.finished_at::date::text AS solved_day, (cr.starts_at AT TIME ZONE 'UTC' AT TIME ZONE cr.timezone)::date::text AS round_day
             FROM puzzle_solving_time pst INNER JOIN competition_round cr ON cr.id = pst.competition_round_id
             WHERE pst.player_id = :player AND pst.created_via = 'official_entry' ORDER BY pst.puzzle_id",
            ['player' => self::ANNA],
        );
        $saved = [];

        foreach ($rows as $row) {
            $week = (int) substr($row['puzzle_id'], -2);
            unset($row['puzzle_id']);
            $saved[$week] = $row;
        }

        return $saved;
    }

    private function bellsAbout(string $column, string $value): int
    {
        $count = $this->database()->fetchOne("SELECT COUNT(*) FROM notification WHERE player_id = :follower AND target_solving_time_id IN (SELECT id FROM puzzle_solving_time WHERE {$column} = :value)", ['follower' => PlayerFixture::PLAYER_REGULAR, 'value' => $value]);
        self::assertIsInt($count);

        return $count;
    }

    private function resultsWith(string $column, string $id): int
    {
        $count = $this->database()->fetchOne("SELECT COUNT(*) FROM puzzle_solving_time WHERE {$column} = :id", ['id' => $id]);
        self::assertIsInt($count);

        return $count;
    }

    /**
     * A published round with a puzzle of its own and Anna's result in it
     */
    private function week(int $week, null|int $seconds, null|int $placed = null, null|int $puzzle = null): void
    {
        if ($puzzle === null) {
            $this->database()->executeStatement('INSERT INTO puzzle (id, pieces_count, name, approved, is_available) VALUES (:id, 500, :name, true, false)', ['id' => self::puzzle($week), 'name' => 'Week puzzle ' . $week]);
        }

        $this->database()->executeStatement(
            "INSERT INTO competition_round (id, name, slug, starts_at, competition_id, category, minutes_limit, timezone, results_published_at, puzzle_format)
             SELECT :id, :name, :slug, date_from + :week * INTERVAL '1 hour', id, 'solo', 90, 'Europe/Prague', " . TestClock::SQL_NOW . ", 'total' FROM competition WHERE id = :event",
            ['id' => self::round($week), 'name' => 'Week ' . $week, 'slug' => 'week-' . $week, 'week' => $week, 'event' => F::COMPETITION_RESULTS_CUP],
        );
        $this->database()->executeStatement(
            "INSERT INTO competition_round_puzzle (id, position, round_id, puzzle_id, hide_until_round_starts, hides_everywhere, reveal_mode) VALUES (:id, 1, :round, :puzzle, false, false, 'automatic')",
            ['id' => sprintf('0190bbb0-0000-7000-8000-%012d', $week), 'round' => self::round($week), 'puzzle' => self::puzzle($puzzle ?? $week)],
        );
        $this->entryOf($week, F::PARTICIPANT_ANNA, $seconds, $placed);
    }

    private function entryOf(int $week, string $participant, null|int $seconds, null|int $placed = null): void
    {
        $this->database()->executeStatement(
            'INSERT INTO competition_participant_round (id, participant_id, round_id, result_seconds, result_pieces_placed, result_entered_at) VALUES (:id, :participant, :round, :seconds, :placed, ' . TestClock::SQL_NOW . ')',
            ['id' => self::entry($week, $participant === F::PARTICIPANT_ANNA ? 0 : 1), 'participant' => $participant, 'round' => self::round($week), 'seconds' => $seconds, 'placed' => $placed],
        );
    }

    private static function puzzle(int $week): string
    {
        return sprintf('0190ddd0-0000-7000-8000-%012d', $week);
    }

    private static function round(int $week): string
    {
        return sprintf('0190aaa0-0000-7000-8000-%012d', $week);
    }

    private static function entry(int $week, int $person = 0): string
    {
        return sprintf('0190ccc0-0000-7000-8000-%06d%06d', $person, $week);
    }

    /**
     * @param list<string> $groupPlayers
     */
    private function typeATime(string $puzzleId, string $time, string $when = '+0 days', string $userId = 'auth0|admin003', array $groupPlayers = []): void
    {
        self::getContainer()->get(MessageBusInterface::class)->dispatch(new AddPuzzleSolvingTime(
            timeId: Uuid::uuid7(),
            userId: $userId,
            puzzleId: $puzzleId,
            competitionId: null,
            time: $time,
            comment: null,
            finishedPuzzlesPhoto: null,
            groupPlayers: $groupPlayers,
            finishedAt: TestClock::now()->modify($when),
            firstAttempt: false,
            unboxed: false,
        ));
    }

    private function database(): Connection
    {
        return self::getContainer()->get(Connection::class);
    }
}
