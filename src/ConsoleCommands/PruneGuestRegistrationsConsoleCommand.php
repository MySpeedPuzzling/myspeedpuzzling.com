<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\ConsoleCommands;

use SpeedPuzzling\Web\Message\PruneGuestRegistrations;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\HandledStamp;

/**
 * Hourly (docs/features/competitions-management/registration.md "Without an account"). Safe to run any time and again.
 */
#[AsCommand(
    name: 'myspeedpuzzling:prune-guest-registrations',
    description: 'Deletes registrations without an account nobody confirmed within 24 hours',
)]
final class PruneGuestRegistrationsConsoleCommand extends Command
{
    public function __construct(
        private readonly MessageBusInterface $messageBus,
    ) {
        parent::__construct();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $envelope = $this->messageBus->dispatch(new PruneGuestRegistrations());

        /** @var HandledStamp $handledStamp */
        $handledStamp = $envelope->last(HandledStamp::class);
        /** @var int $deleted */
        $deleted = $handledStamp->getResult();

        (new SymfonyStyle($input, $output))->success(sprintf('Deleted %d unconfirmed registrations without an account.', $deleted));

        return Command::SUCCESS;
    }
}
