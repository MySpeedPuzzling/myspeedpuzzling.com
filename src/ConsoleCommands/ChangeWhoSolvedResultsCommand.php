<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\ConsoleCommands;

use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Message\ChangeWhoSolvedResults;
use SpeedPuzzling\Web\Results\MyData\WhoSolvedOutcome;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\HandledStamp;

#[AsCommand(
    name: 'myspeedpuzzling:change-who-solved',
    description: '"Who solved these?" for a player\'s results in their place - only after they said yes to it',
)]
final class ChangeWhoSolvedResultsCommand extends Command
{
    public function __construct(
        private readonly MessageBusInterface $messageBus,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addArgument('playerId', InputArgument::REQUIRED, 'Whose results they are');
        $this->addArgument('timeIds', InputArgument::REQUIRED | InputArgument::IS_ARRAY, 'The results\' ids');
        $this->addOption('with', null, InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY, 'A guest\'s name or a player\'s "#CODE" (repeat it for a team)');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        /** @var string $playerId */
        $playerId = $input->getArgument('playerId');
        /** @var list<string> $timeIds */
        $timeIds = $input->getArgument('timeIds');
        /** @var list<string> $with */
        $with = $input->getOption('with');

        foreach ([$playerId, ...$timeIds] as $id) {
            if (Uuid::isValid($id) === false) {
                $output->writeln('not_an_id ' . $id);

                return Command::INVALID;
            }
        }

        // Turning pairs into solo results is the player's own tap, never a forgotten option
        if ($with === []) {
            $output->writeln('nobody_named');

            return Command::INVALID;
        }

        $outcome = $this->messageBus
            ->dispatch(new ChangeWhoSolvedResults($playerId, $timeIds, $with))
            ->last(HandledStamp::class)
            ?->getResult();
        assert($outcome instanceof WhoSolvedOutcome);

        $output->writeln(sprintf('changed: %d', $outcome->changed()));
        $output->writeln(sprintf('already_so: %d', $outcome->alreadySo));

        foreach ($outcome->skipped as $skipped) {
            $output->writeln(sprintf('skipped: %s %s', $skipped['timeId'], $skipped['reason']->value));
        }

        return Command::SUCCESS;
    }
}
