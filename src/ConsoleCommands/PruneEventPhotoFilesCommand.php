<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\ConsoleCommands;

use SpeedPuzzling\Web\Message\PruneEventPhotoFiles;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\HandledStamp;

/**
 * Daily on lily.srv (docs/features/galleries.md §4.2, "As built (E2)": the cron line) - PruneEventPhotoFilesHandler
 */
#[AsCommand(
    name: 'myspeedpuzzling:prune-event-photo-files',
    description: 'Delete stored event photos (Official and Community) that no event_photo row references any more (older than a day)',
)]
final class PruneEventPhotoFilesCommand extends Command
{
    public function __construct(
        private readonly MessageBusInterface $messageBus,
    ) {
        parent::__construct();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $envelope = $this->messageBus->dispatch(new PruneEventPhotoFiles());

        /** @var HandledStamp $handledStamp */
        $handledStamp = $envelope->last(HandledStamp::class);
        /** @var int $deleted */
        $deleted = $handledStamp->getResult();

        (new SymfonyStyle($input, $output))->success("Deleted {$deleted} event photo objects nothing references.");

        return Command::SUCCESS;
    }
}
