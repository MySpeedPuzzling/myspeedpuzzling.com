<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\ConsoleCommands;

use SpeedPuzzling\Web\Message\CheckGroupForwardParity;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\HandledStamp;

/**
 * The pair/team forward path against the replay (docs/features/puzzle-intelligence/README.md "Pair and team predictions:
 * the forward path") - read only, prints JSON. Loads every pair/team result like the daily job (prod settings:
 * `-d memory_limit=1G`).
 */
#[AsCommand(
    'myspeedpuzzling:check-group-forward-parity',
    'Compares the pair/team forward estimates with what the next daily run would store, and measures them on the most active pairs (read only).',
)]
final class CheckGroupForwardParityConsoleCommand extends Command
{
    public function __construct(
        readonly private MessageBusInterface $messageBus,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addOption('days', null, InputOption::VALUE_REQUIRED, 'Probe the line-ups with a result in the last this many days', '60');
        $this->addOption('line-ups', null, InputOption::VALUE_REQUIRED, 'At most this many of them (a fixed random sample)', '400');
        $this->addOption('population', null, InputOption::VALUE_NONE, 'Also: the most active pairs on the unsolved puzzles of their collections and wishlists, with the statement times');
        $this->addOption('population-only', null, InputOption::VALUE_NONE, 'Only the population check');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $days = $input->getOption('days');
        $lineUps = $input->getOption('line-ups');
        $populationOnly = $input->getOption('population-only') === true;

        $report = $this->messageBus->dispatch(new CheckGroupForwardParity(
            parity: !$populationOnly,
            population: $populationOnly || $input->getOption('population') === true,
            days: is_numeric($days) ? max(1, (int) $days) : 60,
            maxLineUps: is_numeric($lineUps) ? max(1, (int) $lineUps) : 400,
        ))->last(HandledStamp::class)?->getResult();

        $output->writeln((string) json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));

        return self::SUCCESS;
    }
}
