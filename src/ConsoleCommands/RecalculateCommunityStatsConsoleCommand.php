<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\ConsoleCommands;

use SpeedPuzzling\Web\Message\RecalculateCommunityStats;
use SpeedPuzzling\Web\Message\RefreshCommunityPeopleLists;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\HandledStamp;

#[AsCommand(
    name: 'myspeedpuzzling:recalculate-community-stats',
    description: 'Rebuild the Players page numbers (community_player_stats, community_scope_stats) and detect player moments',
)]
final class RecalculateCommunityStatsConsoleCommand extends Command
{
    public function __construct(
        private readonly MessageBusInterface $messageBus,
    ) {
        parent::__construct();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $started = microtime(true);

        $envelope = $this->messageBus->dispatch(new RecalculateCommunityStats());

        /** @var HandledStamp $handledStamp */
        $handledStamp = $envelope->last(HandledStamp::class);
        /** @var array{players: int, scopes: int, moments_detected: int, moments_written: int, moments_removed: int} $result */
        $result = $handledStamp->getResult();

        // After the run committed (its own handler transaction): the Community page's person lists of the new numbers
        $refreshEnvelope = $this->messageBus->dispatch(new RefreshCommunityPeopleLists());
        /** @var HandledStamp $refreshStamp */
        $refreshStamp = $refreshEnvelope->last(HandledStamp::class);
        /** @var int $scopesRefreshed */
        $scopesRefreshed = $refreshStamp->getResult();

        $io->success(sprintf(
            'Community stats rebuilt in %.2f s: %d player rows changed, %d scopes; moments: %d detected, %d written, %d removed; person lists of %d scopes cached.',
            microtime(true) - $started,
            $result['players'],
            $result['scopes'],
            $result['moments_detected'],
            $result['moments_written'],
            $result['moments_removed'],
            $scopesRefreshed,
        ));

        return Command::SUCCESS;
    }
}
