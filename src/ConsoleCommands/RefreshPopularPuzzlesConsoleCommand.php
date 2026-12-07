<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\ConsoleCommands;

use SpeedPuzzling\Web\Message\RefreshPopularPuzzles;
use SpeedPuzzling\Web\Services\PopularPuzzles;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\HandledStamp;

/**
 * Every 10 minutes (cron, an offset minute): docs/features/puzzle-overview/popular-puzzles.md "Caching and performance".
 * Prints the time of each payload and statement (the cold cost - every run computes) and of one read as the page does
 * it afterwards (the warm cost: cache hit + read-time guard).
 */
#[AsCommand(
    name: 'myspeedpuzzling:refresh-popular-puzzles',
    description: 'Recompute the puzzle database\'s "popular now" rankings and strips and overwrite their cache entries',
)]
final class RefreshPopularPuzzlesConsoleCommand extends Command
{
    public function __construct(
        private readonly MessageBusInterface $messageBus,
        private readonly PopularPuzzles $popularPuzzles,
    ) {
        parent::__construct();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);

        $refreshStarted = hrtime(true);
        $envelope = $this->messageBus->dispatch(new RefreshPopularPuzzles());
        $refreshMilliseconds = (hrtime(true) - $refreshStarted) / 1_000_000;

        /** @var HandledStamp $handledStamp */
        $handledStamp = $envelope->last(HandledStamp::class);
        /** @var array{payloads: array<string, float>, statements: array<string, float>, saved: bool} $result */
        $result = $handledStamp->getResult();

        $started = hrtime(true);
        $view = $this->popularPuzzles->view();
        $warmMilliseconds = (hrtime(true) - $started) / 1_000_000;

        $rows = [];

        foreach ($result['payloads'] as $key => $milliseconds) {
            $rows[] = ['payload', $key, sprintf('%.1f', $milliseconds)];
        }

        foreach ($result['statements'] as $label => $milliseconds) {
            $rows[] = ['statement', $label, sprintf('%.1f', $milliseconds)];
        }

        $rows[] = ['read', sprintf('default view, warm (shows %s: %d rows)', $view->window->value, $view->list?->count() ?? 0), sprintf('%.1f', $warmMilliseconds)];

        $io->table(['what', 'name', 'ms'], $rows);

        if ($result['saved'] === false) {
            $io->error('An entry could not be saved - the old one stays until it expires.');

            return Command::FAILURE;
        }

        $io->success(sprintf('Popular puzzles refreshed in %.0f ms.', $refreshMilliseconds));

        return Command::SUCCESS;
    }
}
