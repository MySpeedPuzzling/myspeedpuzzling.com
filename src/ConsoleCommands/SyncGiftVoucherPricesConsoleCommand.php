<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\ConsoleCommands;

use SpeedPuzzling\Web\Message\SyncGiftVoucherPrices;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\HandledStamp;

#[AsCommand(
    name: 'myspeedpuzzling:stripe:sync-gift-voucher-prices',
    description: 'Create or update the Stripe product and one-time prices of gift vouchers (manual, idempotent)',
)]
final class SyncGiftVoucherPricesConsoleCommand extends Command
{
    public function __construct(
        private readonly MessageBusInterface $messageBus,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addOption('dry-run', null, InputOption::VALUE_NONE, 'Print what would be done, change nothing in Stripe');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $dryRun = (bool) $input->getOption('dry-run');

        $envelope = $this->messageBus->dispatch(new SyncGiftVoucherPrices($dryRun));

        /** @var list<string> $report */
        $report = $envelope->last(HandledStamp::class)?->getResult() ?? [];

        $io->listing($report);

        if ($dryRun) {
            $io->note('Dry run - nothing changed in Stripe.');
        } else {
            $io->success('Gift voucher prices are in place.');
        }

        return Command::SUCCESS;
    }
}
