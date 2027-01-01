<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests;

use PHPUnit\Framework\TestCase;

/**
 * "It has people" and "they have one result" are two questions: where everybody stops their own clock (StopwatchKind::Each) the list is
 * no pair and no team. Whoever reads the list asks StopwatchKind::isOneResult() too, or says here why it does not matter
 */
final class StopwatchPeopleAreAGroupCoverageTest extends TestCase
{
    private const array ONLY_THE_LIST = [
        'Services/StopwatchPeopleWindow.php' => 'The window of the list itself: who is on it, and who can still be added.',
    ];

    public function testWhoReadsTheListAsksWhetherItIsAGroup(): void
    {
        $root = (string) realpath(__DIR__ . '/../src');
        $readers = [];
        $forgotten = [];

        /** @var \SplFileInfo $file */
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS)) as $file) {
            $code = $file->getExtension() === 'php' ? (string) file_get_contents($file->getPathname()) : '';

            if (preg_match('/->ofStopwatch(?:es)?\(/', $code) !== 1 || str_contains($code, 'class GetStopwatchPeople')) {
                continue;
            }

            $relative = substr($file->getPathname(), strlen($root) + 1);
            $readers[] = $relative;

            if (isset(self::ONLY_THE_LIST[$relative]) === false && preg_match('/\bisOneResult\(|\bisSoloTime\(/', $code) !== 1) {
                $forgotten[] = $relative;
            }
        }

        self::assertSame([], $forgotten, 'Is the list a group here? Ask StopwatchKind::isOneResult() or StopwatchDetail::isSoloTime().');
        self::assertSame([], array_diff(array_keys(self::ONLY_THE_LIST), $readers), 'Listed, but it reads no list any more.');
        self::assertContains('Controller/PuzzleAddController.php', $readers, 'The pattern finds the readers.');
    }
}
