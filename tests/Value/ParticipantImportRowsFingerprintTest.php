<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Value;

use PHPUnit\Framework\TestCase;
use SpeedPuzzling\Web\Services\ParticipantImport\ParticipantFileReader;
use SpeedPuzzling\Web\Value\ColumnMapping;
use SpeedPuzzling\Web\Value\ParticipantFileFormat;
use SpeedPuzzling\Web\Value\ParticipantImportRound;
use SpeedPuzzling\Web\Value\ParticipantSheet;
use SpeedPuzzling\Web\Value\RoundCategory;

/**
 * The rows' hash is part of every import's fingerprint: files that do not use the roster additions (several rounds per
 * ticket, a ticket's division, the captain carrying the ticket) must hash exactly as before them. The literals were
 * computed on the code before the roster import (participant-import-preview.md "As built: ticketing roster").
 */
final class ParticipantImportRowsFingerprintTest extends TestCase
{
    private const string SOLO = '00000000-0000-0000-0000-00000000000a';
    private const string PAIRS = '00000000-0000-0000-0000-00000000000b';
    private const string TEAMS = '00000000-0000-0000-0000-00000000000c';

    public function testATeamTicketFileHashesAsBefore(): void
    {
        $sheet = (new ParticipantFileReader())->read(__DIR__ . '/../Services/ParticipantImport/fixtures/ticket-tailor-team-tickets.csv', ParticipantFileFormat::Csv);
        $mapping = ColumnMapping::detect($sheet->headers, self::rounds());

        self::assertSame('f92fd387eea5daf51843167d9640039cc276c605e1ecc7a25e7df73957486927', $mapping->toRows($sheet)->hash());

        $chosen = ColumnMapping::fromQuery($mapping->toQuery($sheet->headers), $sheet->headers, self::rounds(), false, [
            ColumnMapping::ticketKey('Pairs - 1000 pieces') => self::PAIRS,
            ColumnMapping::ticketKey('Solo - 500 pieces') => ColumnMapping::TICKET_SKIP,
        ]);

        self::assertSame('e0ea953e5f738ffbcd649a7d52f69c06ee93caf4419057a23cdfa7f3dd0af8f6', $chosen->toRows($sheet)->hash());
    }

    public function testAFileOfPeopleHashesAsBefore(): void
    {
        $sheet = new ParticipantSheet(
            ['Name', 'Country', 'Rounds', 'Team', 'External id', 'Email', 'Status'],
            [
                2 => ['Robin Sampler', 'CZ', 'Solo, Pairs', 'Edge Crew', 'A-17', 'robin@example.com', ''],
                3 => ['Sam Placeholder', 'DE', 'Pairs', 'Edge Crew', '', '', ''],
                4 => ['Toni Example', '', 'Teams', '', 'B-2', '', 'deleted'],
            ],
        );

        self::assertSame('f2e7ba23bd5bf6207c9199f1f1de3e21296698ca994933cc183d36d41f5679c9', ColumnMapping::detect($sheet->headers, self::rounds())->toRows($sheet)->hash());
    }

    /**
     * @return list<ParticipantImportRound>
     */
    private static function rounds(): array
    {
        return [
            new ParticipantImportRound(self::SOLO, 'Solo', RoundCategory::Solo),
            new ParticipantImportRound(self::PAIRS, 'Pairs', RoundCategory::Duo),
            new ParticipantImportRound(self::TEAMS, 'Teams', RoundCategory::Team, 4),
        ];
    }
}
