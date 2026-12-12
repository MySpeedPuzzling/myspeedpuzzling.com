<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\ConsoleCommands;

use Doctrine\Persistence\ManagerRegistry;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use SpeedPuzzling\Web\Message\ReleaseHiddenResult;
use SpeedPuzzling\Web\Query\GetDueHiddenResults;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Messenger\MessageBusInterface;
use Throwable;

/**
 * The safety net of hidden results (docs/features/hidden-results.md §5) - cron every 15 minutes: every waiting row
 * whose moment has come is shown (a round moved earlier, a lost delayed message). The delayed message is the precise
 * path; this one is at most 15 minutes late. One failure never stops the others.
 */
#[AsCommand('myspeedpuzzling:release-hidden-results', 'Show every hidden result whose moment has come')]
final class ReleaseHiddenResultsConsoleCommand extends Command
{
    public function __construct(
        readonly private GetDueHiddenResults $getDueHiddenResults,
        readonly private MessageBusInterface $messageBus,
        readonly private ManagerRegistry $doctrine,
        readonly private ClockInterface $clock,
        readonly private LoggerInterface $logger,
    ) {
        parent::__construct();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $ids = $this->getDueHiddenResults->ids($this->clock->now());
        $failed = 0;

        foreach ($ids as $id) {
            try {
                $this->messageBus->dispatch(new ReleaseHiddenResult($id));
            } catch (Throwable $exception) {
                $failed++;
                $this->logger->warning('A due hidden result could not be shown by the safety net', [
                    'hidden_result_id' => $id,
                    'exception' => $exception,
                ]);
                // A failed flush closes the entity manager - the next row needs a fresh one
                $this->doctrine->resetManager();
            }

            $this->doctrine->getManager()->clear();
        }

        $output->writeln(sprintf('%d due, %d failed', count($ids), $failed));

        return self::SUCCESS;
    }
}
