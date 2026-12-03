<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use SpeedPuzzling\Web\Message\ForgetOnlineMedia;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler]
readonly final class ForgetOnlineMediaHandler
{
    public function __construct(
        private Connection $database,
    ) {
    }

    public function __invoke(ForgetOnlineMedia $message): void
    {
        if ($message->mediaIds === []) {
            return;
        }

        // The bulk exception to "no native SQL in handlers" (CLAUDE.md, like PruneOnlineMediaHandler): up to a thousand
        // rows whose objects are gone, nothing else reads them any more - one statement instead of loading each
        $this->database->executeStatement(
            'DELETE FROM online_entry_media WHERE id IN (:ids)',
            ['ids' => $message->mediaIds],
            ['ids' => ArrayParameterType::STRING],
        );
    }
}
