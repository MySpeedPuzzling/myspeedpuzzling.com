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
        $this->database->executeStatement(
            'DELETE FROM online_timelapse_video
             WHERE online_entry_id IN (
                 SELECT oe.id
                 FROM online_entry oe
                 INNER JOIN competition_participant_round cpr ON cpr.id = oe.entry_id
                 WHERE cpr.participant_id = :participant
             )',
            ['participant' => strtolower($message->participantId)],
        );
    }
}
