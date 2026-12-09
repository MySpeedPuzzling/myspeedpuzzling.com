<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\ConsoleCommands;

use SpeedPuzzling\Web\Message\PruneDeletedResultComments;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * Daily on lily (a crontab line for the deploy) - docs/features/home-feed/phase-4-comments.md D-retention: deleted
 * comments keep their text 30 days for moderation only.
 */
#[AsCommand(
    name: 'myspeedpuzzling:prune-deleted-comments',
    description: 'Erase the text of result comments deleted more than 30 days ago',
)]
final class PruneDeletedResultCommentsConsoleCommand extends Command
{
    public function __construct(
        private readonly MessageBusInterface $messageBus,
    ) {
        parent::__construct();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $this->messageBus->dispatch(new PruneDeletedResultComments());

        (new SymfonyStyle($input, $output))->success('Deleted comments older than 30 days erased.');

        return Command::SUCCESS;
    }
}
