<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\ConsoleCommands;

use SpeedPuzzling\Web\Message\MarkImportedResultUnboxed;
use SpeedPuzzling\Web\Value\DataImport\MarkUnboxedOutcome;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\HandledStamp;

#[AsCommand(
    name: 'myspeedpuzzling:mark-imported-results-unboxed',
    description: 'Mark the named imported results as solved without the box, as their rows say - only looks without --save',
)]
final class MarkImportedResultsUnboxedCommand extends Command
{
    public function __construct(
        private readonly MessageBusInterface $messageBus,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addArgument('solvingTimeIds', InputArgument::REQUIRED | InputArgument::IS_ARRAY, 'The ids of the results');
        $this->addOption('save', null, InputOption::VALUE_NONE, 'Change them - without it nothing is written');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        /** @var list<string> $solvingTimeIds */
        $solvingTimeIds = $input->getArgument('solvingTimeIds');
        $counts = [];

        // Each in its own transaction: what is done stays done, and a second run answers `already_unboxed`
        foreach ($solvingTimeIds as $solvingTimeId) {
            /** @var HandledStamp $handled */
            $handled = $this->messageBus->dispatch(new MarkImportedResultUnboxed($solvingTimeId, dryRun: $input->getOption('save') !== true))->last(HandledStamp::class);
            /** @var MarkUnboxedOutcome $outcome */
            $outcome = $handled->getResult();
            $output->writeln($solvingTimeId . ' ' . $outcome->value);
            $counts[$outcome->value] = ($counts[$outcome->value] ?? 0) + 1;
        }

        foreach ($counts as $outcome => $count) {
            $output->writeln(sprintf('%s: %d', $outcome, $count));
        }

        return Command::SUCCESS;
    }
}
