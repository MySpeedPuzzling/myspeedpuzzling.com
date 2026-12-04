<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\ConsoleCommands;

use SpeedPuzzling\Web\Message\ReconcileStoreSubscriptions;
use SpeedPuzzling\Web\Value\StoreKind;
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
 * retried by the next run and summed into one warning. `--store=google_play` (repeatable) runs it for some stores only -
 * Google Play while the App Store is paused (billing-runbook.md "Cron"); an unknown store fails the run, so a typo in the
 * cron row never falls back to every store.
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
        $this->addOption(
            'store',
            null,
            InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY,
            sprintf('Only this store (%s) - repeatable; every store when omitted', implode(', ', array_map(static fn (StoreKind $store): string => $store->value, StoreKind::cases()))),
            [],
        );
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $hoursOption = $input->getOption('history-hours');
        $hours = is_numeric($hoursOption) ? (int) $hoursOption : 48;

        $stores = [];
        /** @var list<string> $storeOptions */
        $storeOptions = $input->getOption('store');

        foreach ($storeOptions as $storeOption) {
            $store = StoreKind::tryFrom(trim($storeOption));

            if ($store === null) {
                $io->error(sprintf('Unknown store "%s" - use %s.', $storeOption, implode(' or ', array_map(static fn (StoreKind $kind): string => $kind->value, StoreKind::cases()))));

                return Command::INVALID;
            }

            $stores[] = $store;
        }

        $message = new ReconcileStoreSubscriptions(historyHours: $hours, stores: $stores);
        $report = $this->messageBus
            ->dispatch($message)
            ->last(HandledStamp::class)
            ?->getResult();
        assert($report instanceof StoreReconcileReport);

        $io->success(sprintf(
            '%s: synced %d, failed %d; App Store history %s, %d caught up; warnings: %d unacknowledged, %d unmapped, %d pending.',
            implode(' + ', array_map(static fn (StoreKind $store): string => $store->brandName(), $message->stores)),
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
