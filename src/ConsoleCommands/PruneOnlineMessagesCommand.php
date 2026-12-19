<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\ConsoleCommands;

use SpeedPuzzling\Web\Message\EscalateOnlineMessageReports;
use SpeedPuzzling\Web\Message\PruneOnlineMessages;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\HandledStamp;

#[AsCommand(
    name: 'myspeedpuzzling:prune-online-messages',
    description: 'Delete the online rounds\' messages (to the hosts, the hosts\' own, the lounge chat) and the lounge\'s moderation log older than the given number of days; hand guests\' unanswered lounge reports to the admins',
)]
final class PruneOnlineMessagesCommand extends Command
{
    public function __construct(
        private readonly MessageBusInterface $messageBus,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addArgument('days', InputArgument::OPTIONAL, 'Delete messages that arrived more than this many days ago', '30');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);

        /** @var string $daysArgument */
        $daysArgument = $input->getArgument('days');
        $days = (int) $daysArgument;

        if ($days < 1) {
            $io->error('Days must be a positive integer.');

            return Command::FAILURE;
        }

        $deleted = $this->messageBus->dispatch(new PruneOnlineMessages($days))->last(HandledStamp::class)?->getResult();
        assert(is_int($deleted));

        $escalated = $this->messageBus->dispatch(new EscalateOnlineMessageReports())->last(HandledStamp::class)?->getResult();
        assert(is_int($escalated));

        $io->success(sprintf('Deleted %d online messages older than %d days; %d lounge reports went to the admins.', $deleted, $days, $escalated));

        return Command::SUCCESS;
    }
}
