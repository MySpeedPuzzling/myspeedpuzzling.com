<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\ConsoleCommands;

use PHPUnit\Framework\TestCase;
use RuntimeException;
use SpeedPuzzling\Web\ConsoleCommands\SendRemindersConsoleCommand;
use SpeedPuzzling\Web\Message\RemindOfRunningStopwatches;
use SpeedPuzzling\Web\Message\SendEventReminders;
use SpeedPuzzling\Web\Message\TellEventChanges;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\HandledStamp;

/**
 * The order (docs/features/event-changed.md "When something is wrong"): the changes after the reminders, whose words they do not
 * repeat, and last, so that their failure keeps no reminder back
 */
final class SendRemindersConsoleCommandTest extends TestCase
{
    public function testAFailureOfTheChangesKeepsNoReminderBack(): void
    {
        $bus = new class () implements MessageBusInterface {
            /** @var list<class-string> */
            public array $sent = [];

            public function dispatch(object $message, array $stamps = []): Envelope
            {
                $this->sent[] = $message::class;

                if ($message instanceof TellEventChanges) {
                    throw new RuntimeException('One odd row');
                }

                return new Envelope($message, [new HandledStamp(1, 'handler')]);
            }
        };

        try {
            new CommandTester(new SendRemindersConsoleCommand($bus))->execute([]);
            self::fail('The run says that it failed');
        } catch (RuntimeException $exception) {
            self::assertSame('One odd row', $exception->getMessage());
        }

        self::assertSame([SendEventReminders::class, RemindOfRunningStopwatches::class, TellEventChanges::class], $bus->sent);
    }
}
