<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\ConsoleCommands;

use SpeedPuzzling\Web\Message\BackfillPuzzleEmbeddings;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\HandledStamp;

/**
 * Fills or repairs puzzle_embedding from the stored SigLIP 2 analyses (BackfillPuzzleEmbeddingsHandler) - safe to run
 * again any time, it writes only what is out of step.
 */
#[AsCommand(
    name: 'myspeedpuzzling:backfill-puzzle-embeddings',
    description: 'Fill or repair puzzle_embedding (pgvector) from the stored SigLIP 2 analyses',
)]
final class BackfillPuzzleEmbeddingsConsoleCommand extends Command
{
    public function __construct(
        private readonly MessageBusInterface $messageBus,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addOption('batch-size', 'b', InputOption::VALUE_REQUIRED, 'Puzzles per transaction', (string) BackfillPuzzleEmbeddings::DEFAULT_BATCH_SIZE);
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $batchSize = $input->getOption('batch-size');
        assert(is_string($batchSize));

        if (!ctype_digit($batchSize) || (int) $batchSize < 1) {
            $io->error('--batch-size must be a positive number.');

            return Command::INVALID;
        }

        $synced = $this->messageBus->dispatch(new BackfillPuzzleEmbeddings((int) $batchSize))
            ->last(HandledStamp::class)
            ?->getResult();

        $io->success(sprintf('Synced %d puzzle embeddings.', is_int($synced) ? $synced : 0));

        return Command::SUCCESS;
    }
}
