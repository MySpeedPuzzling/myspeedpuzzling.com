<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\OnlineAdvance;

use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\CompetitionParticipantRound;
use SpeedPuzzling\Web\Entity\CompetitionTeam;
use SpeedPuzzling\Web\Message\PublishRoundResults;
use SpeedPuzzling\Web\Message\ReleaseAdvanceRuns;
use SpeedPuzzling\Web\Message\SaveOnlineGiveaway;
use SpeedPuzzling\Web\Query\GetOnlineGiveawayPool;
use SpeedPuzzling\Web\Query\GetRoundResultEntries;
use SpeedPuzzling\Web\Services\Export\RoundResultsExporter;
use SpeedPuzzling\Web\Services\OnlineRounds\OnlineBoard;
use SpeedPuzzling\Web\Tests\DataFixtures\OnlineRoundsFixture;
use SpeedPuzzling\Web\Tests\OnlineGiveaways\OnlineGiveawaysScene;
use SpeedPuzzling\Web\Tests\OnlineTimelapse\OnlineTimelapseScene;
use SpeedPuzzling\Web\Tests\OverridesFeatureFlagEnv;
use SpeedPuzzling\Web\Tests\TestClock;
use SpeedPuzzling\Web\Tests\TestingLogin;
use SpeedPuzzling\Web\Value\ExportFormat;
use SpeedPuzzling\Web\Value\RoundEntryResult;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\ReceivedStamp;

/**
 * "Solved offline" (venue-parts.md §7 "Solved offline"): the mark comes with the release of a recorded solve and nowhere
 * else, stays with a corrected result, goes with a cleared one - and whoever reads the official result reads it too.
 */
final class SolvedOfflineMarkTest extends WebTestCase
{
    use BuildsAdvanceRunScene;
    use OverridesFeatureFlagEnv;

    private const string RESULTS = '/en/events/online-test-cup/results/online-round';
    private const string TEAM = '018d0050-0000-7000-8000-000000000902';
    private const string LABEL = 'Solved offline';

    private KernelBrowser $browser;
    private AdvanceRunScene $scene;
    private Connection $database;

    protected function setUp(): void
    {
        foreach (OnlineTimelapseScene::env() as $name => $value) {
            $this->overrideFeatureFlagEnvValue($name, $value);
        }

        $this->browser = self::createClient();
        $this->scene = $this->scene();
        $this->database = self::getContainer()->get(Connection::class);
        $this->scene->allow();
    }

    protected function tearDown(): void
    {
        parent::tearDown();
        $this->restoreFeatureFlagEnv();
    }

    /**
     * One round: Arthur recorded it, Olivia solved it live
     */
    public function testAReleasedResultIsMarkedWhereverTheOfficialResultIsRead(): void
    {
        $this->database->executeStatement('UPDATE competition SET is_draft = false WHERE id = :id', ['id' => AdvanceRunScene::COMPETITION]);
        $run = $this->scene->accept($this->scene->sent());
        $this->scene->roundRan(61);
        $this->database->executeStatement('UPDATE competition_participant_round SET result_seconds = 3000 WHERE id = :id', ['id' => OnlineRoundsFixture::ENTRY_CONNECTED]);

        // Accepted, not released: not a word of it anywhere
        self::assertSame([], $this->markedOnTheBoard());
        self::assertFalse($this->pool()[strtolower(AdvanceRunScene::PERSON)], 'the draw does not say it before either');

        $this->release();
        self::assertNotNull($run->startedAt());
        $entry = $this->entry();
        self::assertSame($run->startedAt()->getTimestamp(), $entry->resultSolvedOfflineAt?->getTimestamp(), 'the day it was solved, not the day it came in');
        self::assertSame([strtolower(AdvanceRunScene::PERSON)], $this->markedOnTheBoard());

        // The hosts' desk, its spreadsheet
        $entries = self::getContainer()->get(GetRoundResultEntries::class)->forRound(AdvanceRunScene::ROUND);
        $wire = [];

        foreach ($entries as $row) {
            $wire[(string) $row->name] = $row->jsonSerialize();
        }

        self::assertSame($run->startedAt()->format(DATE_ATOM), $wire['Arthur Anonymous']['solvedOfflineAt'] ?? null);
        self::assertArrayNotHasKey('solvedOfflineAt', $wire['Olivia Online']);
        $csv = self::getContainer()->get(RoundResultsExporter::class)->export($entries, 1000, 'UTC', ExportFormat::Csv)->content;
        $lines = explode("\n", trim($csv));
        self::assertStringContainsString(self::LABEL, $lines[0]);
        self::assertCount(1, array_filter($lines, static fn (string $line): bool => str_contains($line, 'Arthur Anonymous') && str_ends_with(trim($line, "\r\""), ',yes')));

        // The public results: the label on one row, its sentence once below the list
        $this->publish();
        $page = $this->browser->request('GET', self::RESULTS);
        self::assertResponseIsSuccessful();
        $labels = $page->filter('[data-official-offline]');
        self::assertCount(1, $labels);
        self::assertSame(self::LABEL, $labels->text());
        self::assertStringContainsString('Recorded with a camera and checked by the organiser.', $page->filter('[data-official-offline-legend]')->text());

        // Nobody solved offline any more: no label, no sentence, no column
        $this->database->executeStatement('UPDATE competition_participant_round SET result_solved_offline_at = NULL WHERE id = :id', ['id' => OnlineRoundsFixture::ENTRY_ANONYMOUS]);
        $page = $this->browser->request('GET', self::RESULTS);
        self::assertCount(0, $page->filter('[data-official-offline], [data-official-offline-legend]'));
        $csv = self::getContainer()->get(RoundResultsExporter::class)->export(self::getContainer()->get(GetRoundResultEntries::class)->forRound(AdvanceRunScene::ROUND), 1000, 'UTC', ExportFormat::Csv)->content;
        self::assertStringNotContainsString(self::LABEL, $csv);
    }

    public function testACorrectionKeepsTheMarkAndAClearedResultLosesIt(): void
    {
        $this->scene->accept($this->scene->sent());
        $this->scene->roundRan(61);
        $this->release();
        $entry = $this->entry();
        $solvedAt = $entry->resultSolvedOfflineAt;
        self::assertNotNull($solvedAt);

        $entry->recordResult(RoundEntryResult::finished(1900), null, TestClock::now());
        self::assertSame($solvedAt, $entry->resultSolvedOfflineAt);
        $entry->recordResult(RoundEntryResult::unfinished(700), null, TestClock::now());
        self::assertSame($solvedAt, $entry->resultSolvedOfflineAt);

        // The hosts' way out of a wrong mark: clear the result, type it again
        $entry->recordResult(RoundEntryResult::none(), null, TestClock::now());
        self::assertNull($entry->resultSolvedOfflineAt);
        $entry->recordResult(RoundEntryResult::finished(1900), null, TestClock::now());
        self::assertNull($entry->resultSolvedOfflineAt);
        $entry->recordResult(RoundEntryResult::didNotStart(), null, TestClock::now());
        $entry->markSolvedOffline(TestClock::now());
        self::assertNull($entry->resultSolvedOfflineAt, 'nothing was solved');
    }

    /**
     * A pair's mark stands on the team, and both members are offline people for the draw
     */
    public function testAPairIsMarkedOnItsTeam(): void
    {
        $this->database->executeStatement("UPDATE competition_round SET category = 'duo', team_size = 2 WHERE id = :round", ['round' => AdvanceRunScene::ROUND]);
        $this->database->executeStatement('INSERT INTO competition_team (id, round_id, name, online_captain_round_id) VALUES (:id, :round, :name, :captain)', ['id' => self::TEAM, 'round' => AdvanceRunScene::ROUND, 'name' => 'Two Corners', 'captain' => OnlineRoundsFixture::ENTRY_ANONYMOUS]);
        $this->database->executeStatement('UPDATE competition_participant_round SET team_id = :team WHERE id IN (:first, :second)', ['team' => self::TEAM, 'first' => OnlineRoundsFixture::ENTRY_ANONYMOUS, 'second' => OnlineRoundsFixture::ENTRY_CONNECTED]);
        self::getContainer()->get(EntityManagerInterface::class)->clear();
        $this->scene->accept($this->scene->sent());
        $this->scene->roundRan(61);
        $this->release();

        $team = self::getContainer()->get(EntityManagerInterface::class)->find(CompetitionTeam::class, self::TEAM);
        self::assertNotNull($team?->resultSolvedOfflineAt);
        self::assertNull($this->entry()->resultSolvedOfflineAt);
        self::assertSame([true, true], [$this->pool()[strtolower(AdvanceRunScene::PERSON)], $this->pool()[strtolower(OnlineRoundsFixture::PARTICIPANT_CONNECTED)]]);
    }

    /**
     * Offline in one round, there in another: they were at the event, the draw takes them
     */
    public function testWhoAlsoTookPartLiveIsNoOfflinePersonForTheDraw(): void
    {
        $this->scene->accept($this->scene->sent());
        $this->scene->roundRan(61);
        $this->release();
        self::assertTrue($this->pool()[strtolower(AdvanceRunScene::PERSON)]);

        // The giveaways' page: left out and said so, until the hosts tick them in
        TestingLogin::asPlayer($this->browser, AdvanceRunScene::HOST);
        $giveaway = Uuid::uuid7()->toString();
        $save = fn (bool $offline): mixed => self::getContainer()->get(MessageBusInterface::class)->dispatch(new SaveOnlineGiveaway($giveaway, AdvanceRunScene::COMPETITION, AdvanceRunScene::HOST, 'Spring', 'finished', false, [], [['id' => null, 'label' => 'Mug', 'pieces' => 1]], $offline));
        $save(false);
        $page = $this->browser->request('GET', OnlineGiveawaysScene::HOSTS_PAGE);
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('without 1 person who solved offline', $page->filter('body')->text());
        self::assertCount(0, $page->filter('input[name="include_offline"][checked]'));
        self::assertGreaterThan(0, $page->filter('input[name="include_offline"]')->count());
        $save(true);
        $page = $this->browser->request('GET', OnlineGiveawaysScene::HOSTS_PAGE);
        self::assertStringNotContainsString('without 1 person', $page->filter('body')->text());
        self::assertStringContainsString('Offline solvers can win too', $page->filter('body')->text());
        self::assertCount(1, $page->filter('input[name="include_offline"][checked]'));

        // Checked in alone is not taking part in a round
        $this->database->executeStatement('UPDATE competition_participant SET checked_in_at = ' . TestClock::SQL_NOW . ' WHERE id = :id', ['id' => AdvanceRunScene::PERSON]);
        self::assertTrue($this->pool()[strtolower(AdvanceRunScene::PERSON)]);

        $other = '018d0050-0000-7000-8000-000000000903';
        $this->database->executeStatement(
            "INSERT INTO competition_round (id, competition_id, name, minutes_limit, starts_at, slug, category)
             SELECT :id, competition_id, 'Second round', minutes_limit, starts_at, 'second-round', category FROM competition_round WHERE id = :round",
            ['id' => $other, 'round' => AdvanceRunScene::ROUND],
        );
        $entry = '018d0050-0000-7000-8000-000000000904';
        $onlineEntry = '018d0050-0000-7000-8000-000000000905';
        $this->database->executeStatement('INSERT INTO competition_participant_round (id, participant_id, round_id) VALUES (:id, :participant, :round)', ['id' => $entry, 'participant' => AdvanceRunScene::PERSON, 'round' => $other]);
        $this->database->executeStatement('INSERT INTO online_entry (id, entry_id, first_seen_at, review_status) VALUES (:id, :entry, ' . TestClock::SQL_NOW . ", 'pending')", ['id' => $onlineEntry, 'entry' => $entry]);
        $event = fn (string $type, int $ms): int|string => $this->database->executeStatement(
            'INSERT INTO online_entry_event (id, device_id, type, client_ms, received_at_ms, online_entry_id) VALUES (:id, :device, :type, :ms, :ms, :entry)',
            ['id' => Uuid::uuid7()->toString(), 'device' => 'd', 'type' => $type, 'ms' => $ms, 'entry' => $onlineEntry],
        );
        $startedAt = TestClock::now()->modify('-30 minutes');
        $this->database->executeStatement("UPDATE competition_round SET stopwatch_status = 'running', stopwatch_started_at = :at WHERE id = :id", ['at' => $startedAt->format('Y-m-d H:i:s'), 'id' => $other]);
        $startedAtMs = $startedAt->getTimestamp() * 1000;

        // Their link opened, ready long before the start, and then not there
        $event('consent.given', $startedAtMs - 86_400_000);
        $event('device.ready', $startedAtMs - 86_000_000);
        $event('page.visible', $startedAtMs + 60_000);
        self::assertTrue($this->pool()[strtolower(AdvanceRunScene::PERSON)]);
        $event('start.seen', $startedAtMs + 500);
        self::assertFalse($this->pool()[strtolower(AdvanceRunScene::PERSON)]);
    }

    private function release(): void
    {
        self::getContainer()->get(MessageBusInterface::class)->dispatch(new ReleaseAdvanceRuns(AdvanceRunScene::COMPETITION, AdvanceRunScene::ROUND), [new ReceivedStamp('async')]);
        self::getContainer()->get(EntityManagerInterface::class)->clear();
        self::getContainer()->get(OnlineBoard::class)->forget(AdvanceRunScene::ROUND);
    }

    private function publish(): void
    {
        self::getContainer()->get(MessageBusInterface::class)->dispatch(new PublishRoundResults(AdvanceRunScene::COMPETITION, AdvanceRunScene::ROUND));
        self::getContainer()->get(EntityManagerInterface::class)->clear();
    }

    private function entry(): CompetitionParticipantRound
    {
        $entry = self::getContainer()->get(EntityManagerInterface::class)->find(CompetitionParticipantRound::class, OnlineRoundsFixture::ENTRY_ANONYMOUS);
        self::assertNotNull($entry);

        return $entry;
    }

    /**
     * @return list<string>
     */
    private function markedOnTheBoard(): array
    {
        $rows = self::getContainer()->get(OnlineBoard::class)->fresh(AdvanceRunScene::ROUND)['rows'] ?? [];

        return array_merge(...array_map(static fn (array $row): array => ($row['solvedOffline'] ?? false) ? $row['ids'] : [], $rows));
    }

    /**
     * @return array<string, bool> participant id => did they only solve offline
     */
    private function pool(): array
    {
        $offline = [];

        foreach (self::getContainer()->get(GetOnlineGiveawayPool::class)->ofCompetition(AdvanceRunScene::COMPETITION, TestClock::now()) as $person) {
            $offline[strtolower($person->participantId)] = $person->offlineOnly;
        }

        return $offline;
    }
}
