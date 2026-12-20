<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use Doctrine\DBAL\Connection;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Message\ForgetOnlineTimelapseVideos;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler]
readonly final class ForgetOnlineTimelapseVideosHandler
{
    public function __construct(
        private Connection $database,
    ) {
    }

    public function __invoke(ForgetOnlineTimelapseVideos $message): void
    {
        if (!Uuid::isValid($message->participantId)) {
            return;
        }

        // The bulk exception to "no native SQL in handlers" (CLAUDE.md, like ForgetOnlineMediaHandler): the few rows of
        // one person's entries, nothing reads them any more - one statement instead of loading each
        // A consumer on the new image before the web container migrated (one deploy): no table, nothing to forget yet -
        // asked first, a failed statement would abort the transaction
        $tableExists = $this->database->fetchOne("SELECT (to_regclass('online_timelapse_video') IS NOT NULL)::int");

        if (!is_numeric($tableExists) || (int) $tableExists !== 1) {
            return;
        }

        $this->deleteRows($message->participantId, $message->keepAdvance);
    }

    private function deleteRows(string $participantId, bool $keepAdvance): void
    {
        $this->database->executeStatement(
            'DELETE FROM online_timelapse_video
             WHERE online_entry_id IN (
                 SELECT oe.id
                 FROM online_entry oe
                 INNER JOIN competition_participant_round cpr ON cpr.id = oe.entry_id
                 WHERE cpr.participant_id = :participant
             )' . ($keepAdvance ? ' AND advance_run_id IS NULL' : ''),
            ['participant' => strtolower($participantId)],
        );
    }
}
