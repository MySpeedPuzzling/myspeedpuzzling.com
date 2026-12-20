<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\CompetitionToolkit;

use Doctrine\DBAL\Connection;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Message\RecordRoundResults;
use SpeedPuzzling\Web\Query\GetRoundResultEntries;
use SpeedPuzzling\Web\Results\RecordedRoundResults;
use SpeedPuzzling\Web\Results\RoundResultChangeOutcome;
use SpeedPuzzling\Web\Services\Export\RoundResultsExporter;
use SpeedPuzzling\Web\Services\RoundResultChangesParser;
use SpeedPuzzling\Web\Tests\DataFixtures\OfficialResultsFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Value\ExportFormat;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\HandledStamp;

/**
 * Who played a pair's/team's result (official-results.md "Who played"): the `line_up` field of RecordRoundResults -
 * null = everyone played (the default), `one_missing`, `substitute`. Its own field next to the result, so a device that
 * does not know it never touches it. In the Pairs round, Puzzle Sharks finished in 5400 s, Corner Pieces did not finish
 * (1700 pieces placed), the unnamed pair has no result.
 */
final class WhoPlayedTest extends KernelTestCase
{
    private MessageBusInterface $messageBus;
    private Connection $database;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->messageBus = self::getContainer()->get(MessageBusInterface::class);
        $this->database = self::getContainer()->get(Connection::class);
    }

    public function testAResultAndWhoPlayedAreRecordedInOneSetAndShownOnTheEntry(): void
    {
        $recorded = $this->record([
            self::change(self::unnamed(), 'result', null, ['seconds' => 5025]),
            self::change(self::unnamed(), 'line_up', null, 'substitute'),
            // Not finished in time is played too
            self::change(self::corners(), 'line_up', null, 'one_missing'),
        ]);

        self::assertSame(['applied', 'applied', 'applied'], self::statuses($recorded));
        self::assertSame('substitute', $this->column(OfficialResultsFixture::TEAM_UNNAMED));
        self::assertSame('one_missing', $this->column(OfficialResultsFixture::TEAM_CORNERS));
        self::assertSame('substitute', $recorded->outcomes[1]->jsonSerialize()['current']);

        // The entry JSON carries the mark; an entry without one keeps its shape
        $entries = $this->entries();
        self::assertSame('substitute', $entries[self::unnamed()]['lineUp']);
        self::assertSame('one_missing', $entries[self::corners()]['lineUp']);
        self::assertArrayNotHasKey('lineUp', $entries[self::sharks()]);

        // The export's last column "Who played", in the pair's words on a pair round
        $entryList = self::getContainer()->get(GetRoundResultEntries::class)->forRound(OfficialResultsFixture::ROUND_PAIRS);
        $csv = self::getContainer()->get(RoundResultsExporter::class)->export($entryList, null, 'UTC', ExportFormat::Csv, pairs: true)->content;
        self::assertStringContainsString('Who played', $csv);
        self::assertStringContainsString('With a substitute', $csv);
        self::assertStringContainsString('One was missing', $csv);
    }

    public function testATimeCorrectedByADeviceThatDoesNotKnowTheFieldKeepsTheMark(): void
    {
        $this->record([self::change(self::sharks(), 'line_up', null, 'one_missing')]);

        $recorded = $this->record([self::change(self::sharks(), 'result', ['seconds' => 5400], ['seconds' => 5300])]);

        self::assertSame(['applied'], self::statuses($recorded));
        self::assertSame('one_missing', $this->column(OfficialResultsFixture::TEAM_SHARKS));

        // Not finished in time is still played: the mark stays
        $this->record([self::change(self::sharks(), 'result', ['seconds' => 5300], ['piecesPlaced' => 1900])]);
        self::assertSame('one_missing', $this->column(OfficialResultsFixture::TEAM_SHARKS));
    }

    public function testDidNotStartOrAClearedResultDropsTheMark(): void
    {
        $this->record([self::change(self::sharks(), 'line_up', null, 'substitute')]);

        $recorded = $this->record([self::change(self::sharks(), 'result', ['seconds' => 5400], ['didNotStart' => true])]);
        self::assertSame(['applied'], self::statuses($recorded));
        self::assertNull($this->column(OfficialResultsFixture::TEAM_SHARKS));

        $this->record([
            self::change(self::corners(), 'line_up', null, 'one_missing'),
            self::change(self::corners(), 'result', ['piecesPlaced' => 1700], null),
        ]);
        self::assertNull($this->column(OfficialResultsFixture::TEAM_CORNERS));
        self::assertArrayNotHasKey('lineUp', $this->entries()[self::corners()]);
    }

    public function testTheMarkIsRefusedWithoutAPlayedResultOnAPersonAndForAnUnknownValue(): void
    {
        $recorded = $this->record([
            // The unnamed pair has no result
            self::change(self::unnamed(), 'line_up', null, 'one_missing'),
            self::change(self::sharks(), 'line_up', null, 'two_missing'),
            self::change(self::sharks(), 'line_up', null, 'substitute'),
        ]);

        self::assertSame(['rejected', 'rejected', 'applied'], self::statuses($recorded));
        self::assertSame(
            ['line_up_no_result', 'invalid_change', null],
            array_map(static fn (RoundResultChangeOutcome $outcome): null|string => $outcome->reason, $recorded->outcomes),
        );
        self::assertNull($this->column(OfficialResultsFixture::TEAM_UNNAMED));

        // A person of a solo round: who played is a pair's/team's fact
        $solo = $this->record([self::change('participant_round:' . OfficialResultsFixture::ENTRY_A_ANNA, 'line_up', null, 'substitute')], OfficialResultsFixture::ROUND_GROUP_A);
        self::assertSame(['rejected'], self::statuses($solo));
        self::assertSame('line_up_not_team', $solo->outcomes[0]->reason);
    }

    public function testTheMarkIsCheckedThreeWayAndClearedWithNull(): void
    {
        $this->record([self::change(self::sharks(), 'line_up', null, 'one_missing')]);

        $stale = $this->record([self::change(self::sharks(), 'line_up', null, 'substitute')]);
        self::assertSame(['conflict'], self::statuses($stale));
        self::assertSame('one_missing', $stale->outcomes[0]->jsonSerialize()['current']);

        $cleared = $this->record([self::change(self::sharks(), 'line_up', 'one_missing', null)]);
        self::assertSame(['applied'], self::statuses($cleared));
        self::assertNull($this->column(OfficialResultsFixture::TEAM_SHARKS));
    }

    public function testAResultAndItsMarkApplyTogetherOrNotAtAll(): void
    {
        $recorded = $this->record([
            // Puzzle Sharks have 5400, not none - a conflict
            self::change(self::sharks(), 'result', null, ['seconds' => 5000]),
            self::change(self::sharks(), 'line_up', null, 'substitute'),
        ]);

        self::assertSame(['conflict', 'rejected'], self::statuses($recorded));
        self::assertSame('group_refused', $recorded->outcomes[1]->reason);
        self::assertNull($this->column(OfficialResultsFixture::TEAM_SHARKS));
    }

    public function testARefereeRecordsWhoPlayed(): void
    {
        $recorded = $this->record([self::change(self::sharks(), 'line_up', null, 'one_missing')], resultsOnly: true);

        self::assertSame(['applied'], self::statuses($recorded));
        self::assertSame('one_missing', $this->column(OfficialResultsFixture::TEAM_SHARKS));
    }

    /**
     * @param list<array<string, mixed>> $changes wire format
     */
    private function record(array $changes, string $roundId = OfficialResultsFixture::ROUND_PAIRS, bool $resultsOnly = false): RecordedRoundResults
    {
        $envelope = $this->messageBus->dispatch(new RecordRoundResults(
            competitionId: OfficialResultsFixture::COMPETITION_RESULTS_CUP,
            roundId: $roundId,
            actingPlayerId: PlayerFixture::PLAYER_WITH_STRIPE,
            changes: RoundResultChangesParser::parse($changes),
            resultsOnly: $resultsOnly,
        ));

        $recorded = $envelope->last(HandledStamp::class)?->getResult();
        assert($recorded instanceof RecordedRoundResults);

        return $recorded;
    }

    /**
     * @return array<string, array<string, mixed>> ref => the entry JSON
     */
    private function entries(): array
    {
        $entries = [];
        foreach (self::getContainer()->get(GetRoundResultEntries::class)->forRound(OfficialResultsFixture::ROUND_PAIRS) as $entry) {
            $entries[$entry->ref->toString()] = $entry->jsonSerialize();
        }

        return $entries;
    }

    private function column(string $teamId): null|string
    {
        /** @var null|string $value */
        $value = $this->database->fetchOne('SELECT result_line_up FROM competition_team WHERE id = :id', ['id' => $teamId]);

        return $value;
    }

    /**
     * @return array<string, mixed>
     */
    private static function change(string $entry, string $field, mixed $from, mixed $to): array
    {
        return ['clientChangeId' => Uuid::uuid7()->toString(), 'entry' => $entry, 'field' => $field, 'from' => $from, 'to' => $to];
    }

    /**
     * @return list<string>
     */
    private static function statuses(RecordedRoundResults $recorded): array
    {
        return array_map(static fn (RoundResultChangeOutcome $outcome): string => $outcome->status->value, $recorded->outcomes);
    }

    private static function sharks(): string
    {
        return 'team:' . OfficialResultsFixture::TEAM_SHARKS;
    }

    private static function corners(): string
    {
        return 'team:' . OfficialResultsFixture::TEAM_CORNERS;
    }

    private static function unnamed(): string
    {
        return 'team:' . OfficialResultsFixture::TEAM_UNNAMED;
    }
}
