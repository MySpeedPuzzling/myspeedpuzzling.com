<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller\Leagues;

use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use SpeedPuzzling\Web\Tests\DataFixtures\CompetitionRoundFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleFixture;
use SpeedPuzzling\Web\Tests\Services\Leagues\PuzzlePlan\PuzzlePlanSeason;
use SpeedPuzzling\Web\Tests\TestingLogin;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;

/**
 * "Copy these puzzles to other nights" (docs/features/leagues/puzzle-plan.md "One night's puzzles on others"): the button
 * on the night's Puzzles page, what the list says and ticks, and what is said afterwards. The rule and what goes along:
 * CopyRoundPuzzlesToNightsHandlerTest.
 */
final class CopyRoundPuzzlesControllerTest extends WebTestCase
{
    private KernelBrowser $browser;
    private Connection $database;
    private PuzzlePlanSeason $season;
    private string $from;

    protected function setUp(): void
    {
        $this->browser = self::createClient();
        $this->database = self::getContainer()->get(Connection::class);
        $this->season = PuzzlePlanSeason::create(
            self::getContainer()->get('doctrine.orm.entity_manager'),
            PlayerFixture::PLAYER_WITH_STRIPE,
            new DateTimeImmutable('2026-10-20 00:00:00'),
            2,
            [
                'Monday' => ['teams' => [], 'puzzles' => [PuzzleFixture::PUZZLE_500_01, PuzzleFixture::PUZZLE_500_02]],
                'Tuesday' => ['teams' => [], 'day' => 1, 'puzzles' => [PuzzleFixture::PUZZLE_500_03, PuzzleFixture::PUZZLE_500_04, PuzzleFixture::PUZZLE_500_05]],
                'Wednesday' => ['teams' => [], 'day' => 2, 'puzzles' => []],
            ],
            [],
            onEveryNight: false,
        );
        $this->from = $this->season->rounds['Monday'][1];
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_WITH_STRIPE);
    }

    public function testTheButtonLeadsToTheListAndTheTickedNightsGetThePuzzles(): void
    {
        $page = $this->browser->request('GET', '/en/manage-round-puzzles/' . $this->from);
        $list = $this->browser->click($page->filter('a[data-copy-puzzles]')->link());
        self::assertResponseIsSuccessful();

        $replaced = $this->season->rounds['Tuesday'][1];
        $empty = $this->season->rounds['Wednesday'][1];

        // Only the empty night of the same week is ticked at first
        self::assertCount(5, $list->filter('[data-copy-night]'));
        self::assertSame([$empty], $list->filter('input[name="nights[]"][checked]')->extract(['value']));
        self::assertSame('Copy to 1 night', $list->filter('[data-copy-puzzles-form] button[type="submit"]')->text());
        self::assertStringContainsString('2 puzzles Pick 1 of 2', $list->filter('[data-copy-puzzles-what]')->text());
        self::assertStringContainsString('Lantern Street Puzzle League', $list->filter('[data-copy-puzzles-form] .mng-section-help')->text());
        $row = $list->filter('[data-copy-night="' . $replaced . '"]')->text();
        self::assertStringContainsString('Tue, 20 Oct · Tuesday', $row);
        self::assertStringContainsString("Week\u{A0}1", $row);
        self::assertStringContainsString('Has 3 puzzles. They would be replaced.', $row);
        self::assertStringContainsString('No puzzles yet', $list->filter('[data-copy-night="' . $empty . '"]')->text());
        self::assertCount(1, $list->filter('[data-checked-count-target="all"]'), 'There are empty nights in the other week');
        self::assertCount(1, $list->filter('[data-copy-puzzles-replaced][hidden]'));
        self::assertCount(0, $list->filter('[data-copy-puzzles-unboxed]'));

        $this->assertTheScriptCounts($list);

        $this->submit($list, [$replaced, $empty]);
        self::assertResponseRedirects('/en/manage-round-puzzles/' . $this->from, 303);
        self::assertStringContainsString('Copied to 2 nights.', $this->browser->followRedirect()->text());
        self::assertSame([2, 2, 0], [$this->puzzlesOn($replaced), $this->puzzlesOn($empty), $this->puzzlesOn($this->season->rounds['Monday'][2])]);

        // Both have them now: counted, not listed; nothing left in this week, so nothing is ticked
        $list = $this->browser->request('GET', '/en/manage-round-puzzles/' . $this->from . '/copy');
        self::assertSame('2 more nights have exactly these puzzles already.', $list->filter('[data-copy-puzzles-already]')->text());
        self::assertCount(3, $list->filter('[data-copy-night]'));
        self::assertCount(0, $list->filter('input[name="nights[]"][checked]'));
        self::assertSame('Tick a night first', $list->filter('[data-copy-puzzles-form] button[type="submit"]')->text());

        $this->submit($list, []);
        self::assertResponseStatusCodeSame(422);
        self::assertStringContainsString('Tick a night first', $this->browser->getCrawler()->filter('[data-copy-puzzles-error]')->text());
    }

    public function testARefusalSaysWhyAndKeepsTheTicksThatStillHold(): void
    {
        $changed = $this->season->rounds['Wednesday'][1];
        $kept = $this->season->rounds['Monday'][2];
        $gone = $this->season->rounds['Wednesday'][2];
        $list = $this->browser->request('GET', '/en/manage-round-puzzles/' . $this->from . '/copy');
        $this->database->executeStatement('INSERT INTO competition_round_puzzle (id, round_id, puzzle_id) VALUES (gen_uuid_v7(), :round, :puzzle)', ['round' => $changed, 'puzzle' => PuzzleFixture::PUZZLE_300]);

        $this->submit($list, [$changed, $kept]);
        self::assertResponseStatusCodeSame(422);
        $list = $this->browser->getCrawler();
        // The page lands on it (organizer_landing_controller.js)
        self::assertStringContainsString('Nothing was copied Something changed in the meantime', $list->filter('[data-copy-puzzles-error][data-organizer-refused]')->text());
        self::assertSame([$kept], $list->filter('input[name="nights[]"][checked]')->extract(['value']));
        self::assertStringContainsString('Has 1 puzzle. It would be replaced.', $list->filter('[data-copy-night="' . $changed . '"]')->text());

        // A night that is off the list by now
        $this->database->executeStatement("UPDATE competition_round SET stopwatch_status = 'scheduled', stopwatch_started_at = starts_at WHERE id = :round", ['round' => $gone]);
        $this->submit($list, [$kept, $gone]);
        self::assertResponseStatusCodeSame(422);
        self::assertCount(0, $this->browser->getCrawler()->filter('[data-copy-night="' . $gone . '"]'));
        self::assertSame(0, $this->puzzlesOn($kept));

        // A puzzle of a ticked night is still secret: said with the night, in the words of the list
        $this->makeSecret($this->season->rounds['Tuesday'][1], PuzzleFixture::PUZZLE_500_03);
        $this->submit($this->browser->request('GET', '/en/manage-round-puzzles/' . $this->from . '/copy'), [$kept, $this->season->rounds['Tuesday'][1]]);
        self::assertResponseStatusCodeSame(422);
        self::assertStringContainsString('is still secret on Tue, 20 Oct · Tuesday and would be replaced.', $this->browser->getCrawler()->filter('[data-copy-puzzles-error]')->text());

        // One of this night: no list at all
        $this->makeSecret($this->from, PuzzleFixture::PUZZLE_500_01);
        $page = $this->browser->request('GET', '/en/manage-round-puzzles/' . $this->from . '/copy');
        self::assertStringContainsString('is still secret on this night. Reveal it first, then copy the puzzles.', $page->filter('[data-copy-puzzles-secret]')->text());
        self::assertCount(0, $page->filter('[data-copy-puzzles-form]'));
        $this->database->executeStatement('UPDATE competition_round_puzzle SET hide_until_round_starts = false WHERE round_id = :round', ['round' => $this->from]);

        // Hidden on the whole site, as its line on the Puzzles page says: known on opening, without whose secret it is
        $this->database->executeStatement("UPDATE puzzle SET hide_image_until = '2026-12-31 00:00:00' WHERE id = :puzzle", ['puzzle' => PuzzleFixture::PUZZLE_500_01]);
        $page = $this->browser->request('GET', '/en/manage-round-puzzles/' . $this->from . '/copy');
        self::assertStringContainsString("They can't be copied yet One of the puzzles is still secret. Try again after its reveal.", $page->filter('[data-copy-puzzles-secret]')->text());
        self::assertCount(0, $page->filter('[data-copy-puzzles-form]'));
    }

    public function testNoButtonWhereNothingCanBeCopied(): void
    {
        // Without puzzles of its own
        self::assertCount(0, $this->browser->request('GET', '/en/manage-round-puzzles/' . $this->season->rounds['Wednesday'][1])->filter('a[data-copy-puzzles]'));

        // Every other night is over - its page says so to whoever comes by an old link
        $this->database->executeStatement("UPDATE competition_round SET starts_at = starts_at - INTERVAL '60 days', unboxed = id = :from WHERE competition_id IN (SELECT competition_id FROM competition_round WHERE id IN (:from, :tuesday, :wednesday)) AND id <> :from", [
            'from' => $this->from,
            'tuesday' => $this->season->rounds['Tuesday'][1],
            'wednesday' => $this->season->rounds['Wednesday'][1],
        ]);
        self::assertCount(0, $this->browser->request('GET', '/en/manage-round-puzzles/' . $this->from)->filter('a[data-copy-puzzles]'));
        self::assertCount(1, $this->browser->request('GET', '/en/manage-round-puzzles/' . $this->from . '/copy')->filter('[data-copy-puzzles-none]'));

        // An unboxed night says that its pictures come out on the others
        $this->database->executeStatement("UPDATE competition_round SET starts_at = starts_at + INTERVAL '60 days' WHERE id = :round", ['round' => $this->season->rounds['Tuesday'][1]]);
        $this->database->executeStatement('UPDATE competition_round SET unboxed = true WHERE id = :round', ['round' => $this->from]);
        $page = $this->browser->request('GET', '/en/manage-round-puzzles/' . $this->from . '/copy');
        self::assertCount(1, $page->filter('[data-copy-puzzles-unboxed]'));
        self::assertCount(0, $page->filter('[data-checked-count-target="all"]'), 'No empty night');

        // Not theirs
        $this->browser->request('GET', '/en/manage-round-puzzles/' . CompetitionRoundFixture::ROUND_WJPC_QUALIFICATION . '/copy');
        self::assertResponseStatusCodeSame(403);
    }

    /**
     * assets/controllers/checked_count_controller.js on the page as it was rendered: "Tick all empty nights" leaves the
     * night with puzzles alone, the line about it counts only such nights
     */
    private function assertTheScriptCounts(Crawler $list): void
    {
        $node = new ExecutableFinder()->find('node');
        self::assertIsString($node, 'node is required to execute the script - it is part of the base image');

        $process = new Process([$node, __DIR__ . '/../../copy-puzzles-harness.mjs']);
        $process->setInput($list->outerHtml());
        $process->mustRun();

        $note = '1 night has puzzles already. They will be replaced, and this can\'t be undone in one step.';
        self::assertSame([
            'opened' => ['ticked' => 1, 'button' => 'Copy to 1 night', 'disabled' => false, 'all' => 'Tick all empty nights', 'note' => null],
            'all' => ['ticked' => 4, 'button' => 'Copy to 4 nights', 'disabled' => false, 'all' => 'Untick all', 'note' => null],
            'replacing' => ['ticked' => 5, 'button' => 'Copy to 5 nights', 'disabled' => false, 'all' => 'Untick all', 'note' => $note],
            'none_empty' => ['ticked' => 1, 'button' => 'Copy to 1 night', 'disabled' => false, 'all' => 'Tick all empty nights', 'note' => $note],
            'nothing' => ['ticked' => 0, 'button' => 'Tick a night first', 'disabled' => true, 'all' => 'Tick all empty nights', 'note' => null],
        ], json_decode($process->getOutput(), true, flags: JSON_THROW_ON_ERROR));
    }

    /**
     * @param list<string> $roundIds
     */
    private function submit(Crawler $list, array $roundIds): void
    {
        $form = $list->filter('[data-copy-puzzles-form]')->form();
        $values = $form->getPhpValues();
        $values['nights'] = $roundIds;
        $this->browser->request('POST', $form->getUri(), $values);
    }

    private function puzzlesOn(string $roundId): int
    {
        $count = $this->database->fetchOne('SELECT COUNT(*) FROM competition_round_puzzle WHERE round_id = :round', ['round' => $roundId]);
        self::assertIsInt($count);

        return $count;
    }

    private function makeSecret(string $roundId, string $puzzleId): void
    {
        $this->database->executeStatement("UPDATE competition_round_puzzle SET hide_until_round_starts = true, hide_mode = 'entirely' WHERE round_id = :round AND puzzle_id = :puzzle", ['round' => $roundId, 'puzzle' => $puzzleId]);
    }
}
