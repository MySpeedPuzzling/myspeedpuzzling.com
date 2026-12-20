<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\ConsoleCommands;

use SpeedPuzzling\Web\Message\PruneUnofficialResults;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\HandledStamp;

/**
 * Daily on lily.srv (docs/TODO.md "Online venue - unofficial results")
 */
#[AsCommand(
    name: 'myspeedpuzzling:prune-unofficial-results',
    description: 'Delete unofficial results never accepted 90 days after the round\'s window closed, keep the accepted ones without photo, note and browser key, and delete photo objects no row references',
)]
final class PruneUnofficialResultsCommand extends Command
{
    public function __construct(
        private readonly MessageBusInterface $messageBus,
    ) {
        parent::__construct();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $envelope = $this->messageBus->dispatch(new PruneUnofficialResults());

        /** @var HandledStamp $handledStamp */
        $handledStamp = $envelope->last(HandledStamp::class);
        /** @var array{rows: int, kept: int, objects: int} $pruned */
        $pruned = $handledStamp->getResult();

        (new SymfonyStyle($input, $output))->success("Deleted {$pruned['rows']} unofficial results, kept {$pruned['kept']} accepted ones without photo and note, deleted {$pruned['objects']} photo objects nothing references.");

        return Command::SUCCESS;
    }
}
