<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests;

use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;

/**
 * A deleted solving time goes to the graveyard (disaster recovery) and leaves tombstones for API clients - only when
 * it is deleted through PuzzleSolvingTimeRepository::delete() (docs/features/api/solving-time-sync.md). So every file
 * that removes entities and knows PuzzleSolvingTime is listed here with why, and SQL deleting solving times fails
 * the test - a new deletion path is decided, not forgotten.
 *
 * Every caller of that delete() also gives the result's XP back and re-checks its people's achievements: it queues
 * CompensateXpForDeletedSolve and RecalculateBadgesForPlayer (docs/features/xp-levels/README.md "Live wiring"). The
 * claim of an event result missed it and the deleted copy kept its XP until the nightly verify-progression repair
 * (Sentry WEB-GJ, 2026-11-24).
 */
final class SolvingTimeDeletionCoverageTest extends TestCase
{
    private const array REMOVES_ENTITIES = [
        'src/Repository/PuzzleSolvingTimeRepository.php' => 'the one deletion path: buries the time, writes the tombstones',
        'src/MessageHandler/DeletePlayerHandler.php' => 'account deletion erases the times without a grave (right to erasure) and wipes the player\'s graves and tombstones',
        'src/MessageHandler/ApprovePuzzleMergeRequestHandler.php' => 'removes collection/wishlist/sell-swap/lending rows - solving times are moved onto the survivor, never removed',
        'src/Repository/DataImportPersonRepository.php' => 'removes a person of an import\'s file that no row names any more (docs/features/data-import/people.md) - it only counts results through DQL, never removes one',
        'src/Repository/ResultMediaRepository.php' => 'removes a result\'s "Show to others" row once its last photo went (docs/features/result-photos.md) - never the result',
        'src/Repository/ResultPhotoRepository.php' => 'removes a photo the player took off a result (docs/features/result-photos.md) - never the result',
        'src/Repository/SolvingTimeCustomValuesRepository.php' => 'removes a player\'s own custom values row of a result (docs/features/custom-fields.md) - never the result',
        'src/Repository/RelayResultRepository.php' => 'removes a relay team\'s total (docs/features/event-results-import/solo-and-relays.md §2) after its results went through PuzzleSolvingTimeRepository::delete() - never a result',
        'src/Repository/GalleryRepository.php' => 'removes a player\'s gallery (docs/features/galleries.md) - its items cascade, the results and their photos stay; it reads which galleries a result covers, never removes one',
        'src/Repository/GalleryItemRepository.php' => 'removes a finish from an album (docs/features/galleries.md §2.3) - never the result',
        'src/Repository/EventHiddenResultRepository.php' => 'removes an organiser\'s hide of a finish from the event\'s Community photos (docs/features/galleries.md §2.2) - never the result',
        'src/Repository/ProfileHiddenResultPhotosRepository.php' => 'removes a member\'s hide of a pair/team result from their own profile (docs/features/result-photos.md "Hide from my profile") - never the result',
        'src/Repository/WaitingEventLinkRepository.php' => 'removes a waiting event link once it is applied or dropped (docs/features/competitions-management/creation-wizard.md "Backfill") - never the result',
        'src/Repository/NotificationRepository.php' => 'removes an unread line of the bell that is no longer true (docs/features/competitions-management/registration.md "Named as a teammate") - it finds lines about a result, never removes one',
    ];

    // A delete() call handed a SolvingTimeDeletedVia - only PuzzleSolvingTimeRepository::delete() takes one
    private const string REPOSITORY_DELETE_CALL = '~->delete\\([^;]*?(?:SolvingTimeDeletedVia::|->via\\b)~s';

    private const array DELETES_WITHOUT_PROGRESSION = [
        'src/MessageHandler/ApplyEventResultsTabHandler.php' => 'deletes only a result nobody claimed (isClaimedByAnybody() === false) - no registered people, so nobody holds XP or achievements for it',
    ];

    public function testEveryFileRemovingEntitiesNextToSolvingTimesIsDecided(): void
    {
        $found = [];

        foreach (self::sourceFiles() as $path => $code) {
            if (str_contains($code, '->remove(') && preg_match('/\bPuzzleSolvingTime\b/', $code) === 1) {
                $found[] = $path;
            }
        }

        sort($found);
        $listed = array_keys(self::REMOVES_ENTITIES);
        sort($listed);

        self::assertSame($listed, $found, 'A file removes entities and knows PuzzleSolvingTime: delete solving times through PuzzleSolvingTimeRepository::delete() (graveyard + tombstones), then list the file here with why');
    }

    public function testNoSqlDeletesSolvingTimes(): void
    {
        foreach (self::sourceFiles() as $path => $code) {
            self::assertDoesNotMatchRegularExpression(
                '/DELETE\s+FROM\s+puzzle_solving_time\b|->delete\(\s*PuzzleSolvingTime::class/i',
                $code,
                "{$path} deletes solving times by SQL - they would skip the graveyard and the tombstones",
            );
        }
    }

    public function testEveryDeletionGivesBackTheXpAndReChecksTheAchievements(): void
    {
        $offending = [];
        $stale = self::DELETES_WITHOUT_PROGRESSION;

        foreach (self::sourceFiles() as $path => $code) {
            if (preg_match(self::REPOSITORY_DELETE_CALL, $code) !== 1) {
                continue;
            }

            if (array_key_exists($path, self::DELETES_WITHOUT_PROGRESSION)) {
                unset($stale[$path]);
                continue;
            }

            $missing = self::missingProgressionMessages($code);

            if ($missing !== []) {
                $offending[] = $path . ' (missing: ' . implode(', ', $missing) . ')';
            }
        }

        self::assertSame([], $offending, 'These files delete results without giving back their XP / re-checking achievements. Queue CompensateXpForDeletedSolve (id, puzzle id and memberPlayerIds() read before the delete) and RecalculateBadgesForPlayer per member, like DeletePuzzleSolvingTimeHandler - or list the file with why it needs none');
        self::assertSame([], array_keys($stale), 'These files no longer delete results - remove them from the list');
    }

    public function testTheDeletionPatternFindsTheRepositoryDeleteAndNothingElse(): void
    {
        self::assertMatchesRegularExpression(self::REPOSITORY_DELETE_CALL, '$this->solvingTimeRepository->delete($time, SolvingTimeDeletedVia::Web);');
        self::assertMatchesRegularExpression(self::REPOSITORY_DELETE_CALL, "\$this->repository->delete(\n    \$time,\n    \$message->via,\n);");
        self::assertDoesNotMatchRegularExpression(self::REPOSITORY_DELETE_CALL, '$this->importedResultRepository->delete($imported);');
        self::assertDoesNotMatchRegularExpression(self::REPOSITORY_DELETE_CALL, '$this->repository->delete($a); $via = SolvingTimeDeletedVia::Web;');

        self::assertSame(['RecalculateBadgesForPlayer'], self::missingProgressionMessages('new CompensateXpForDeletedSolve($id, $puzzleId, $members)'));
    }

    /**
     * @return list<string>
     */
    private static function missingProgressionMessages(string $code): array
    {
        return array_values(array_filter(
            ['CompensateXpForDeletedSolve', 'RecalculateBadgesForPlayer'],
            static fn (string $message): bool => str_contains($code, 'new ' . $message . '(') === false,
        ));
    }

    /**
     * @return iterable<string, string>
     */
    private static function sourceFiles(): iterable
    {
        $root = dirname(__DIR__);
        $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root . '/src'));

        /** @var SplFileInfo $file */
        foreach ($iterator as $file) {
            if ($file->getExtension() !== 'php') {
                continue;
            }

            yield substr($file->getPathname(), strlen($root) + 1) => (string) file_get_contents($file->getPathname());
        }
    }
}
