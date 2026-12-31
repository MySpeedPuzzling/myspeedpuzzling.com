<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\ConsoleCommands;

use Doctrine\Persistence\ManagerRegistry;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use SpeedPuzzling\Web\ConsoleCommands\SendRemindersConsoleCommand;
use SpeedPuzzling\Web\Message\RemindOfRunningStopwatches;
use SpeedPuzzling\Web\Message\SendEventReminders;
use SpeedPuzzling\Web\Message\TellEventChanges;
use SpeedPuzzling\Web\Message\TellMonthReady;
use SpeedPuzzling\Web\Message\TellWishlistOffers;
use SpeedPuzzling\Web\Message\TellYearAgo;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\HandledStamp;

/**
 * The order (docs/features/event-changed.md "When something is wrong"): the changes after the reminders, whose words they do not
 * repeat. One that fails keeps no other back, and the run says so
 */
final class SendRemindersConsoleCommandTest extends TestCase
{
    public function testOneThatFailsKeepsNoOtherBack(): void
    {
        $bus = new class () implements MessageBusInterface {
            /** @var list<class-string> */
            public array $sent = [];

            public function dispatch(object $message, array $stamps = []): Envelope
            {
                $this->sent[] = $message::class;

                if ($message instanceof SendEventReminders || $message instanceof TellWishlistOffers) {
                    throw new RuntimeException('One odd row of ' . $message::class);
                }

                return new Envelope($message, [new HandledStamp(1, 'handler')]);
            }
        };

        // Each failure closed the entity manager
        $doctrine = $this->createMock(ManagerRegistry::class);
        $doctrine->expects(self::exactly(2))->method('resetManager');
        $tester = new CommandTester(new SendRemindersConsoleCommand($bus, $doctrine));

        try {
            $tester->execute([]);
            self::fail('The run says that it failed');
        } catch (RuntimeException $exception) {
            self::assertSame('One odd row of ' . SendEventReminders::class, $exception->getMessage(), 'the first one');
        }

        self::assertSame([SendEventReminders::class, RemindOfRunningStopwatches::class, TellWishlistOffers::class, TellMonthReady::class, TellYearAgo::class, TellEventChanges::class], $bus->sent);
        self::assertStringContainsString("1 reminders of stopwatches\nFailed: told of offers from their wishlist\n1 told that their month is ready\n1 reminded of a puzzle a year ago\n1 told of a change", $tester->getDisplay());
    }
}
