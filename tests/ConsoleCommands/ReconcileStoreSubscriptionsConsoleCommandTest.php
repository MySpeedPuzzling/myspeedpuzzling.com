<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\ConsoleCommands;

use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * `myspeedpuzzling:store:reconcile --store=…` (billing-runbook.md "Cron"): the cron row runs Google Play alone while
 * the App Store is paused. What a run does is StoreReconcileTest's; here only the option.
 */
final class ReconcileStoreSubscriptionsConsoleCommandTest extends KernelTestCase
{
    public function testOneStoreOnly(): void
    {
        $tester = $this->tester();

        $tester->execute(['--store' => ['google_play']]);

        self::assertSame(Command::SUCCESS, $tester->getStatusCode());
        self::assertStringContainsString('Google Play: synced', $tester->getDisplay());
        self::assertStringNotContainsString('App Store +', $tester->getDisplay());
    }

    public function testEveryStoreWithoutTheOption(): void
    {
        $tester = $this->tester();

        $tester->execute([]);

        self::assertSame(Command::SUCCESS, $tester->getStatusCode());
        self::assertStringContainsString('App Store + Google Play: synced', $tester->getDisplay());
    }

    /**
     * A typo in the cron row must fail the run - falling back to every store would bring the paused App Store back
     */
    public function testAnUnknownStoreFailsTheRun(): void
    {
        $tester = $this->tester();

        $tester->execute(['--store' => ['google']]);

        self::assertSame(Command::INVALID, $tester->getStatusCode());
        self::assertStringContainsString('Unknown store "google"', $tester->getDisplay());
    }

    private function tester(): CommandTester
    {
        return new CommandTester(new Application(self::bootKernel())->find('myspeedpuzzling:store:reconcile'));
    }
}
