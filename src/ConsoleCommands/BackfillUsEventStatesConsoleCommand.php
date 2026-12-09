<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\ConsoleCommands;

use SpeedPuzzling\Web\Message\SetEventSubdivision;
use SpeedPuzzling\Web\Query\GetUsEventsWithoutState;
use SpeedPuzzling\Web\Value\UsStateFromLocation;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * docs/features/us-states.md "Backfill" - a dry run by default: lists what it would set and what it skips; --apply
 * dispatches one SetEventSubdivision per unambiguous match
 */
#[AsCommand('myspeedpuzzling:backfill-us-event-states', 'Set the US state of US events and series whose location ends with ", WI" / ", Wisconsin" (dry run unless --apply)')]
final class BackfillUsEventStatesConsoleCommand extends Command
{
    public function __construct(
        readonly private GetUsEventsWithoutState $getUsEventsWithoutState,
        readonly private MessageBusInterface $messageBus,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addOption('apply', null, InputOption::VALUE_NONE, 'Set the states (without it, only list them)');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $apply = $input->getOption('apply') === true;
        $matches = [];
        $skipped = [];

        foreach ($this->getUsEventsWithoutState->all() as $event) {
            $state = UsStateFromLocation::parse($event['location']);

            if ($state === null) {
                $skipped[] = [$event['kind'], $event['id'], $event['name'], $event['location'] ?? '(no location)'];

                continue;
            }

            $matches[] = [$event['kind'], $event['id'], $event['name'], $event['location'] ?? '', $state->value];

            if ($apply) {
                $this->messageBus->dispatch(new SetEventSubdivision($event['kind'], $event['id'], $state->value));
            }
        }

        $io->section('Matched');
        $io->table(['Kind', 'Id', 'Name', 'Location', 'State'], $matches);
        $io->section('Skipped - fill in by hand');
        $io->table(['Kind', 'Id', 'Name', 'Location'], $skipped);

        if ($apply) {
            $io->success(sprintf('%d states set, %d skipped.', count($matches), count($skipped)));
        } else {
            $io->note(sprintf('Dry run: %d would be set, %d skipped. Run with --apply to set them.', count($matches), count($skipped)));
        }

        return self::SUCCESS;
    }
}
