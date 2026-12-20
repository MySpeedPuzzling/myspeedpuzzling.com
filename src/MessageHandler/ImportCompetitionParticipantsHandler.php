<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use SpeedPuzzling\Web\Message\ImportCompetitionParticipants;
use SpeedPuzzling\Web\Message\SignalOnlineEventPeopleChanged;
use SpeedPuzzling\Web\Results\ParticipantImportResult;
use SpeedPuzzling\Web\Services\CompetitionParticipantImporter;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\DispatchAfterCurrentBusStamp;

#[AsMessageHandler]
readonly final class ImportCompetitionParticipantsHandler
{
    public function __construct(
        private CompetitionParticipantImporter $importer,
        private MessageBusInterface $messageBus,
    ) {
    }

    public function __invoke(ImportCompetitionParticipants $message): ParticipantImportResult
    {
        $result = $this->importer->import($message->competitionId, $message->filePath);
        // As the import on the web (ApplyParticipantImportHandler)
        $this->messageBus->dispatch(new SignalOnlineEventPeopleChanged($message->competitionId, boardToo: true), [new DispatchAfterCurrentBusStamp()]);

        return $result;
    }
}
