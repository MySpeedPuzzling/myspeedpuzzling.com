<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Services\ParticipantImport\Roster;

use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use SpeedPuzzling\Web\Services\ParticipantImport\ParticipantFileReader;
use SpeedPuzzling\Web\Services\ParticipantImport\Roster\Format\OrdersExportFormat;
use SpeedPuzzling\Web\Services\ParticipantImport\Roster\Format\ParticipantListFormat;
use SpeedPuzzling\Web\Services\ParticipantImport\Roster\Format\RosterExportFormats;
use SpeedPuzzling\Web\Services\ParticipantImport\Roster\Format\TeamQuestionnaireFormat;
use SpeedPuzzling\Web\Services\ParticipantImport\Roster\Format\TicketsExportFormat;
use SpeedPuzzling\Web\Services\ParticipantImport\Roster\RosterJoin;
use SpeedPuzzling\Web\Services\ParticipantImport\Roster\RosterUpload;
use SpeedPuzzling\Web\Value\ParticipantFileFormat;
use SpeedPuzzling\Web\Value\ParticipantSheet;
use SpeedPuzzling\Web\Value\Roster\RosterField;
use SpeedPuzzling\Web\Value\Roster\RosterFile;
use SpeedPuzzling\Web\Value\Roster\RosterFileRole;
use SpeedPuzzling\Web\Value\Roster\RosterTable;
use SpeedPuzzling\Web\Value\Roster\RosterTeam;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\Translation\TranslatableMessage;

/**
 * The ticketing roster join (docs/features/leagues/roster-import.md): both export shapes + the questionnaire, CSV and
 * xlsx, header variants, the whitelist, multi-ticket orders. Made-up people, orders and phone numbers only.
 */
final class RosterJoinTest extends TestCase
{
    private const string FIXTURES = __DIR__ . '/fixtures/';

    /** Every phone number, address and payment value of the fixtures - none may reach the joined table */
    private const array NEVER_READ = ['555-01', 'Example Street', 'Sample Avenue', 'Paid', 'Completed', 'Checked In', '49.00', 'buyer-only@example.com', 'avery@example.org', 'Springfield', 'Shelbyville', 'Ogdenville', 'Illinois', 'Wisconsin', 'Minnesota', '555-02'];

    private ParticipantFileReader $reader;

    protected function setUp(): void
    {
        $this->reader = new ParticipantFileReader();
    }

    public static function join(): RosterJoin
    {
        return new RosterJoin(new RosterExportFormats([new TicketsExportFormat(), new OrdersExportFormat(), new TeamQuestionnaireFormat(), new ParticipantListFormat()]));
    }

    public function testTicketsAndQuestionnaireJoinOnTheOrderNumber(): void
    {
        $table = self::join()->join([$this->csv('tickets-export.csv'), $this->csv('questionnaire.csv')]);

        self::assertSame([], $table->errors);
        self::assertTrue($table->hasTitle);
        self::assertFalse($table->hasPartner);
        self::assertSame(
            [
                ['1001', 'Avery Example', 'Corner Crew', 'Monday Night - Competitive', 'avery@example.com'],
                ['1002', 'Blake Sample', 'Edge Lords', 'Monday Night - Relaxed', 'blake@example.com'],
                ['1003', 'Casey Demo', 'Sky Pieces', 'Tuesday Night - Competitive', 'casey@example.com'],
                // Two tickets of one order: titles and answers each sorted, paired, numbered by (title, team)
                ['1004', 'Drew Placeholder', 'Border Patrol', 'Monday Night - Competitive', 'drew@example.com'],
                ['1004-2', 'Emery Testperson', 'Last Piece Club', 'Tuesday Night - Competitive', 'emery@example.com'],
                // Only in the tickets export: the buyer is the captain, no team name yet
                ['1005', 'Harper Fictional', '', 'Monday Night - Relaxed', ''],
                // Only in the questionnaire: no title
                ['1006', 'Finley Mock', 'Jigsaw Jam', '', 'finley@example.com'],
            ],
            self::summary($table),
        );

        $notes = self::noteKeys($table);
        self::assertContains('league_roster.join.several_tickets', $notes);
        self::assertContains('league_roster.join.not_in_tickets', $notes);
        self::assertContains('league_roster.join.no_answers', $notes);
        self::assertSame(7, $table->captainOnlyTeams());
        $this->assertNothingElseRead($table);
    }

    public function testAReSortedExportKeepsEveryTeamsTicketNumber(): void
    {
        $tickets = $this->csv('tickets-export.csv');
        $answers = $this->csv('questionnaire.csv');

        $reversed = static fn (RosterFile $file): RosterFile => new RosterFile($file->name, new ParticipantSheet(
            $file->sheet->headers,
            array_combine(array_keys($file->sheet->rows), array_reverse(array_values($file->sheet->rows))),
        ));

        self::assertSame(
            self::summary(self::join()->join([$tickets, $answers])),
            self::summary(self::join()->join([$reversed($answers), $reversed($tickets)])),
        );
    }

    public function testAWideOrdersExportInAWorkbookJoinsWithTheQuestionnaire(): void
    {
        // More than the participant import's 40 columns, the names past them; order numbers are numbers in the workbook
        $headers = ['Order#', 'Order Date', 'Order Status', 'Payment Status'];
        for ($i = 1; $i <= 38; $i++) {
            $headers[] = 'Extra ' . $i;
        }
        $headers = [...$headers, 'Order Type', 'Description', 'Order Place By', 'Quantity', 'Order Amount', 'First Name', 'Last Name', 'Email', 'Address', 'City'];

        $row = static fn (int $order, string $first, string $last, string $email, string $street): array => [
            $order, '2026-12-01', 'Completed', 'Paid', ...array_fill(0, 38, ''), 'Online', 'Winter league', $first . ' ' . $last, 1, 49.00, $first, $last, $email, $street, 'Exampleville',
        ];

        $orders = $this->xlsx('orders.xlsx', $headers, [
            $row(1001, 'Avery', 'Example', 'avery@example.org', '1 Example Street'),
            $row(1002, 'Blake', 'Sample', 'buyer-only@example.com', '2 Sample Avenue'),
        ]);
        $answers = $this->xlsx('answers.xlsx', ['Order #', 'First Name', 'Last Name', 'Email', 'Phone', 'What is the name of your Team?'], [
            ['1001', 'Avery', 'Example', 'avery@example.com', '555-0101', 'Corner Crew'],
            // The questionnaire was filled by somebody else than the buyer
            ['1002', 'Robin', 'Sampler', '', '555-0102', 'Edge Lords'],
        ]);

        $table = self::join()->join([$orders, $answers]);

        self::assertSame([], $table->errors);
        self::assertFalse($table->hasTitle);
        self::assertSame(
            [
                ['1001', 'Avery Example', 'Corner Crew', '', 'avery@example.com'],
                ['1002', 'Robin Sampler', 'Edge Lords', '', ''],
            ],
            self::summary($table),
        );
        $this->assertNothingElseRead($table);
    }

    public function testAnOrdersExportAloneNamesTheBuyer(): void
    {
        $orders = new RosterFile('orders.csv', new ParticipantSheet(
            ['Order#', 'Order Status', 'Payment Status', 'First Name', 'Last Name', 'Email', 'Address'],
            [2 => ['A-7', 'Completed', 'Paid', 'Toni', 'Example', 'buyer-only@example.com', '7 Example Street']],
        ));

        $table = self::join()->join([$orders]);

        self::assertSame([['A-7', 'Toni Example', '', '', '']], self::summary($table));
        $this->assertNothingElseRead($table);
    }

    /**
     * @param list<string> $headers
     */
    #[DataProvider('headerVariants')]
    public function testHeadersAreComparedTolerantly(array $headers, string $format): void
    {
        $matches = (new RosterExportFormats([new TicketsExportFormat(), new OrdersExportFormat(), new TeamQuestionnaireFormat()]))->recognise($headers);

        self::assertCount(1, $matches);
        self::assertSame($format, $matches[0]['format']->key());
    }

    /**
     * @return iterable<string, array{list<string>, string}>
     */
    public static function headerVariants(): iterable
    {
        yield 'tickets as exported' => [['Buyer Name', 'Buyer Email', 'Buyer Cell Phone', 'Event Start Date/Time', 'Ticket/Add-on', 'Title', 'Status', 'Order #'], TicketsExportFormat::KEY];
        yield 'tickets, other case and spacing' => [['BUYER  NAME', 'title', 'ORDER#'], TicketsExportFormat::KEY];
        yield 'orders as exported' => [['Order#', 'Order Date', 'Order Status', 'Payment Status', 'Order Type', 'Description', 'Order Place By', 'Quantity', 'Order Amount', 'First Name', 'Last Name', 'Email', 'Address', 'City'], OrdersExportFormat::KEY];
        yield 'orders, a space before #' => [['Order #', 'order status', 'Payment_Status', 'first name', 'LAST NAME'], OrdersExportFormat::KEY];
        yield 'questionnaire, capital Name' => [['Order #', 'First Name', 'Last Name', 'Email', 'Phone', 'What is the Name of your Team?'], TeamQuestionnaireFormat::KEY];
        yield 'questionnaire, small name, no space' => [['Order#', 'First Name', 'Last Name', 'Email', 'Phone', 'What is the name of your Team'], TeamQuestionnaireFormat::KEY];
        yield 'questionnaire, trailing colon' => [['Order # ', 'First Name:', 'Last Name', 'Team name:'], TeamQuestionnaireFormat::KEY];
    }

    public function testAPartnerColumnIsReadWhenThere(): void
    {
        $answers = new RosterFile('answers.csv', new ParticipantSheet(
            ['Order #', 'First Name', 'Last Name', 'Phone', 'What is the name of your Team?', "What is your partner's name?"],
            [
                2 => ['1001', 'Avery', 'Example', '555-0101', 'Corner Crew', 'Blake Sample'],
                3 => ['1002', 'Casey', 'Demo', '555-0102', 'Sky Pieces', ''],
            ],
        ));

        $table = self::join()->join([$answers]);

        self::assertTrue($table->hasPartner);
        self::assertSame(['Blake Sample', ''], array_map(static fn (RosterTeam $team): string => $team->partner, $table->teams));
        self::assertSame(1, $table->captainOnlyTeams());
        self::assertSame(RosterTable::HEADERS, $table->toSheet()->headers);
        self::assertSame(['Avery Example', 'Blake Sample', 'Corner Crew', 'Ticket', '1001', ''], $table->toSheet('Ticket')->rows[2]);

        $columns = (new TeamQuestionnaireFormat())->columns(['Order #', 'First Name', 'Last Name', 'Member 2', 'Team name']);
        self::assertSame(3, $columns[RosterField::PartnerName->value] ?? null);
    }

    public function testFilesNobodyRecognisesOrTwoOfOneKindAreRefused(): void
    {
        $unknown = new RosterFile('notes.csv', new ParticipantSheet(['Name', 'Country'], [2 => ['Avery Example', 'CZ']]));

        self::assertSame(['league_roster.join.not_recognised'], self::errorKeys(self::join()->join([$this->csv('tickets-export.csv'), $unknown])));
        self::assertSame(['league_roster.join.role_twice'], self::errorKeys(self::join()->join([$this->csv('questionnaire.csv'), $this->csv('questionnaire.csv')])));
        self::assertSame(['league_roster.join.too_many_files'], self::errorKeys(self::join()->join(array_fill(0, 4, $this->csv('questionnaire.csv')))));

        // Orders columns next to the team question: the questionnaire is ruled out, the file reads as orders only
        $both = ['Order#', 'Order Status', 'Payment Status', 'First Name', 'Last Name', 'What is the name of your team?'];
        self::assertSame(OrdersExportFormat::KEY, self::join()->recognise(new ParticipantSheet($both, []))?->key());
    }

    public function testTicketsAndAnswersOfOneOrderThatDoNotAddUpAreNoted(): void
    {
        $tickets = new RosterFile('tickets.csv', new ParticipantSheet(['Order #', 'Title', 'Buyer Name'], [
            2 => ['2001', 'Monday Night - Competitive', 'Avery Example'],
        ]));
        $answers = new RosterFile('answers.csv', new ParticipantSheet(['Order #', 'First Name', 'Last Name', 'Team name'], [
            2 => ['2001', 'Avery', 'Example', 'Corner Crew'],
            3 => ['2001', 'Avery', 'Example', 'Edge Lords'],
        ]));

        $table = self::join()->join([$tickets, $answers]);

        // The answer beyond the order's one ticket gets no title - nothing is guessed - and sorts last: the ticketed
        // team keeps the order number and is the one entered
        self::assertSame(
            [
                ['2001', 'Avery Example', 'Corner Crew', 'Monday Night - Competitive', ''],
                ['2001-2', 'Avery Example', 'Edge Lords', '', ''],
            ],
            self::summary($table),
        );
        self::assertSame([false, true], array_map(static fn (RosterTeam $team): bool => $team->captainRepeated, $table->teams));
        self::assertContains('league_roster.join.count_differs', self::noteKeys($table));
        self::assertContains('league_roster.join.captain_on_several_tickets', self::noteKeys($table));
    }

    /**
     * Review 7: one person can't captain two teams of a night - the first team is entered, the other left out (both
     * would be blocked at the venue), and the mark survives the stash.
     */
    public function testACaptainOnTwoTicketsOfAnOrderIsEnteredOnce(): void
    {
        $tickets = new RosterFile('tickets.csv', new ParticipantSheet(['Order #', 'Title', 'Buyer Name'], [
            2 => ['2001', 'Monday Night - Competitive', 'Avery Example'],
            3 => ['2001', 'Monday Night - Relaxed', 'Avery Example'],
        ]));

        $table = self::join()->join([$tickets]);

        self::assertSame([false, true], array_map(static fn (RosterTeam $team): bool => $team->captainRepeated, $table->teams));
        self::assertSame([false, true], array_map(static fn (RosterTeam $team): bool => $team->captainRepeated, RosterTable::fromArray($table->toArray())->teams ?? []));
        self::assertCount(1, $table->toSheet()->rows, 'Only the first team reaches the venue');
        self::assertContains('league_roster.join.captain_on_several_tickets', self::noteKeys($table));
    }

    /**
     * A registration site's participant list (one row per team, its captain only, no order number) is a roster on its
     * own: League = the ticket type, First/Last Name = the captain, Team Name, Email - city, state and phone never read.
     */
    public function testAParticipantListIsARosterOnItsOwn(): void
    {
        $table = self::join()->join([$this->csv('participant-list.csv')]);

        self::assertSame([], $table->errors);
        self::assertTrue($table->hasTitle);
        self::assertFalse($table->hasPartner);
        self::assertSame([['name' => 'participant-list.csv', 'format' => ParticipantListFormat::KEY, 'role' => RosterFileRole::ParticipantList]], $table->files);

        $mondayOpen = 'Monday - Team of 2-Open Competitive Division';
        $tuesdayOpen = 'Tuesdays - Team of 2 Open Competitive Division';
        $tuesdayDevelopment = 'Tuesdays - Team of 2- Development Division';
        // In the file's order
        self::assertSame(
            [
                // One captain on two nights: two teams, two tickets (the e-mail's case does not matter)
                [RosterJoin::listTicket('avery@example.com', 'Avery Example', 'Corner Crew', $mondayOpen), 'Avery Example', 'Corner Crew', $mondayOpen, 'Avery@Example.com'],
                [RosterJoin::listTicket('blake@example.com', 'Blake Sample', 'Edge Lords', $tuesdayDevelopment), 'Blake Sample', 'Edge Lords', $tuesdayDevelopment, 'blake@example.com'],
                [RosterJoin::listTicket('AVERY@example.com', 'Avery Example', 'Sky Pieces', $tuesdayOpen), 'Avery Example', 'Sky Pieces', $tuesdayOpen, 'avery@example.com'],
                // No e-mail: the captain's name + the ticket type
                [RosterJoin::listTicket('', 'Casey Demo', 'Tile Tamers', $mondayOpen), 'Casey Demo', 'Tile Tamers', $mondayOpen, ''],
            ],
            self::summary($table),
        );
        self::assertSame([], array_values(array_filter($table->teams, static fn (RosterTeam $team): bool => $team->captainRepeated)));
        self::assertCount(4, array_unique(array_map(static fn (RosterTeam $team): string => $team->externalId, $table->teams)));
        // No address in a ticket
        foreach ($table->teams as $team) {
            self::assertMatchesRegularExpression('/^list-[0-9a-f]{12}$/', $team->externalId);
        }
        self::assertSame(4, $table->captainOnlyTeams());
        $this->assertNothingElseRead($table);
    }

    public function testAReExportedParticipantListKeepsEveryTeamsTicket(): void
    {
        $list = $this->csv('participant-list.csv');
        // Re-exported: other order, an e-mail typed in capitals, a team renamed, a phone and a city changed
        $rows = array_reverse(array_values($list->sheet->rows));
        self::assertSame(['Casey', 'Avery'], [$rows[0][2], $rows[1][2]]);
        $rows[1][4] = 'AVERY@EXAMPLE.COM';
        $rows[1][8] = 'Sky Pieces Deluxe';
        $rows[0][7] = '555-0299';
        $rows[0][5] = 'Capital City';
        $again = self::join()->join([new RosterFile('participant-list (1).csv', new ParticipantSheet($list->sheet->headers, array_map(array_values(...), $rows)))]);

        $tickets = static fn (RosterTable $table): array => array_combine(
            array_map(static fn (RosterTeam $team): string => $team->captain . ' / ' . $team->title, $table->teams),
            array_map(static fn (RosterTeam $team): string => $team->externalId, $table->teams),
        );
        $first = $tickets(self::join()->join([$list]));
        $second = $tickets($again);
        ksort($first);
        ksort($second);
        self::assertSame($first, $second);
    }

    public function testAParticipantListWorkbookReadsTheSame(): void
    {
        $list = $this->csv('participant-list.csv');
        $workbook = $this->xlsx('Participants.xlsx', $list->sheet->headers, array_values($list->sheet->rows), 'Exported Data');

        $table = self::join()->join([$workbook]);

        self::assertSame([], $table->errors);
        self::assertSame(self::summary(self::join()->join([$list])), self::summary($table));
        $this->assertNothingElseRead($table);
    }

    public function testAParticipantListUploadedAloneIsARoster(): void
    {
        $upload = new RosterUpload($this->reader, self::join());
        $list = $this->csv('participant-list.csv');
        $workbook = (string) tempnam(sys_get_temp_dir(), 'roster-test-');
        $spreadsheet = new Spreadsheet();
        $spreadsheet->getActiveSheet()->setTitle('Exported Data')->fromArray([$list->sheet->headers, ...array_values($list->sheet->rows)]);
        (new Xlsx($spreadsheet))->save($workbook);

        try {
            foreach ([[self::FIXTURES . 'participant-list.csv', 'participant-list.csv'], [$workbook, 'Exported Data.xlsx']] as [$path, $name]) {
                $file = new UploadedFile($path, $name, null, null, true);
                self::assertTrue($upload->isRoster($file), $name);
                $table = $upload->join([$file]);
                self::assertSame([], $table->errors, $name);
                self::assertCount(4, $table->teams, $name);
                $this->assertNothingElseRead($table);
            }
        } finally {
            @unlink($workbook);
        }
    }

    public function testAParticipantListIsNeverJoinedWithAnotherExport(): void
    {
        self::assertSame(['league_roster.join.list_alone'], self::errorKeys(self::join()->join([$this->csv('tickets-export.csv'), $this->csv('participant-list.csv')])));
    }

    /**
     * Review 1: a single file is a roster only by columns no participant list has.
     *
     * @param list<string> $headers
     */
    #[DataProvider('singleFiles')]
    public function testOnlyARealExportIsRecognisedAlone(array $headers, bool $alone): void
    {
        $format = self::join()->recognise(new ParticipantSheet($headers, []));

        self::assertSame($alone, $format !== null && $format->recognisedAlone($headers));
    }

    /**
     * @return iterable<string, array{list<string>, bool}>
     */
    public static function singleFiles(): iterable
    {
        yield 'tickets as exported' => [['Buyer Name', 'Buyer Email', 'Buyer Cell Phone', 'Event Start Date/Time', 'Ticket/Add-on', 'Title', 'Status', 'Order #'], true];
        yield 'orders as exported' => [['Order#', 'Order Date', 'Order Status', 'Payment Status', 'Order Type', 'Description', 'Order Place By', 'Quantity', 'Order Amount', 'First Name', 'Last Name', 'Email', 'Address', 'City'], true];
        yield 'a list with order, title and status' => [['Order #', 'Buyer Name', 'Title', 'Status'], false];
        yield 'a list with order and team' => [['Order #', 'First Name', 'Last Name', 'Team', 'Country'], false];
        yield 'orders without who placed them' => [['Order #', 'Order Status', 'Payment Status', 'First Name', 'Last Name'], false];
        yield 'questionnaire answers' => [['Order #', 'First Name', 'Last Name', 'Email', 'Phone', 'What is the name of your Team?'], false];
        yield 'participant list as exported' => [['Name', 'League', 'First Name', 'Last Name', 'Email', 'City', 'State', 'Cell Phone', 'Team Name'], true];
        yield 'a list with league and team, no name column' => [['First Name', 'Last Name', 'League', 'Team Name'], false];
        yield 'a participant list with an order number' => [['Order #', 'Name', 'League', 'First Name', 'Last Name', 'Team Name'], false];
    }

    /**
     * Review 10: the team question is the whole header - "… team captain" is another question.
     */
    public function testTheTeamQuestionIsTheWholeHeader(): void
    {
        $format = new TeamQuestionnaireFormat();

        self::assertNull($format->columns(['Order #', 'First Name', 'Last Name', 'What is the name of your team captain?']));
        self::assertSame(4, $format->columns(['Order #', 'First Name', 'Last Name', 'What is the name of your team captain?', 'What is the name of your team?'])[RosterField::TeamName->value] ?? null);
    }

    private function csv(string $name): RosterFile
    {
        return new RosterFile($name, $this->reader->read(self::FIXTURES . $name, ParticipantFileFormat::Csv, maxColumns: ParticipantFileReader::ROSTER_MAX_COLUMNS));
    }

    /**
     * @param list<string> $headers
     * @param list<list<mixed>> $rows
     */
    private function xlsx(string $name, array $headers, array $rows, null|string $sheet = null): RosterFile
    {
        $spreadsheet = new Spreadsheet();
        $spreadsheet->getActiveSheet()->fromArray([$headers, ...$rows]);

        if ($sheet !== null) {
            $spreadsheet->getActiveSheet()->setTitle($sheet);
        }
        $path = (string) tempnam(sys_get_temp_dir(), 'roster-test-');

        try {
            (new Xlsx($spreadsheet))->save($path);

            return new RosterFile($name, $this->reader->read($path, ParticipantFileFormat::Xlsx, maxColumns: ParticipantFileReader::ROSTER_MAX_COLUMNS));
        } finally {
            @unlink($path);
        }
    }

    private function assertNothingElseRead(RosterTable $table): void
    {
        $csv = $table->toCsv('Ticket') . serialize($table->notes);

        foreach (self::NEVER_READ as $value) {
            self::assertStringNotContainsString($value, $csv);
        }
    }

    /**
     * @return list<list<string>>
     */
    private static function summary(RosterTable $table): array
    {
        return array_map(
            static fn (RosterTeam $team): array => [$team->externalId, $team->captain, $team->team, $team->title, $team->email],
            $table->teams,
        );
    }

    /**
     * @return list<string>
     */
    private static function noteKeys(RosterTable $table): array
    {
        return array_map(static fn (TranslatableMessage $note): string => $note->getMessage(), $table->notes);
    }

    /**
     * @return list<string>
     */
    private static function errorKeys(RosterTable $table): array
    {
        return array_map(static fn (TranslatableMessage $note): string => $note->getMessage(), $table->errors);
    }
}
