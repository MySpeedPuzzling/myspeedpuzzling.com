<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\ConsoleCommands;

use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Exceptions\PlayerNotFound;
use SpeedPuzzling\Web\Message\ComputePlayerYearRecap;
use SpeedPuzzling\Web\Message\ComputeYearRecapCommunity;
use SpeedPuzzling\Web\Query\GetYearRecapCommunityFacts;
use SpeedPuzzling\Web\Repository\PlayerRepository;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * Warms "Puzzled" recaps up (docs/features/puzzled-2026.md): the community snapshot, then one player (--player=CODE)
 * or everybody with a solve in the year. Dispatches the same messages a page does - each computes only while stale.
 * Not scheduled.
 */
#[AsCommand('myspeedpuzzling:puzzled:compute', 'Compute stale Puzzled recaps of a year (community + players)')]
final class ComputePuzzledRecapsConsoleCommand extends Command
{
    public function __construct(
        readonly private MessageBusInterface $messageBus,
        readonly private PlayerRepository $playerRepository,
        readonly private GetYearRecapCommunityFacts $getYearRecapCommunityFacts,
        readonly private ClockInterface $clock,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addOption('year', null, InputOption::VALUE_REQUIRED, 'The year (default: this year)');
        $this->addOption('player', null, InputOption::VALUE_REQUIRED, 'Only this player (code)');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $yearOption = $input->getOption('year');
        $year = is_string($yearOption) && ctype_digit($yearOption) ? (int) $yearOption : (int) $this->clock->now()->format('Y');
        $playerCode = $input->getOption('player');

        $this->messageBus->dispatch(new ComputeYearRecapCommunity($year));

        if (is_string($playerCode) && $playerCode !== '') {
            try {
                $player = $this->playerRepository->getByCode(ltrim($playerCode, '#'));
            } catch (PlayerNotFound) {
                $io->error(sprintf('No player with the code %s.', $playerCode));

                return self::FAILURE;
            }

            $playerIds = [$player->id->toString()];
        } else {
            $playerIds = $this->getYearRecapCommunityFacts->playerIdsWithSolves($year);
        }

        $progress = $io->createProgressBar(count($playerIds));

        foreach ($playerIds as $playerId) {
            $this->messageBus->dispatch(new ComputePlayerYearRecap($playerId, $year));
            $progress->advance();
        }

        $progress->finish();
        $io->newLine();
        $io->success(sprintf('Puzzled %d: community and %d players checked.', $year, count($playerIds)));

        return self::SUCCESS;
    }
}
