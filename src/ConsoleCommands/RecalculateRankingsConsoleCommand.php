<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\ConsoleCommands;

use SpeedPuzzling\Web\Message\RecalculateRanking;
use SpeedPuzzling\Web\Query\GetRankingRounds;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * The nightly check of the rankings over time (docs/features/leagues/ranking.md "Nightly check"): every ranking counts its
 * rounds again in the background; a line that is right already is left alone.
 */
#[AsCommand(
    name: 'myspeedpuzzling:recalculate-rankings',
    description: 'Compare every ranking over time with the official results it is made of and put differences right',
)]
final class RecalculateRankingsConsoleCommand extends Command
{
    public function __construct(
        private readonly GetRankingRounds $getRankingRounds,
        private readonly MessageBusInterface $messageBus,
    ) {
        parent::__construct();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $rankings = $this->getRankingRounds->allRankings();

        foreach ($rankings as $leagueId) {
            $this->messageBus->dispatch(new RecalculateRanking($leagueId));
        }

        (new SymfonyStyle($input, $output))->success(sprintf('%d rankings queued.', count($rankings)));

        return Command::SUCCESS;
    }
}
