<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\HiddenResults;

use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;

/**
 * A hidden result is nobody's business before its moment (docs/features/hidden-results.md): it is no result, so no
 * leaderboard, feed, statistic or API answer can count it - as long as nothing else reads its table. Every file of
 * src/, templates/ and config/ naming `hidden_result` is listed here with its reason; a new reader fails this test
 * until someone decides it keeps the promise (the owner and the registered co-puzzlers only, never a public surface).
 */
final class HiddenResultCoverageTest extends TestCase
{
    private const array ALLOWED = [
        'src/Repository/HiddenResultRepository.php' => 'the write model (DQL alias)',
        'src/Query/GetHiddenResults.php' => 'the owner\'s "Hidden for now" block, their "My attempts" rows on the puzzle page and "Nobody else has a time yet." on its card (ofPuzzleFor(), never for a puzzle kept secret now) + their data download - the tracker\'s and the registered co-puzzlers\' rows only, blocked trackers left out, private ones unnamed',
        'src/Query/OfficialEntryProfileStates.php' => 'a round\'s results tell the viewer alone that their own result of it waits, in the place of "Add to my profile" - the tracker and the registered co-puzzlers only, blocked trackers left out, no name and no time',
        'src/Query/GetDueHiddenResults.php' => 'the safety-net command: ids of due rows, no player data',
        'src/Query/GetOwnResultsOnPuzzles.php' => 'whether the player\'s own result on a puzzle waits - then its official time has no box in their own list; the tracker and the registered co-puzzlers only, blocked trackers\' too, because the page never says why there is no box',
        'src/Query/GetPlayerProfile.php' => 'byUserId(): "has hidden results" on the owner\'s own row (checked below)',
        'src/Query/GetNotifications.php' => 'the owner\'s own "couldn\'t be shown" notification names the puzzle',
        'src/Query/GetAccountDeletionSummary.php' => 'the owner\'s own count on the last-chance page',
        'src/Query/GetJoinedPuzzleOwnThings.php' => 'how many results of the player\'s own moved to the older puzzle, for "with your result" / "with your results" - the tracker alone, told to them alone, no name and no time',
        'src/Query/JustAddedPuzzle.php' => 'whether somebody else is part of a waiting result on a puzzle just added - a yes/no for the player\'s own puzzle; the reason is never shown, the moderator\'s window says nothing of it',
        'src/Query/GetSharedStopwatch.php' => 'a yes/no for the people who had the same stopwatch on their phones and its time with it: "saved, not shown yet", so that nobody saves it again; nothing of the row and no address',
        'src/Query/IsPuzzleInUse.php' => 'a puzzle with a waiting result is in use - a yes/no, nothing of the row',
        'src/Services/DeletedNames/NamesInKeptCopies.php' => 'a partner\'s name deleted for good on their request is overwritten in the kept row too - it reads and shows nothing',
    ];

    public function testOnlyTheListedFilesReadHiddenResults(): void
    {
        $root = dirname(__DIR__, 2);
        $found = [];

        foreach (['src', 'templates', 'config'] as $directory) {
            $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root . '/' . $directory));

            /** @var SplFileInfo $file */
            foreach ($files as $file) {
                if ($file->isFile() === false) {
                    continue;
                }

                if (preg_match('/\bhidden_result\b/', (string) file_get_contents($file->getPathname())) === 1) {
                    $found[] = substr($file->getPathname(), strlen($root) + 1);
                }
            }
        }

        sort($found);
        $allowed = array_keys(self::ALLOWED);
        sort($allowed);

        self::assertSame($allowed, $found, 'A file reads hidden_result without being listed here - check it shows a waiting result to its owner (and registered co-puzzlers) only, then list it with its reason.');
    }

    public function testThePlayerProfileReadsItOnlyForTheOwnersOwnRow(): void
    {
        $source = (string) file_get_contents(dirname(__DIR__, 2) . '/src/Query/GetPlayerProfile.php');

        self::assertSame(1, substr_count($source, 'FROM hidden_result'), 'GetPlayerProfile reads hidden_result once - in byUserId(), the owner\'s own row.');
        $byUserId = strpos($source, 'function byUserId(');
        $mention = strpos($source, 'FROM hidden_result');
        self::assertNotFalse($byUserId);
        self::assertNotFalse($mention);
        $nextFunction = strpos($source, 'function ', $byUserId + 1);
        self::assertTrue($nextFunction === false || $mention < $nextFunction, 'The hidden_result read must sit inside byUserId().');
    }
}
