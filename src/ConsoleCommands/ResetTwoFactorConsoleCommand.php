<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\ConsoleCommands;

use SpeedPuzzling\Web\Message\ResetTwoFactor;
use SpeedPuzzling\Web\Repository\UserAccountRepository;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * The way back in for an admin without their phone and without backup codes (a player's: /admin/two-factor)
 */
#[AsCommand(
    name: 'myspeedpuzzling:two-factor:reset',
    description: 'Turn off the two-factor sign-in of an account (an admin sets it up again at /admin)',
)]
final class ResetTwoFactorConsoleCommand extends Command
{
    public function __construct(
        readonly private MessageBusInterface $messageBus,
        readonly private UserAccountRepository $userAccountRepository,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addArgument('email', InputArgument::REQUIRED, 'E-mail address of the account');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);

        /** @var string $email */
        $email = $input->getArgument('email');
        $userAccount = $this->userAccountRepository->findByEmail($email);

        if ($userAccount === null) {
            $io->error('No account with this e-mail address.');

            return self::FAILURE;
        }

        $this->messageBus->dispatch(new ResetTwoFactor($userAccount->userId));
        $io->success('Two-factor sign-in reset. The next visit of /admin sets it up again.');

        return self::SUCCESS;
    }
}
