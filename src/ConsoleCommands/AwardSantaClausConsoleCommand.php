<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\ConsoleCommands;

use SpeedPuzzling\Web\Message\AwardSantaClaus;
use SpeedPuzzling\Web\Query\GetGiftVoucherPurchasesOfBuyers;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * One-off after the release of Santa Claus (docs/features/badges.md "Santa Claus"): every gift voucher purchase made
 * before it existed goes through the live rule. Safe to re-run - a holder gets nothing twice, a purchase outside
 * December nothing at all.
 */
#[AsCommand(
    name: 'myspeedpuzzling:award-santa-claus',
    description: 'Give Santa Claus to the buyers of every past gift voucher purchase that earns it.',
)]
final class AwardSantaClausConsoleCommand extends Command
{
    public function __construct(
        readonly private GetGiftVoucherPurchasesOfBuyers $getGiftVoucherPurchasesOfBuyers,
        readonly private MessageBusInterface $messageBus,
    ) {
        parent::__construct();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $ids = $this->getGiftVoucherPurchasesOfBuyers->ids();

        foreach ($ids as $purchaseId) {
            $this->messageBus->dispatch(new AwardSantaClaus($purchaseId));
        }

        $io->success(sprintf('%d gift voucher purchases checked.', count($ids)));

        return self::SUCCESS;
    }
}
