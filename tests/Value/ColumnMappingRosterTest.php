<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Value;

use PHPUnit\Framework\TestCase;
use SpeedPuzzling\Web\Results\RoundDivision;
use SpeedPuzzling\Web\Value\ColumnMapping;
use SpeedPuzzling\Web\Value\ParticipantImportRound;
use SpeedPuzzling\Web\Value\ParticipantImportRowData;
use SpeedPuzzling\Web\Value\ParticipantSheet;
use SpeedPuzzling\Web\Value\RoundCategory;
use SpeedPuzzling\Web\Value\Roster\RosterTable;
use SpeedPuzzling\Web\Value\Roster\RosterTeam;

/**
 * The column mapping's roster additions (participant-import-preview.md "As built: ticketing roster"): several rounds per
 * ticket type, a ticket type's division, the captain carrying the ticket. Made-up data only.
 */
final class ColumnMappingRosterTest extends TestCase
{
    private const string WEEK_1 = '00000000-0000-0000-0000-0000000000a1';
    private const string WEEK_2 = '00000000-0000-0000-0000-0000000000a2';
    private const string ELSEWHERE = '00000000-0000-0000-0000-0000000000ff';
    private const string COMPETITIVE = '00000000-0000-0000-0000-0000000000d1';

    public function testATicketTypeMayMeanSeveralRoundsAndADivision(): void
    {
        $sheet = (new RosterTable(teams: [
            new RosterTeam(2, '1001', '1001', 'Avery Example', 'Corner Crew', partner: 'Blake Sample', title: 'Monday Night - Competitive', email: 'avery@example.com'),
        ]))->toSheet();
        $key = ColumnMapping::ticketKey('Monday Night - Competitive');
        $detected = ColumnMapping::detect($sheet->headers, self::rounds(), true, captainCarriesTicket: true);

        $mapping = ColumnMapping::fromQuery($detected->toQuery($sheet->headers), $sheet->headers, self::rounds(), true, [$key => self::WEEK_1 . ',' . self::WEEK_2 . ',' . self::WEEK_1], [$key => self::COMPETITIVE], true);

        self::assertSame([$key => self::WEEK_1 . ',' . self::WEEK_2], $mapping->ticketRounds);
        self::assertSame([$key => self::COMPETITIVE], $mapping->ticketDivisionQuery($sheet));
        self::assertSame([self::WEEK_1, self::WEEK_2], $mapping->ticketTypes($sheet)[0]['rounds']);

        $rows = $mapping->toRows($sheet)->rows;
        self::assertCount(2, $rows);
        [$captain, $partner] = $rows;

        self::assertSame(self::WEEK_1, $captain->ticketRound);
        self::assertSame([self::WEEK_1, self::WEEK_2], $captain->ticketRoundIds());
        self::assertSame('Competitive', $captain->division);
        self::assertSame(['1001', 'avery@example.com'], [$captain->externalId, $captain->email]);
        self::assertSame([null, null], [$partner->externalId, $partner->email]);
        self::assertSame([self::WEEK_1, self::WEEK_2], $captain->toArray()['ticketRounds'] ?? null);
    }

    public function testAChoiceWithARoundOfAnotherEventIsDroppedWhole(): void
    {
        $sheet = new ParticipantSheet(['Ticket type', 'Member 1'], [2 => ['Monday Night', 'Avery Example']]);
        $key = ColumnMapping::ticketKey('Monday Night');

        $mapping = ColumnMapping::fromQuery(['0' => 'ticket_type', '1' => 'member_name'], $sheet->headers, self::rounds(), true, [$key => self::WEEK_1 . ',' . self::ELSEWHERE], [$key => self::ELSEWHERE]);

        self::assertSame([], $mapping->ticketRounds);
        self::assertSame([], $mapping->ticketDivisions);
    }

    public function testAOneRoundChoiceCarriesNoListAndHashesAsBefore(): void
    {
        $row = new ParticipantImportRowData(rowNumber: 201, name: 'Avery Example', teamRow: 2, member: 1, ticketType: 'Monday Night', ticketRound: self::WEEK_1);

        self::assertSame([self::WEEK_1], $row->ticketRoundIds());
        self::assertArrayNotHasKey('ticketRounds', $row->toArray());
        self::assertSame([], (new ParticipantImportRowData(rowNumber: 2, name: 'x', ticketRound: ColumnMapping::TICKET_SKIP))->ticketRoundIds());
    }

    public function testWithoutTheRosterFlagAnExternalIdNextToMembersIsStillAnError(): void
    {
        $headers = RosterTable::HEADERS;
        $mapping = ColumnMapping::fromQuery(['0' => 'member_name', '1' => 'member_name', '2' => 'team_name', '3' => 'ticket_type', '4' => 'external_id', '5' => 'email'], $headers, self::rounds());

        self::assertCount(2, $mapping->errors());
        self::assertSame([], ColumnMapping::fromQuery(['0' => 'member_name', '1' => 'member_name', '2' => 'team_name', '3' => 'ticket_type', '4' => 'external_id', '5' => 'email'], $headers, self::rounds(), captainCarriesTicket: true)->errors());
    }

    /**
     * @return list<ParticipantImportRound>
     */
    private static function rounds(): array
    {
        $divisions = [new RoundDivision(self::COMPETITIVE, 'Competitive', null)];

        return [
            new ParticipantImportRound(self::WEEK_1, 'Monday week 1', RoundCategory::Duo, divisions: $divisions),
            new ParticipantImportRound(self::WEEK_2, 'Monday week 2', RoundCategory::Duo, divisions: $divisions),
        ];
    }
}
