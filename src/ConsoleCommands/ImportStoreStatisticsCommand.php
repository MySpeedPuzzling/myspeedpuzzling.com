<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\ConsoleCommands;

use SpeedPuzzling\Web\Message\ImportStoreStatistics;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\HandledStamp;

#[AsCommand(
    name: 'myspeedpuzzling:import-store-statistics',
    description: 'Reads the last days of installs, uninstalls, page views and campaigns from the App Store and Google Play',
)]
final class ImportStoreStatisticsCommand extends Command
{
    public function __construct(
        private readonly MessageBusInterface $messageBus,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addOption('days', null, InputOption::VALUE_REQUIRED, 'How many days back (Apple keeps its reports 35 days)', '10');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $days = $input->getOption('days');

        if (!is_numeric($days) || (int) $days < 1 || (int) $days > 400) {
            $io->error('--days is a number from 1 to 400.');

            return Command::INVALID;
        }

        /** @var array<string, null|int> $read */
        $read = $this->messageBus->dispatch(new ImportStoreStatistics((int) $days))->last(HandledStamp::class)?->getResult() ?? [];

        foreach ($read as $app => $numbers) {
            $io->writeln(sprintf('%s: %s', $app, $numbers === null ? 'not configured' : $numbers . ' numbers'));
        }

        return Command::SUCCESS;
    }
}
