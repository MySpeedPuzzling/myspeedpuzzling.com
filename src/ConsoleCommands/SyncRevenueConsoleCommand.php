<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\ConsoleCommands;

use SpeedPuzzling\Web\Message\SyncRevenue;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\TransportNamesStamp;

/**
 * The revenue ledger's safety net (docs/features/revenue.md "Sync"): lily cron every 10 minutes, `--full` once to read
 * the whole Stripe history. Runs here, not on the queue, so the cron's log says how it went. Safe to re-run.
 */
#[AsCommand(
    name: 'myspeedpuzzling:revenue:sync',
    description: 'Bring the revenue ledger up to date from Stripe, the stores and the Czech National Bank.',
)]
final class SyncRevenueConsoleCommand extends Command
{
    public function __construct(
        readonly private MessageBusInterface $messageBus,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addOption('full', null, InputOption::VALUE_NONE, 'Read every Stripe payment since the start, not only the new ones');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $this->messageBus->dispatch(new SyncRevenue(full: $input->getOption('full') === true), [new TransportNamesStamp(['sync'])]);

        (new SymfonyStyle($input, $output))->success('Revenue ledger synced.');

        return self::SUCCESS;
    }
}
