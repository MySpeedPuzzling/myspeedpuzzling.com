<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\ResultPhotos;

use Doctrine\DBAL\Connection;
use Psr\Clock\ClockInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Results\SolvedPuzzleDetail;

/**
 * The picture a result's share card (`/result-image/{timeId}`, GetResultImage) is drawn over - docs/features/result-photos.md
 * §4 "Share card". The route is public and unauthenticated, so the card comes in two fixed variants:
 *
 * - **for whoever may edit the result** (its tracker, a member of its pair/team): the cover, else the box - the card as
 *   it always was. Their pages (the recap, the result's ☰ menu) link it with `?e=` = editorKey(): the apps' share sheet
 *   downloads the card without the web view's cookies, so the key, not the session, says who it is for;
 * - **for everybody else** (crawlers, a link passed on): the cover only while the result shows it to others
 *   (ResultPhotosVisibility::sqlShownToEveryone() - the switch on, not imported, the puzzle not hidden, nobody of it
 *   private), else the box.
 *
 * Each variant is kept and versioned by the picture it shows (ResultImageVersion), so one is never served for the other.
 */
readonly final class ResultCardPhoto
{
    public function __construct(
        private Connection $database,
        private ClockInterface $clock,
        private string $kernelSecret,
    ) {
    }

    /**
     * The stored path the card is drawn over - null when the puzzle has no image to show either (the placeholder)
     */
    public function pathFor(SolvedPuzzleDetail $time, bool $forEditor): null|string
    {
        if ($time->finishedPuzzlePhoto === null || $forEditor) {
            return $time->finishedPuzzlePhoto ?? $time->puzzleImage;
        }

        return $this->coverShownToEveryone($time->timeId) ? $time->finishedPuzzlePhoto : $time->puzzleImage;
    }

    /**
     * The `?e=` of the editors' card link - rendered only for whoever may edit the result
     */
    public function editorKey(string $timeId): string
    {
        return substr(hash_hmac('sha256', 'result-card-editor:' . strtolower($timeId), $this->kernelSecret), 0, 32);
    }

    public function isEditorKey(string $timeId, string $key): bool
    {
        return $key !== '' && hash_equals($this->editorKey($timeId), $key);
    }

    private function coverShownToEveryone(string $timeId): bool
    {
        if (Uuid::isValid($timeId) === false) {
            return false;
        }

        $shown = ResultPhotosVisibility::sqlShownToEveryone('pst', 'puzzle');

        $result = $this->database->fetchOne(<<<SQL
SELECT {$shown}
FROM puzzle_solving_time pst
INNER JOIN puzzle ON puzzle.id = pst.puzzle_id
WHERE pst.id = :timeId
SQL, [
            'timeId' => $timeId,
            'now' => $this->clock->now()->format('Y-m-d H:i:s'),
        ]);

        // PDO pgsql gives a bool; anything else read as a yes only when it plainly says so
        return in_array($result, [true, 't', 1, '1'], true);
    }
}
