<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests;

use Doctrine\DBAL\Connection;
use SpeedPuzzling\Web\Query\JustAddedPuzzle;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Finder\Finder;

/**
 * A player may join a puzzle they just added with the older one only while nothing of anybody else is on it (JustAddedPuzzle).
 * So every column that names a puzzle is in its list: a new one fails here until somebody decides.
 */
final class JustAddedPuzzleCoverageTest extends KernelTestCase
{
    public function testEveryColumnThatNamesAPuzzleIsDecided(): void
    {
        self::bootKernel();

        $columns = self::getContainer()->get(Connection::class)->fetchFirstColumn(<<<SQL
SELECT c.conrelid::regclass::text || '.' || a.attname::text
FROM pg_constraint c
JOIN pg_attribute a ON a.attrelid = c.conrelid AND a.attnum = ANY (c.conkey)
WHERE c.confrelid = 'puzzle'::regclass AND c.contype = 'f'
UNION
SELECT c.table_name || '.' || c.column_name
FROM information_schema.columns c
JOIN information_schema.tables t ON t.table_schema = c.table_schema AND t.table_name = c.table_name AND t.table_type = 'BASE TABLE'
WHERE c.table_schema = 'public' AND c.column_name ~ 'puzzle' AND c.data_type IN ('uuid', 'json', 'jsonb')
    AND c.table_name NOT LIKE 'tmp\_%'
    -- A result's, an offer's, a box's or an unlisted puzzle's own id
    AND NOT EXISTS (
        SELECT 1 FROM pg_constraint other JOIN pg_attribute a ON a.attrelid = other.conrelid AND a.attnum = ANY (other.conkey)
        WHERE other.contype = 'f' AND other.confrelid <> 'puzzle'::regclass
            AND other.conrelid = to_regclass(quote_ident(c.table_name)) AND a.attname = c.column_name
    )
ORDER BY 1
SQL);
        $decided = [...array_keys(JustAddedPuzzle::ATTACHED), ...self::NO_PUZZLE];
        sort($decided);
        sort($columns);

        self::assertSame($decided, $columns, 'A column that names a puzzle appeared or went away: put it in JustAddedPuzzle::ATTACHED - ANYTHING when in doubt');
    }

    /**
     * Which barcode somebody scanned is for the moderators' decision and our own counts. No page, list, API answer or export reads
     * it (docs/features/puzzles-needing-improvement.md "Joined at once").
     */
    public function testTheScannedBarcodeIsReadByTheRuleAlone(): void
    {
        $readers = [];

        foreach (new Finder()->files()->in([__DIR__ . '/../src', __DIR__ . '/../templates', __DIR__ . '/../assets'])->name(['*.php', '*.twig', '*.js']) as $file) {
            if (preg_match('/scanned_ean|scannedEan/', $file->getContents()) === 1) {
                $readers[] = $file->getRelativePathname();
            }
        }

        sort($readers);
        self::assertSame([
            'Entity/PuzzleMergeRequest.php',
            'Message/SubmitPuzzleMergeRequest.php',
            'MessageHandler/ApprovePuzzleMergeRequestHandler.php',
            'MessageHandler/SubmitPuzzleMergeRequestHandler.php',
            'Query/JustAddedPuzzle.php',
            'Services/SamePuzzle/SamePuzzleAnswer.php',
        ], $readers);
    }

    /** `puzzle` in the name of something else */
    private const array NO_PUZZLE = [];
}
