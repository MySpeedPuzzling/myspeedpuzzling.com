<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Services\ParticipantImport\Roster;

use SpeedPuzzling\Web\Services\ParticipantImport\ParticipantFileReader;
use SpeedPuzzling\Web\Services\ParticipantImport\Roster\Format\RosterExportFormats;
use SpeedPuzzling\Web\Value\ParticipantFileFormat;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * The registered formats (every RosterExportFormat tagged in the container, a new one included) never overlap on the
 * known exports: each fixture is claimed by exactly one. A new format that also takes one of them fails here. A new
 * file role is a change of RosterJoin, not only a format (docs/features/leagues/roster-import.md "Export formats").
 */
final class RosterExportFormatsTest extends KernelTestCase
{
    public function testEveryKnownExportIsClaimedByExactlyOneFormat(): void
    {
        $formats = self::getContainer()->get(RosterExportFormats::class);
        $reader = new ParticipantFileReader();
        $files = glob(__DIR__ . '/fixtures/*.csv');
        self::assertNotEmpty($files);

        foreach ($files as $file) {
            $headers = $reader->read($file, ParticipantFileFormat::Csv, maxColumns: ParticipantFileReader::ROSTER_MAX_COLUMNS)->headers;

            self::assertCount(1, $formats->recognise($headers), basename($file));
        }

        foreach (RosterJoinTest::headerVariants() as $name => [$headers]) {
            self::assertCount(1, $formats->recognise($headers), $name);
        }
    }
}
