<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Services;

use SpeedPuzzling\Web\Tests\TestClock;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\Competition;
use SpeedPuzzling\Web\Entity\CompetitionParticipant;
use SpeedPuzzling\Web\Entity\CompetitionParticipantRound;
use SpeedPuzzling\Web\Entity\CompetitionRound;
use SpeedPuzzling\Web\Entity\CompetitionTeam;
use SpeedPuzzling\Web\Results\ParticipantImportResult;
use SpeedPuzzling\Web\Services\CompetitionParticipantExporter;
use SpeedPuzzling\Web\Services\CompetitionParticipantImporter;
use SpeedPuzzling\Web\Tests\DataFixtures\CompetitionFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\CompetitionParticipantFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\CompetitionRoundFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\CompetitionSeriesFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Value\RoundCategory;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Translation\TranslatableMessage;
use Symfony\Contracts\Translation\TranslatorInterface;

final class CompetitionParticipantImporterTest extends KernelTestCase
{
    private CompetitionParticipantImporter $importer;
    private Connection $database;
    private EntityManagerInterface $entityManager;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->importer = self::getContainer()->get(CompetitionParticipantImporter::class);
        $this->database = self::getContainer()->get(Connection::class);
        $this->entityManager = self::getContainer()->get(EntityManagerInterface::class);
    }

    public function testImportCreatesNewParticipants(): void
    {
        $file = $this->createXlsx([
            ['name', 'country', 'external_id', 'msp_player_id', 'status'],
            ['Alice Newbie', 'gb', 'EXT-A', '', 'active'],
            ['Bob Newbie', 'fr', '', '', ''],
        ]);

        $result = $this->importer->import(CompetitionFixture::COMPETITION_CZECH_NATIONALS_2024, $file);
        unlink($file);

        self::assertSame(2, $result->added);
        self::assertSame(0, $result->updated);
        self::assertEmpty($result->errors);

        /** @var int $count */
        $count = $this->database->executeQuery(
            'SELECT COUNT(*) FROM competition_participant WHERE competition_id = :id AND deleted_at IS NULL',
            ['id' => CompetitionFixture::COMPETITION_CZECH_NATIONALS_2024],
        )->fetchOne();

        self::assertSame(2, $count);
    }

    public function testImportUpdatesExistingByExternalId(): void
    {
        // PARTICIPANT_CONNECTED has external_id = 'EXT-001'
        $file = $this->createXlsx([
            ['name', 'country', 'external_id'],
            ['Updated Name', 'de', 'EXT-001'],
        ]);

        $result = $this->importer->import(CompetitionFixture::COMPETITION_WJPC_2024, $file);
        unlink($file);

        self::assertSame(0, $result->added);
        self::assertSame(1, $result->updated);

        /** @var array{name: string, country: string} $row */
        $row = $this->database->executeQuery(
            'SELECT name, country FROM competition_participant WHERE id = :id',
            ['id' => CompetitionParticipantFixture::PARTICIPANT_CONNECTED],
        )->fetchAssociative();

        self::assertSame('Updated Name', $row['name']);
        self::assertSame('de', $row['country']);
    }

    public function testImportUpdatesExistingByPlayerId(): void
    {
        $file = $this->createXlsx([
            ['name', 'msp_player_id'],
            ['Official Name', PlayerFixture::PLAYER_REGULAR],
        ]);

        $result = $this->importer->import(CompetitionFixture::COMPETITION_WJPC_2024, $file);
        unlink($file);

        self::assertSame(0, $result->added);
        self::assertSame(1, $result->updated);

        /** @var array{name: string} $row */
        $row = $this->database->executeQuery(
            'SELECT name FROM competition_participant WHERE id = :id',
            ['id' => CompetitionParticipantFixture::PARTICIPANT_CONNECTED],
        )->fetchAssociative();

        self::assertSame('Official Name', $row['name']);
    }

    public function testImportRestoresSoftDeletedOnMatch(): void
    {
        // PARTICIPANT_DELETED is soft-deleted with name 'Deleted Person'
        $file = $this->createXlsx([
            ['name'],
            ['Deleted Person'],
        ]);

        $result = $this->importer->import(CompetitionFixture::COMPETITION_WJPC_2024, $file);
        unlink($file);

        self::assertSame(0, $result->added);
        self::assertSame(1, $result->updated);

        /** @var array{deleted_at: string|null} $row */
        $row = $this->database->executeQuery(
            'SELECT deleted_at FROM competition_participant WHERE id = :id',
            ['id' => CompetitionParticipantFixture::PARTICIPANT_DELETED],
        )->fetchAssociative();

        self::assertNull($row['deleted_at']);
    }

    public function testImportSetsSoftDeleteWhenStatusDeleted(): void
    {
        $file = $this->createXlsx([
            ['name', 'status'],
            ['New But Deleted', 'deleted'],
        ]);

        $result = $this->importer->import(CompetitionFixture::COMPETITION_CZECH_NATIONALS_2024, $file);
        unlink($file);

        self::assertSame(0, $result->added);
        self::assertSame(1, $result->softDeleted);

        /** @var array{deleted_at: string|null} $row */
        $row = $this->database->executeQuery(
            "SELECT deleted_at FROM competition_participant WHERE name = 'New But Deleted'",
        )->fetchAssociative();

        self::assertNotNull($row['deleted_at']);
    }

    public function testImportSkipsRowsWithoutName(): void
    {
        $file = $this->createXlsx([
            ['name', 'country'],
            ['', 'cz'],
            ['Valid Name', 'cz'],
        ]);

        $result = $this->importer->import(CompetitionFixture::COMPETITION_CZECH_NATIONALS_2024, $file);
        unlink($file);

        self::assertSame(1, $result->added);
        self::assertCount(1, $result->errors);
        self::assertStringContainsString('missing name', $this->texts($result->errors)[0]);
    }

    public function testImportWarnsOnInvalidCountryCode(): void
    {
        $file = $this->createXlsx([
            ['name', 'country'],
            ['Test Person', 'INVALID'],
        ]);

        $result = $this->importer->import(CompetitionFixture::COMPETITION_CZECH_NATIONALS_2024, $file);
        unlink($file);

        self::assertSame(1, $result->added);
        self::assertCount(1, $result->warnings);
        self::assertStringContainsString('invalid country code', $this->texts($result->warnings)[0]);
    }

    public function testImportWarnsOnNonexistentPlayerId(): void
    {
        $file = $this->createXlsx([
            ['name', 'msp_player_id'],
            ['Test Person', '00000000-0000-0000-0000-000000000099'],
        ]);

        $result = $this->importer->import(CompetitionFixture::COMPETITION_CZECH_NATIONALS_2024, $file);
        unlink($file);

        self::assertSame(1, $result->added);
        self::assertCount(1, $result->errors);
        self::assertStringContainsString('no MySpeedPuzzling player', $this->texts($result->errors)[0]);
    }

    public function testImportIsIdempotent(): void
    {
        $file1 = $this->createXlsx([
            ['name', 'country'],
            ['Idempotent Person', 'cz'],
        ]);

        $this->importer->import(CompetitionFixture::COMPETITION_CZECH_NATIONALS_2024, $file1);
        unlink($file1);

        $file2 = $this->createXlsx([
            ['name', 'country'],
            ['Idempotent Person', 'cz'],
        ]);

        $result = $this->importer->import(CompetitionFixture::COMPETITION_CZECH_NATIONALS_2024, $file2);
        unlink($file2);

        self::assertSame(0, $result->added);
        self::assertSame(0, $result->updated);
        self::assertSame(1, $result->unchanged);

        /** @var int $count */
        $count = $this->database->executeQuery(
            "SELECT COUNT(*) FROM competition_participant WHERE name = 'Idempotent Person' AND competition_id = :id",
            ['id' => CompetitionFixture::COMPETITION_CZECH_NATIONALS_2024],
        )->fetchOne();

        self::assertSame(1, $count);
    }

    public function testImportSkipsTeamAssignmentWhenTeamNameIsTooLong(): void
    {
        $file = $this->createXlsx([
            ['name', 'round_name', 'team_name'],
            ['Long Team Member', 'Team Round', str_repeat('x', CompetitionTeam::NAME_MAX_LENGTH + 1)],
        ]);

        $result = $this->importer->import(CompetitionSeriesFixture::EDITION_OFFLINE_1, $file);
        unlink($file);

        self::assertSame(1, $result->added);
        self::assertSame([sprintf('Row 2: team name is longer than %d characters, team assignment skipped.', CompetitionTeam::NAME_MAX_LENGTH)], $this->texts($result->warnings));

        /** @var false|null|string $teamId */
        $teamId = $this->database->executeQuery(
            'SELECT cpr.team_id FROM competition_participant_round cpr INNER JOIN competition_participant cp ON cp.id = cpr.participant_id WHERE cp.name = :name AND cpr.round_id = :roundId',
            ['name' => 'Long Team Member', 'roundId' => CompetitionSeriesFixture::ROUND_OFFLINE_TEAM],
        )->fetchOne();

        self::assertNull($teamId);
    }

    public function testRowsOfTheSamePersonCountAsOnePersonWithoutWarning(): void
    {
        // The documented way to list several rounds: one row per round
        $file = $this->createXlsx([
            ['name'],
            ['Same Name', ''],
            ['Same Name', ''],
        ]);

        $result = $this->importer->import(CompetitionFixture::COMPETITION_CZECH_NATIONALS_2024, $file);
        unlink($file);

        self::assertSame(1, $result->added);
        self::assertSame(0, $result->updated);
        self::assertSame([], $this->texts($result->warnings));
    }

    public function testImportAdoptsSelfJoinedRowOfListedPlayer(): void
    {
        // PARTICIPANT_SELF_JOINED 'Michael Johnson' is linked to PLAYER_WITH_FAVORITES
        $file = $this->createXlsx([
            ['name', 'country', 'msp_player_id'],
            ['Michael Johnson', 'de', PlayerFixture::PLAYER_WITH_FAVORITES],
        ]);

        $result = $this->importer->import(CompetitionFixture::COMPETITION_WJPC_2024, $file);
        unlink($file);

        self::assertSame(0, $result->added);
        self::assertSame(1, $result->updated);

        /** @var array{source: string, player_id: string} $row */
        $row = $this->database->executeQuery(
            'SELECT source, player_id FROM competition_participant WHERE id = :id',
            ['id' => CompetitionParticipantFixture::PARTICIPANT_SELF_JOINED],
        )->fetchAssociative();

        // Now on the organizer's list: leaving disconnects instead of deleting the row
        self::assertSame('imported', $row['source']);
        self::assertSame(PlayerFixture::PLAYER_WITH_FAVORITES, $row['player_id']);
    }

    public function testImportNeverRestoresSelfJoinedRowThePlayerLeft(): void
    {
        $this->database->executeStatement(
            'UPDATE competition_participant SET deleted_at = ' . TestClock::SQL_NOW . ' WHERE id = :id',
            ['id' => CompetitionParticipantFixture::PARTICIPANT_SELF_JOINED],
        );

        $file = $this->createXlsx([
            ['name'],
            ['Michael Johnson'],
        ]);

        $result = $this->importer->import(CompetitionFixture::COMPETITION_WJPC_2024, $file);
        unlink($file);

        // Nor a second record of them: the row is skipped and reported
        self::assertSame(0, $result->added);
        self::assertContains(
            'competition.participants.import.self_joined_left',
            array_map(static fn (TranslatableMessage $message): string => $message->getMessage(), $result->warnings),
        );

        /** @var array{deleted_at: null|string} $row */
        $row = $this->database->executeQuery(
            'SELECT deleted_at FROM competition_participant WHERE id = :id',
            ['id' => CompetitionParticipantFixture::PARTICIPANT_SELF_JOINED],
        )->fetchAssociative();

        self::assertNotNull($row['deleted_at']);
    }

    public function testTemplateFilledInAndImportedAssignsAllListedRounds(): void
    {
        // Exactly what an organiser does: download the template, fill it in, upload it
        $template = tempnam(sys_get_temp_dir(), 'test_template_');
        assert(is_string($template));
        file_put_contents($template, self::getContainer()->get(CompetitionParticipantExporter::class)->downloadTemplate());

        $spreadsheet = IOFactory::load($template);
        $sheet = $spreadsheet->getActiveSheet();
        /** @var array<int, null|string> $headers */
        $headers = $sheet->toArray()[0];
        $column = array_flip(array_map(static fn (null|string $header): string => (string) $header, $headers));
        $sheet->setCellValue([$column['name'] + 1, 2], 'Template Puzzler');
        $sheet->setCellValue([$column['country'] + 1, 2], 'us');
        $sheet->setCellValue([$column['round_names'] + 1, 2], 'Qualification Round, final round');
        (new Xlsx($spreadsheet))->save($template);

        $result = $this->importer->import(CompetitionFixture::COMPETITION_WJPC_2024, $template);
        unlink($template);

        self::assertSame(1, $result->added);
        self::assertSame([], $this->texts($result->warnings));
        self::assertSame(
            [CompetitionRoundFixture::ROUND_WJPC_QUALIFICATION, CompetitionRoundFixture::ROUND_WJPC_FINAL],
            $this->roundsOf(CompetitionFixture::COMPETITION_WJPC_2024, 'Template Puzzler'),
        );
    }

    public function testExportedFileImportedBackKeepsEveryRound(): void
    {
        $before = $this->allRoundAssignments(CompetitionFixture::COMPETITION_WJPC_2024);
        self::assertNotSame([], $before);

        $export = tempnam(sys_get_temp_dir(), 'test_export_');
        assert(is_string($export));
        file_put_contents($export, self::getContainer()->get(CompetitionParticipantExporter::class)->export(CompetitionFixture::COMPETITION_WJPC_2024));

        $result = $this->importer->import(CompetitionFixture::COMPETITION_WJPC_2024, $export);
        unlink($export);

        self::assertSame(0, $result->added);
        self::assertSame([], $result->errors);
        foreach ($this->texts($result->warnings) as $warning) {
            self::assertStringNotContainsString('does not exist', $warning);
            self::assertStringNotContainsString('Unknown column', $warning);
        }
        self::assertSame($before, $this->allRoundAssignments(CompetitionFixture::COMPETITION_WJPC_2024));
    }

    public function testRoundsFromSeveralRowsOfTheSamePersonAddUp(): void
    {
        $file = $this->createXlsx([
            ['name', 'round_name'],
            ['Multi Round Puzzler', 'Qualification Round'],
            ['Multi Round Puzzler', 'Final Round'],
        ]);

        $result = $this->importer->import(CompetitionFixture::COMPETITION_WJPC_2024, $file);
        unlink($file);

        self::assertSame(1, $result->added);
        self::assertSame(0, $result->updated);
        self::assertSame([], $this->texts($result->warnings));
        self::assertSame(
            [CompetitionRoundFixture::ROUND_WJPC_QUALIFICATION, CompetitionRoundFixture::ROUND_WJPC_FINAL],
            $this->roundsOf(CompetitionFixture::COMPETITION_WJPC_2024, 'Multi Round Puzzler'),
        );
    }

    public function testImportNeverRemovesARoundTheParticipantAlreadyHas(): void
    {
        // PARTICIPANT_CONNECTED 'John Regular' (EXT-001) is in both WJPC rounds
        $file = $this->createXlsx([
            ['name', 'external_id', 'round_names'],
            ['John Regular', 'EXT-001', 'Final Round'],
        ]);

        $this->importer->import(CompetitionFixture::COMPETITION_WJPC_2024, $file);
        unlink($file);

        self::assertSame(
            [CompetitionRoundFixture::ROUND_WJPC_QUALIFICATION, CompetitionRoundFixture::ROUND_WJPC_FINAL],
            $this->roundsOf(CompetitionFixture::COMPETITION_WJPC_2024, 'John Regular'),
        );
    }

    public function testUnknownRoundsAndColumnsAreReported(): void
    {
        $file = $this->createXlsx([
            ['name', 'round_names', 'shirt_size'],
            ['Known And Unknown', 'Qualification Round, Semifinal', 'M'],
            ['Only Unknown', 'semifinal', 'L'],
        ]);

        $result = $this->importer->import(CompetitionFixture::COMPETITION_WJPC_2024, $file);
        unlink($file);

        self::assertSame(2, $result->added);
        self::assertContains(
            'Unknown column(s) ignored: "shirt_size". Columns the import reads: ' . implode(', ', CompetitionParticipantImporter::KNOWN_COLUMNS) . ', team_name: <round>.',
            $this->texts($result->warnings),
        );
        // The console cannot ask which round a name means (the preview does): one warning per name, case aside
        self::assertContains(
            'Round "Semifinal" does not exist in this event (rows 2, 3), not assigned. Rounds of this event: "Qualification Round", "Final Round".',
            $this->texts($result->warnings),
        );
        self::assertSame(
            [CompetitionRoundFixture::ROUND_WJPC_QUALIFICATION],
            $this->roundsOf(CompetitionFixture::COMPETITION_WJPC_2024, 'Known And Unknown'),
        );
        self::assertSame([], $this->roundsOf(CompetitionFixture::COMPETITION_WJPC_2024, 'Only Unknown'));
    }

    public function testARoundNameThatCanMeanOneRoundOnlyIsTakenAndSaid(): void
    {
        $file = $this->createXlsx([
            ['name', 'round_names'],
            ['Numbered Round', 'Final Round 1'],
        ]);

        $result = $this->importer->import(CompetitionFixture::COMPETITION_WJPC_2024, $file);
        unlink($file);

        self::assertSame(1, $result->added);
        self::assertContains(
            'Round "Final Round 1" is not a round of this event - imported into "Final Round", the one round it can mean.',
            $this->texts($result->warnings),
        );
        self::assertSame([CompetitionRoundFixture::ROUND_WJPC_FINAL], $this->roundsOf(CompetitionFixture::COMPETITION_WJPC_2024, 'Numbered Round'));
    }

    public function testTeamNameGoesToTheTeamRoundsOfTheRowOnly(): void
    {
        $file = $this->createXlsx([
            ['name', 'round_names', 'team_name'],
            ['Teammate One', 'Solo Round, Team Round', 'Dream Team'],
            ['Teammate Two', 'Team Round', 'Dream Team'],
        ]);

        $result = $this->importer->import(CompetitionSeriesFixture::EDITION_OFFLINE_1, $file);
        unlink($file);

        self::assertSame([], $this->texts($result->warnings));

        /** @var list<array{name: string, round_id: string, team_name: null|string}> $rows */
        $rows = $this->database->executeQuery(
            'SELECT cp.name, cpr.round_id, ct.name AS team_name
             FROM competition_participant_round cpr
             INNER JOIN competition_participant cp ON cp.id = cpr.participant_id
             LEFT JOIN competition_team ct ON ct.id = cpr.team_id
             WHERE cp.competition_id = :id AND cp.name LIKE :name
             ORDER BY cp.name, cpr.round_id',
            ['id' => CompetitionSeriesFixture::EDITION_OFFLINE_1, 'name' => 'Teammate%'],
        )->fetchAllAssociative();

        self::assertSame([
            ['name' => 'Teammate One', 'round_id' => CompetitionSeriesFixture::ROUND_OFFLINE_SOLO, 'team_name' => null],
            ['name' => 'Teammate One', 'round_id' => CompetitionSeriesFixture::ROUND_OFFLINE_TEAM, 'team_name' => 'Dream Team'],
            ['name' => 'Teammate Two', 'round_id' => CompetitionSeriesFixture::ROUND_OFFLINE_TEAM, 'team_name' => 'Dream Team'],
        ], $rows);
    }

    public function testReimportFillsAMissingTeamButNeverMovesToAnotherTeam(): void
    {
        $first = $this->createXlsx([
            ['name', 'round_names'],
            ['Late Teammate', 'Team Round'],
        ]);
        $this->importer->import(CompetitionSeriesFixture::EDITION_OFFLINE_1, $first);
        unlink($first);
        self::assertNull($this->teamOf('Late Teammate'));

        $second = $this->createXlsx([
            ['name', 'round_names', 'team_name'],
            ['Late Teammate', 'Team Round', 'Night Owls'],
        ]);
        $result = $this->importer->import(CompetitionSeriesFixture::EDITION_OFFLINE_1, $second);
        unlink($second);
        self::assertSame([], $this->texts($result->warnings));
        self::assertSame('Night Owls', $this->teamOf('Late Teammate'));

        $third = $this->createXlsx([
            ['name', 'round_names', 'team_name'],
            ['Late Teammate', 'Team Round', 'Early Birds'],
        ]);
        $result = $this->importer->import(CompetitionSeriesFixture::EDITION_OFFLINE_1, $third);
        unlink($third);
        self::assertSame(
            ['"Late Teammate" stays in team "Night Owls" in round "Team Round", team "Early Birds" from the file ignored (an import never moves anybody to another team).'],
            $this->texts($result->warnings),
        );
        self::assertSame('Night Owls', $this->teamOf('Late Teammate'));
    }

    public function testATeamColumnOfAGuessedRoundNameKeepsThePairs(): void
    {
        $pairs = $this->addRound(CompetitionSeriesFixture::EDITION_OFFLINE_1, 'Pairs', RoundCategory::Duo);
        $file = $this->createXlsx([
            ['Name', 'Country', 'Rounds', 'Team: Pairs 1'],
            ['Avery Example', 'ca', 'Solo Round 1, Pairs 1', 'Maple Duo'],
            ['Blake Sample', 'ca', 'Pairs 1', 'Maple Duo'],
            ['Casey Demo', 'us', 'Individual qualifier', ''],
        ]);

        $result = $this->importer->import(CompetitionSeriesFixture::EDITION_OFFLINE_1, $file);
        unlink($file);

        self::assertSame(3, $result->added);
        $warnings = $this->texts($result->warnings);
        self::assertContains('Round "Pairs 1" is not a round of this event - imported into "Pairs", the one round it can mean.', $warnings);
        self::assertSame([], array_values(array_filter($warnings, static fn (string $text): bool => str_contains($text, 'column'))), 'The team column is read, not skipped');
        // A kind alone is never a guess: "Individual qualifier" enters nobody, said as before
        self::assertContains('Round "Individual qualifier" does not exist in this event (row 4), not assigned. Rounds of this event: "Solo Round", "Team Round", "Pairs".', $warnings);
        self::assertSame([], $this->roundsOf(CompetitionSeriesFixture::EDITION_OFFLINE_1, 'Casey Demo'));

        /** @var list<string> $teams */
        $teams = $this->database->executeQuery(
            'SELECT ct.name FROM competition_participant_round cpr
             INNER JOIN competition_participant cp ON cp.id = cpr.participant_id
             INNER JOIN competition_team ct ON ct.id = cpr.team_id
             WHERE cpr.round_id = :round ORDER BY cp.name',
            ['round' => $pairs],
        )->fetchFirstColumn();
        self::assertSame(['Maple Duo', 'Maple Duo'], $teams);
    }

    private function teamOf(string $participantName): null|string
    {
        /** @var false|null|string $team */
        $team = $this->database->executeQuery(
            'SELECT ct.name FROM competition_participant_round cpr
             INNER JOIN competition_participant cp ON cp.id = cpr.participant_id
             LEFT JOIN competition_team ct ON ct.id = cpr.team_id
             WHERE cp.competition_id = :id AND cp.name = :name AND cpr.round_id = :roundId',
            ['id' => CompetitionSeriesFixture::EDITION_OFFLINE_1, 'name' => $participantName, 'roundId' => CompetitionSeriesFixture::ROUND_OFFLINE_TEAM],
        )->fetchOne();
        self::assertNotFalse($team, 'The participant is in the team round');

        return $team;
    }

    public function testExportWithTeamsImportedBackChangesNothing(): void
    {
        $this->setUpPairInOneRoundOnlyTeamless();

        $participantsBefore = $this->participantsOf(CompetitionSeriesFixture::EDITION_OFFLINE_1);
        $assignmentsBefore = $this->allRoundAssignments(CompetitionSeriesFixture::EDITION_OFFLINE_1);
        $teamsBefore = $this->teamCount(CompetitionSeriesFixture::EDITION_OFFLINE_1);

        $result = $this->importExportOf(CompetitionSeriesFixture::EDITION_OFFLINE_1);

        self::assertSame([], $this->texts($result->warnings));
        self::assertSame([], $this->texts($result->errors));
        self::assertSame(0, $result->added);
        self::assertSame(0, $result->updated);
        self::assertSame(0, $result->softDeleted);
        self::assertSame(count($participantsBefore), $result->unchanged);
        self::assertSame($participantsBefore, $this->participantsOf(CompetitionSeriesFixture::EDITION_OFFLINE_1));
        self::assertSame($assignmentsBefore, $this->allRoundAssignments(CompetitionSeriesFixture::EDITION_OFFLINE_1));
        self::assertSame($teamsBefore, $this->teamCount(CompetitionSeriesFixture::EDITION_OFFLINE_1));
    }

    public function testOldExportWithOneTeamNameNeverPutsAnybodyIntoAnotherRoundsTeam(): void
    {
        // An export made before the per-round columns: round_names + one team_name, no participant_id
        $this->setUpPairInOneRoundOnlyTeamless();
        $assignmentsBefore = $this->allRoundAssignments(CompetitionSeriesFixture::EDITION_OFFLINE_1);

        $file = $this->createXlsx([
            ['name', 'country', 'external_id', 'msp_player_id', 'status', 'round_names', 'team_name'],
            ['Anna Pairing', 'us', '', '', 'active', 'Pair Round, Team Round', 'Speedy'],
            ['Ben Pairing', 'us', '', '', 'active', 'Pair Round, Team Round', 'Speedy'],
        ]);
        $result = $this->importer->import(CompetitionSeriesFixture::EDITION_OFFLINE_1, $file);
        unlink($file);

        $notFilled = 'Row %d: team "Speedy" was not added in round "Team Round", where "%s" already is without a team - one team_name for several pair/team rounds is ambiguous. Use the "team_name: <round>" columns of a new export.';
        self::assertSame([sprintf($notFilled, 2, 'Anna Pairing'), sprintf($notFilled, 3, 'Ben Pairing')], $this->texts($result->warnings));
        self::assertSame($assignmentsBefore, $this->allRoundAssignments(CompetitionSeriesFixture::EDITION_OFFLINE_1));
    }

    public function testLaterRowNamingTheSameTeamForOneRoundFillsIt(): void
    {
        $this->setUpPairInOneRoundOnlyTeamless();

        $file = $this->createXlsx([
            ['name', 'round_names', 'team_name'],
            ['Anna Pairing', 'Pair Round, Team Round', 'Speedy'],
            ['Anna Pairing', 'Team Round', 'Speedy'],
        ]);
        $result = $this->importer->import(CompetitionSeriesFixture::EDITION_OFFLINE_1, $file);
        unlink($file);

        self::assertSame([], $this->texts($result->warnings));
        self::assertSame('Speedy', $this->database->fetchOne(
            'SELECT ct.name FROM competition_participant_round cpr
             INNER JOIN competition_participant cp ON cp.id = cpr.participant_id
             INNER JOIN competition_team ct ON ct.id = cpr.team_id
             WHERE cp.name = :name AND cpr.round_id = :roundId',
            ['name' => 'Anna Pairing', 'roundId' => CompetitionSeriesFixture::ROUND_OFFLINE_TEAM],
        ));
    }

    public function testMistypedPlayerIdNeverDuplicatesTheLinkedParticipant(): void
    {
        // 'John Regular' is linked to PLAYER_REGULAR, 'Secret Player' to PLAYER_PRIVATE
        $file = $this->createXlsx([
            ['name', 'msp_player_id'],
            ['John Regular', '00000000-0000-0000-0000-000000000099'],
            ['Secret Player', 'not-a-uuid'],
        ]);
        $result = $this->importer->import(CompetitionFixture::COMPETITION_WJPC_2024, $file);
        unlink($file);

        self::assertSame(0, $result->added);
        self::assertSame([
            'Row 2: no MySpeedPuzzling player 00000000-0000-0000-0000-000000000099 - the row is imported without a profile.',
            'Row 3: "not-a-uuid" is not a MySpeedPuzzling #code, player id or profile link - the row is imported without a profile.',
        ], $this->texts($result->errors));

        /** @var list<array{name: string, player_id: null|string}> $rows */
        $rows = $this->database->fetchAllAssociative(
            'SELECT name, player_id FROM competition_participant
             WHERE competition_id = :id AND name IN (:a, :b) ORDER BY name',
            ['id' => CompetitionFixture::COMPETITION_WJPC_2024, 'a' => 'John Regular', 'b' => 'Secret Player'],
        );
        self::assertSame([
            ['name' => 'John Regular', 'player_id' => PlayerFixture::PLAYER_REGULAR],
            ['name' => 'Secret Player', 'player_id' => PlayerFixture::PLAYER_PRIVATE],
        ], $rows);
    }

    public function testExportedTeamCellEmptiedKeepsTheExistingTeam(): void
    {
        $this->setUpPairInOneRoundOnlyTeamless();
        $assignmentsBefore = $this->allRoundAssignments(CompetitionSeriesFixture::EDITION_OFFLINE_1);

        $result = $this->importExportOf(CompetitionSeriesFixture::EDITION_OFFLINE_1, static function (Worksheet $sheet): void {
            $column = self::columnOf($sheet, 'team_name: Pair Round');
            foreach ($sheet->getRowIterator(2) as $row) {
                $sheet->setCellValue([$column, $row->getRowIndex()], '');
            }
        });

        self::assertSame([], $this->texts($result->warnings));
        self::assertSame($assignmentsBefore, $this->allRoundAssignments(CompetitionSeriesFixture::EDITION_OFFLINE_1));
    }

    public function testNewRowOfAnExportTakesItsTeamFromTeamName(): void
    {
        // The organiser adds somebody to an export and writes the team under team_name
        $this->setUpPairInOneRoundOnlyTeamless();

        $result = $this->importExportOf(CompetitionSeriesFixture::EDITION_OFFLINE_1, static function (Worksheet $sheet): void {
            $row = $sheet->getHighestRow() + 1;
            $sheet->setCellValue([self::columnOf($sheet, 'name'), $row], 'Cara Newcomer');
            $sheet->setCellValue([self::columnOf($sheet, 'round_names'), $row], 'Pair Round');
            $sheet->setCellValue([self::columnOf($sheet, 'team_name'), $row], 'Speedy');
        });

        self::assertSame([], $this->texts($result->warnings));
        self::assertSame(1, $result->added);
        self::assertSame('Speedy', $this->database->fetchOne(
            'SELECT ct.name FROM competition_participant_round cpr
             INNER JOIN competition_participant cp ON cp.id = cpr.participant_id
             INNER JOIN competition_team ct ON ct.id = cpr.team_id
             WHERE cp.name = :name',
            ['name' => 'Cara Newcomer'],
        ));
    }

    public function testTeamOfARoundTheRowDoesNotListIsReported(): void
    {
        $file = $this->createXlsx([
            ['name', 'round_names', 'team_name: Team Round'],
            ['Unlisted Teammate', 'Solo Round', 'Dream Team'],
        ]);
        $result = $this->importer->import(CompetitionSeriesFixture::EDITION_OFFLINE_1, $file);
        unlink($file);

        self::assertSame(
            ['Row 2: team "Dream Team" for round "Team Round" ignored - the row does not list that round in round_names.'],
            $this->texts($result->warnings),
        );
    }

    public function testSameNameWithDifferentExternalIdsInOneFileAreTwoPeople(): void
    {
        $file = $this->createXlsx([
            ['name', 'country', 'external_id'],
            ['Jennifer Smith', 'us', 'W-1'],
            ['Jennifer Smith', 'us', 'W-2'],
        ]);
        $result = $this->importer->import(CompetitionFixture::COMPETITION_CZECH_NATIONALS_2024, $file);
        unlink($file);

        self::assertSame(2, $result->added);
        self::assertSame(['W-1', 'W-2'], $this->externalIdsOf(CompetitionFixture::COMPETITION_CZECH_NATIONALS_2024, 'Jennifer Smith'));
    }

    public function testSameNameWithAnotherExternalIdThanTheStoredOneIsAnotherPerson(): void
    {
        $this->addParticipant(CompetitionFixture::COMPETITION_CZECH_NATIONALS_2024, 'Jennifer Smith', 'us')->updateExternalId('W-1');
        $this->entityManager->flush();

        $file = $this->createXlsx([
            ['name', 'country', 'external_id'],
            ['Jennifer Smith', 'us', 'W-2'],
        ]);
        $result = $this->importer->import(CompetitionFixture::COMPETITION_CZECH_NATIONALS_2024, $file);
        unlink($file);

        self::assertSame(1, $result->added);
        self::assertSame(0, $result->updated);
        self::assertSame(['W-1', 'W-2'], $this->externalIdsOf(CompetitionFixture::COMPETITION_CZECH_NATIONALS_2024, 'Jennifer Smith'));
    }

    public function testSameNameWithAnotherPlayerThanTheLinkedOneNeverSwapsThePlayer(): void
    {
        // 'John Regular' (PARTICIPANT_CONNECTED) is linked to PLAYER_REGULAR
        $file = $this->createXlsx([
            ['name', 'msp_player_id'],
            ['John Regular', PlayerFixture::PLAYER_ADMIN],
        ]);
        $result = $this->importer->import(CompetitionFixture::COMPETITION_WJPC_2024, $file);
        unlink($file);

        self::assertSame(1, $result->added);
        self::assertSame(PlayerFixture::PLAYER_REGULAR, $this->database->fetchOne(
            'SELECT player_id FROM competition_participant WHERE id = :id',
            ['id' => CompetitionParticipantFixture::PARTICIPANT_CONNECTED],
        ));
    }

    public function testSameNameWithDifferentPlayersInOneFileAreTwoPeople(): void
    {
        $file = $this->createXlsx([
            ['name', 'msp_player_id'],
            ['Twin Name', PlayerFixture::PLAYER_ADMIN],
            ['Twin Name', PlayerFixture::PLAYER_REGULAR],
        ]);
        $result = $this->importer->import(CompetitionFixture::COMPETITION_CZECH_NATIONALS_2024, $file);
        unlink($file);

        self::assertSame(2, $result->added);
        /** @var list<string> $players */
        $players = $this->database->fetchFirstColumn(
            'SELECT player_id FROM competition_participant WHERE competition_id = :id AND name = :name ORDER BY player_id',
            ['id' => CompetitionFixture::COMPETITION_CZECH_NATIONALS_2024, 'name' => 'Twin Name'],
        );
        self::assertSame([PlayerFixture::PLAYER_REGULAR, PlayerFixture::PLAYER_ADMIN], $players);
    }

    public function testExportOfSameNamedParticipantsImportedBackKeepsThemApart(): void
    {
        $first = $this->addParticipant(CompetitionSeriesFixture::EDITION_OFFLINE_1, 'Jennifer Smith', 'us');
        $second = $this->addParticipant(CompetitionSeriesFixture::EDITION_OFFLINE_1, 'Jennifer Smith', 'us');
        $solo = $this->entityManager->find(CompetitionRound::class, CompetitionSeriesFixture::ROUND_OFFLINE_SOLO);
        $team = $this->entityManager->find(CompetitionRound::class, CompetitionSeriesFixture::ROUND_OFFLINE_TEAM);
        assert($solo instanceof CompetitionRound && $team instanceof CompetitionRound);
        $this->entityManager->persist(new CompetitionParticipantRound(Uuid::uuid7(), $first, $solo));
        $smiths = new CompetitionTeam(Uuid::uuid7(), $team, 'Smiths');
        $this->entityManager->persist($smiths);
        $this->entityManager->persist(new CompetitionParticipantRound(Uuid::uuid7(), $second, $team, $smiths));
        $this->entityManager->flush();

        $before = $this->allRoundAssignments(CompetitionSeriesFixture::EDITION_OFFLINE_1);

        $result = $this->importExportOf(CompetitionSeriesFixture::EDITION_OFFLINE_1);

        self::assertSame([], $this->texts($result->warnings));
        self::assertSame(0, $result->added);
        self::assertSame(0, $result->updated);
        self::assertSame($before, $this->allRoundAssignments(CompetitionSeriesFixture::EDITION_OFFLINE_1));
    }

    public function testSameNameWithoutIdIsReportedNeverMergedIntoOneOfThem(): void
    {
        $this->addParticipant(CompetitionSeriesFixture::EDITION_OFFLINE_1, 'Jennifer Smith', 'us');
        $this->addParticipant(CompetitionSeriesFixture::EDITION_OFFLINE_1, 'Jennifer Smith', 'us');
        $this->entityManager->flush();

        $file = $this->createXlsx([
            ['name', 'country', 'round_name'],
            ['Jennifer Smith', 'us', 'Solo Round'],
            ['Jennifer Smith', 'us', 'Team Round'],
        ]);
        $result = $this->importer->import(CompetitionSeriesFixture::EDITION_OFFLINE_1, $file);
        unlink($file);

        $ambiguous = 'Row %d: 2 participants of this event are called "Jennifer Smith", row skipped. Add their participant_id (from an export) or an external_id to tell them apart.';
        self::assertSame([sprintf($ambiguous, 2), sprintf($ambiguous, 3)], $this->texts($result->warnings));
        self::assertSame(0, $result->updated);

        /** @var int $assigned */
        $assigned = $this->database->fetchOne(
            'SELECT count(*) FROM competition_participant_round cpr
             INNER JOIN competition_participant cp ON cp.id = cpr.participant_id
             WHERE cp.competition_id = :id AND cp.name = :name',
            ['id' => CompetitionSeriesFixture::EDITION_OFFLINE_1, 'name' => 'Jennifer Smith'],
        );
        self::assertSame(0, $assigned, 'Neither Jennifer got rounds meant for "a" Jennifer');
    }

    public function testLaterRowsSeeWhatEarlierRowsChanged(): void
    {
        // Row 2 gives Jane an external id, row 3 renames her through it
        $file = $this->createXlsx([
            ['name', 'external_id'],
            ['Jane Unconnected', 'NEW-EXT'],
            ['Jane Renamed', 'NEW-EXT'],
        ]);
        $result = $this->importer->import(CompetitionFixture::COMPETITION_WJPC_2024, $file);
        unlink($file);

        self::assertSame(0, $result->added);
        self::assertSame(1, $result->updated);
        self::assertSame('Jane Renamed', $this->database->fetchOne(
            'SELECT name FROM competition_participant WHERE id = :id',
            ['id' => CompetitionParticipantFixture::PARTICIPANT_UNCONNECTED],
        ));
    }

    public function testSemicolonsSeparateRoundsToo(): void
    {
        $file = $this->createXlsx([
            ['name', 'round_names'],
            ['Semicolon Puzzler', 'Qualification Round; Final Round'],
        ]);
        $this->importer->import(CompetitionFixture::COMPETITION_WJPC_2024, $file);
        unlink($file);

        self::assertSame(
            [CompetitionRoundFixture::ROUND_WJPC_QUALIFICATION, CompetitionRoundFixture::ROUND_WJPC_FINAL],
            $this->roundsOf(CompetitionFixture::COMPETITION_WJPC_2024, 'Semicolon Puzzler'),
        );
    }

    public function testRoundWhoseNameContainsACommaIsRecognisedInTheList(): void
    {
        $this->database->executeStatement(
            'UPDATE competition_round SET name = :name WHERE id = :id',
            ['name' => 'Team, Relay', 'id' => CompetitionSeriesFixture::ROUND_OFFLINE_TEAM],
        );

        $file = $this->createXlsx([
            ['name', 'round_names'],
            ['Comma Puzzler', 'Solo Round, Team, Relay'],
            ['Comma Alone', 'team,relay'],
        ]);
        $result = $this->importer->import(CompetitionSeriesFixture::EDITION_OFFLINE_1, $file);
        unlink($file);

        self::assertSame([], $this->texts($result->warnings));
        self::assertSame(
            [CompetitionSeriesFixture::ROUND_OFFLINE_SOLO, CompetitionSeriesFixture::ROUND_OFFLINE_TEAM],
            $this->roundsOf(CompetitionSeriesFixture::EDITION_OFFLINE_1, 'Comma Puzzler'),
        );
        self::assertSame(
            [CompetitionSeriesFixture::ROUND_OFFLINE_TEAM],
            $this->roundsOf(CompetitionSeriesFixture::EDITION_OFFLINE_1, 'Comma Alone'),
        );
    }

    public function testRoundNameAndRoundNamesColumnsAddUp(): void
    {
        $file = $this->createXlsx([
            ['name', 'round_names', 'round_name'],
            ['Both Columns', 'Qualification Round', 'Final Round'],
        ]);
        $this->importer->import(CompetitionFixture::COMPETITION_WJPC_2024, $file);
        unlink($file);

        self::assertSame(
            [CompetitionRoundFixture::ROUND_WJPC_QUALIFICATION, CompetitionRoundFixture::ROUND_WJPC_FINAL],
            $this->roundsOf(CompetitionFixture::COMPETITION_WJPC_2024, 'Both Columns'),
        );
    }

    public function testDeletedRowGetsNoRounds(): void
    {
        $file = $this->createXlsx([
            ['name', 'status', 'round_names'],
            ['Gone Puzzler', 'deleted', 'Qualification Round'],
        ]);
        $result = $this->importer->import(CompetitionFixture::COMPETITION_WJPC_2024, $file);
        unlink($file);

        self::assertSame(1, $result->softDeleted);
        self::assertSame(0, $result->added);
        self::assertSame([], $this->roundsOf(CompetitionFixture::COMPETITION_WJPC_2024, 'Gone Puzzler'));
    }

    public function testTeamNamesMatchIgnoringCase(): void
    {
        $file = $this->createXlsx([
            ['name', 'round_names', 'team_name'],
            ['Case One', 'Team Round', 'Dream Team'],
            ['Case Two', 'Team Round', 'dream team'],
        ]);
        $result = $this->importer->import(CompetitionSeriesFixture::EDITION_OFFLINE_1, $file);
        unlink($file);

        self::assertSame([], $this->texts($result->warnings));
        /** @var int $teams */
        $teams = $this->database->fetchOne(
            'SELECT count(DISTINCT cpr.team_id) FROM competition_participant_round cpr
             INNER JOIN competition_participant cp ON cp.id = cpr.participant_id
             WHERE cp.competition_id = :id AND cp.name LIKE :name AND cpr.team_id IS NOT NULL',
            ['id' => CompetitionSeriesFixture::EDITION_OFFLINE_1, 'name' => 'Case %'],
        );
        self::assertSame(1, $teams);
    }

    public function testRoundsDifferingOnlyInCaseAreReported(): void
    {
        $this->addRound(CompetitionFixture::COMPETITION_WJPC_2024, 'final round', RoundCategory::Solo);

        $file = $this->createXlsx([
            ['name', 'round_names'],
            ['Case Puzzler', 'Final Round'],
        ]);
        $result = $this->importer->import(CompetitionFixture::COMPETITION_WJPC_2024, $file);
        unlink($file);

        self::assertCount(1, $result->warnings);
        self::assertStringContainsString('differ only in upper/lower case', $this->texts($result->warnings)[0]);
    }

    public function testFileThatIsNotASpreadsheetIsReportedNotThrown(): void
    {
        $file = tempnam(sys_get_temp_dir(), 'test_zip_');
        assert(is_string($file));
        $zip = new \ZipArchive();
        $zip->open($file, \ZipArchive::OVERWRITE);
        $zip->addFromString('readme.txt', 'not a spreadsheet');
        $zip->close();

        $result = $this->importer->import(CompetitionFixture::COMPETITION_WJPC_2024, $file);
        unlink($file);

        self::assertSame(
            ['The file could not be read. Please upload an .xlsx file saved from Excel, Numbers or Google Sheets.'],
            $this->texts($result->errors),
        );
    }

    /**
     * @param array<TranslatableMessage> $messages
     * @return list<string>
     */
    private function texts(array $messages): array
    {
        $translator = self::getContainer()->get(TranslatorInterface::class);

        return array_values(array_map(static fn (TranslatableMessage $message): string => $message->trans($translator, 'en'), $messages));
    }

    /**
     * @param null|callable(Worksheet): void $edit what the organiser changes in the exported sheet
     */
    private function importExportOf(string $competitionId, null|callable $edit = null): ParticipantImportResult
    {
        $export = tempnam(sys_get_temp_dir(), 'test_export_');
        assert(is_string($export));
        file_put_contents($export, self::getContainer()->get(CompetitionParticipantExporter::class)->export($competitionId));

        if ($edit !== null) {
            $spreadsheet = IOFactory::load($export);
            $edit($spreadsheet->getActiveSheet());
            (new Xlsx($spreadsheet))->save($export);
        }

        $result = $this->importer->import($competitionId, $export);
        unlink($export);

        return $result;
    }

    private static function columnOf(Worksheet $sheet, string $header): int
    {
        /** @var array<int, null|string> $headers */
        $headers = $sheet->toArray()[0];
        $index = array_search($header, $headers, true);
        self::assertIsInt($index, sprintf('The export has a "%s" column', $header));

        return $index + 1;
    }

    /**
     * Anna and Ben: pair "Speedy" in a new pair round, and in the team round without a team.
     */
    private function setUpPairInOneRoundOnlyTeamless(): void
    {
        $pairRoundId = $this->addRound(CompetitionSeriesFixture::EDITION_OFFLINE_1, 'Pair Round', RoundCategory::Duo);
        $pairRound = $this->entityManager->find(CompetitionRound::class, $pairRoundId);
        $teamRound = $this->entityManager->find(CompetitionRound::class, CompetitionSeriesFixture::ROUND_OFFLINE_TEAM);
        assert($pairRound instanceof CompetitionRound && $teamRound instanceof CompetitionRound);
        $speedy = new CompetitionTeam(Uuid::uuid7(), $pairRound, 'Speedy');
        $this->entityManager->persist($speedy);
        foreach (['Anna Pairing', 'Ben Pairing'] as $name) {
            $participant = $this->addParticipant(CompetitionSeriesFixture::EDITION_OFFLINE_1, $name, 'us');
            $this->entityManager->persist(new CompetitionParticipantRound(Uuid::uuid7(), $participant, $pairRound, $speedy));
            $this->entityManager->persist(new CompetitionParticipantRound(Uuid::uuid7(), $participant, $teamRound));
        }
        $this->entityManager->flush();
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function participantsOf(string $competitionId): array
    {
        /** @var list<array<string, mixed>> $rows */
        $rows = $this->database->fetchAllAssociative(
            // Not `source`: a self-joined participant on the organiser's file becomes theirs (markAsImported(), documented)
            'SELECT id, name, country, external_id, player_id, connected_at, deleted_at
             FROM competition_participant WHERE competition_id = :id ORDER BY id',
            ['id' => $competitionId],
        );

        return $rows;
    }

    /**
     * @return list<string>
     */
    private function externalIdsOf(string $competitionId, string $name): array
    {
        /** @var list<string> $ids */
        $ids = $this->database->fetchFirstColumn(
            'SELECT external_id FROM competition_participant WHERE competition_id = :id AND name = :name ORDER BY external_id',
            ['id' => $competitionId, 'name' => $name],
        );

        return $ids;
    }

    private function addRound(string $competitionId, string $name, RoundCategory $category): string
    {
        $competition = $this->entityManager->find(Competition::class, $competitionId);
        assert($competition instanceof Competition);

        $round = new CompetitionRound(
            id: Uuid::uuid7(),
            competition: $competition,
            name: $name,
            minutesLimit: 60,
            startsAt: TestClock::now()->modify('+40 days'),
            category: $category,
        );
        $this->entityManager->persist($round);
        $this->entityManager->flush();

        return $round->id->toString();
    }

    private function addParticipant(string $competitionId, string $name, string $country): CompetitionParticipant
    {
        $competition = $this->entityManager->find(Competition::class, $competitionId);
        assert($competition instanceof Competition);

        $participant = new CompetitionParticipant(Uuid::uuid7(), $name, $country, $competition);
        $this->entityManager->persist($participant);

        return $participant;
    }

    private function teamCount(string $competitionId): int
    {
        /** @var int $count */
        $count = $this->database->fetchOne(
            'SELECT count(*) FROM competition_team ct INNER JOIN competition_round cr ON cr.id = ct.round_id WHERE cr.competition_id = :id',
            ['id' => $competitionId],
        );

        return $count;
    }

    /**
     * @return list<string> round ids, ordered
     */
    private function roundsOf(string $competitionId, string $participantName): array
    {
        /** @var list<string> $roundIds */
        $roundIds = $this->database->executeQuery(
            'SELECT cpr.round_id FROM competition_participant_round cpr
             INNER JOIN competition_participant cp ON cp.id = cpr.participant_id
             WHERE cp.competition_id = :id AND cp.name = :name
             ORDER BY cpr.round_id',
            ['id' => $competitionId, 'name' => $participantName],
        )->fetchFirstColumn();

        return $roundIds;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function allRoundAssignments(string $competitionId): array
    {
        /** @var list<array<string, mixed>> $rows */
        $rows = $this->database->executeQuery(
            'SELECT cpr.participant_id, cpr.round_id, cpr.team_id FROM competition_participant_round cpr
             INNER JOIN competition_participant cp ON cp.id = cpr.participant_id
             WHERE cp.competition_id = :id
             ORDER BY cpr.participant_id, cpr.round_id',
            ['id' => $competitionId],
        )->fetchAllAssociative();

        return $rows;
    }

    /**
     * @param array<array<string>> $rows
     */
    private function createXlsx(array $rows): string
    {
        $spreadsheet = new Spreadsheet();
        $sheet = $spreadsheet->getActiveSheet();

        foreach ($rows as $rowIndex => $row) {
            foreach ($row as $colIndex => $value) {
                $sheet->setCellValue([$colIndex + 1, $rowIndex + 1], $value);
            }
        }

        $tempFile = tempnam(sys_get_temp_dir(), 'test_import_');
        assert(is_string($tempFile));

        $writer = new Xlsx($spreadsheet);
        $writer->save($tempFile);

        return $tempFile;
    }
}
