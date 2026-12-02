<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\ConsoleCommands;

use SpeedPuzzling\Web\Message\ReconcileStoreSubscriptions;
use SpeedPuzzling\Web\Value\StoreReconcileReport;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\HandledStamp;

/**
 * In-app store billing reconcile (H §12.7) - a lily.srv cron row, daily (hourly in the first weeks after launch):
 * `myspeedpuzzling:store:reconcile`. A store outage is not a failed run: the subscriptions it could not read are
 * retried by the next run and summed into one warning.
 */
#[AsCommand(
    name: 'myspeedpuzzling:store:reconcile',
    description: 'Read the store subscriptions that may have changed without a notification again, catch up on Apple\'s notification history',
)]
final class ReconcileStoreSubscriptionsConsoleCommand extends Command
{
    public function __construct(
        private readonly MessageBusInterface $messageBus,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addOption('history-hours', null, InputOption::VALUE_REQUIRED, 'How far back Apple\'s notification history is read', '48');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $hoursOption = $input->getOption('history-hours');
        $hours = is_numeric($hoursOption) ? (int) $hoursOption : 48;

        $report = $this->messageBus
            ->dispatch(new ReconcileStoreSubscriptions(historyHours: $hours))
            ->last(HandledStamp::class)
            ?->getResult();
        assert($report instanceof StoreReconcileReport);

        $io->success(sprintf(
            'Synced %d, failed %d; App Store history %s, %d caught up; warnings: %d unacknowledged, %d unmapped, %d pending.',
            $report->synced,
            $report->syncFailed,
            $report->historyRead ? 'read' : 'not read',
            $report->historyCaughtUp,
            $report->unacknowledged,
            $report->unmapped,
            $report->pending,
        ));

        return Command::SUCCESS;
    }
}
