<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use Doctrine\DBAL\Connection;
use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Message\PruneDeletedResultComments;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * The daily prune of deleted comments (docs/features/home-feed/phase-4-comments.md D-retention): 30 days after a
 * delete the text is erased - a comment without live replies is removed, one with replies stays as an empty tombstone
 * ("Comment deleted"). A genuine bulk operation over rows that must not be loaded one by one (CLAUDE.md exception):
 * two set-based statements. The same for deleted questions, answers and tips about puzzles (docs/features/home-feed/
 * phase-5-puzzle-qa.md "Edits, deletes, retention" - no crontab line of their own): a question with live answers stays
 * as an empty tombstone ("Question deleted").
 */
#[AsMessageHandler]
readonly final class PruneDeletedResultCommentsHandler
{
    public const int RETENTION_DAYS = 30;

    public function __construct(
        private Connection $database,
        private ClockInterface $clock,
    ) {
    }

    public function __invoke(PruneDeletedResultComments $message): void
    {
        $before = $this->clock->now()->modify('-' . self::RETENTION_DAYS . ' days')->format('Y-m-d H:i:s');

        $this->database->executeStatement(<<<SQL
DELETE FROM result_comment c
WHERE c.deleted_at IS NOT NULL
    AND c.deleted_at < :before
    AND NOT EXISTS (SELECT 1 FROM result_comment reply WHERE reply.parent_id = c.id AND reply.deleted_at IS NULL)
SQL, ['before' => $before]);

        $this->database->executeStatement(<<<SQL
UPDATE result_comment
SET content = ''
WHERE deleted_at IS NOT NULL
    AND deleted_at < :before
    AND content <> ''
SQL, ['before' => $before]);

        $this->database->executeStatement(<<<SQL
DELETE FROM puzzle_qa_entry e
WHERE e.deleted_at IS NOT NULL
    AND e.deleted_at < :before
    AND NOT EXISTS (SELECT 1 FROM puzzle_qa_entry answer WHERE answer.question_id = e.id AND answer.deleted_at IS NULL)
SQL, ['before' => $before]);

        $this->database->executeStatement(<<<SQL
UPDATE puzzle_qa_entry
SET content = ''
WHERE deleted_at IS NOT NULL
    AND deleted_at < :before
    AND content <> ''
SQL, ['before' => $before]);
    }
}
