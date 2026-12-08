<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\ConsoleCommands;

use Doctrine\Persistence\ManagerRegistry;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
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
use Throwable;

/**
 * Warms "Puzzled" recaps up (docs/features/puzzled-2026.md): the community snapshot, then one player (--player=CODE)
 * or everybody with a solve in the year. Dispatches the same messages a page does - each computes only while stale.
 * A player whose recap fails is logged (warning) and skipped - the others go on; the run then ends as a failure.
 * Not scheduled.
 */
#[AsCommand('myspeedpuzzling:puzzled:compute', 'Compute stale Puzzled recaps of a year (community + players)')]
final class ComputePuzzledRecapsConsoleCommand extends Command
{
    private const int CLEAR_EVERY = 200;

    public function __construct(
        readonly private MessageBusInterface $messageBus,
        readonly private PlayerRepository $playerRepository,
        readonly private GetYearRecapCommunityFacts $getYearRecapCommunityFacts,
        readonly private ClockInterface $clock,
        readonly private ManagerRegistry $doctrine,
        readonly private LoggerInterface $logger,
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
        $failed = 0;

        foreach ($playerIds as $index => $playerId) {
            try {
                $this->messageBus->dispatch(new ComputePlayerYearRecap($playerId, $year));
            } catch (Throwable $exception) {
                // Throwable: a handler's failure comes wrapped (HandlerFailedException), a failed flush or commit of
                // the bus's doctrine_transaction comes raw - either way only this player is skipped
                $failed++;
                $this->logger->warning('Puzzled recap of a player could not be computed', [
                    'exception' => $exception,
                    'playerId' => $playerId,
                    'year' => $year,
                ]);
                // A failed flush closes the entity manager - the next player needs a fresh one
                $this->doctrine->resetManager();
            }

            if (($index + 1) % self::CLEAR_EVERY === 0) {
                $this->doctrine->getManager()->clear();
            }

            $progress->advance();
        }

        $progress->finish();
        $io->newLine();

        if ($failed > 0) {
            $io->warning(sprintf('Puzzled %d: community and %d players checked, %d failed (logged).', $year, count($playerIds), $failed));

            return self::FAILURE;
        }

        $io->success(sprintf('Puzzled %d: community and %d players checked.', $year, count($playerIds)));

        return self::SUCCESS;
    }
}
