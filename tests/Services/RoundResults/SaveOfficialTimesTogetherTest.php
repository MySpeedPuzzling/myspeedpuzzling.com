<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Services\RoundResults;

use Doctrine\ORM\EntityManagerInterface;
use Doctrine\Persistence\ManagerRegistry;
use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Exceptions\OfficialTimeNotAdded;
use SpeedPuzzling\Web\Message\AddOfficialTimeToProfile;
use SpeedPuzzling\Web\Services\RoundResults\SaveOfficialTimesTogether;
use SpeedPuzzling\Web\Value\OfficialTimeChoice;
use SpeedPuzzling\Web\Value\RoundEntryRef;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Exception\HandlerFailedException;
use Symfony\Component\Messenger\MessageBusInterface;

final class SaveOfficialTimesTogetherTest extends TestCase
{
    /**
     * A fault nobody expected takes only its own row, and somebody is told; a row that changed meanwhile is no fault
     */
    public function testAFaultInOneRowStopsNoOther(): void
    {
        $choices = array_map(static fn (int $seconds): OfficialTimeChoice => new OfficialTimeChoice(
            RoundEntryRef::participantRound(Uuid::uuid7()->toString())->toString(),
            null,
            Uuid::uuid7()->toString(),
            $seconds,
            null,
        ), [1, 2, 3, 4]);

        $bus = new class implements MessageBusInterface {
            public function dispatch(object $message, array $stamps = []): Envelope
            {
                assert($message instanceof AddOfficialTimeToProfile);

                return match ($message->choice->seconds) {
                    2 => throw new HandlerFailedException(new Envelope($message), [new OfficialTimeNotAdded()]),
                    3 => throw new HandlerFailedException(new Envelope($message), [new \RuntimeException('The connection is gone')]),
                    default => new Envelope($message),
                };
            }
        };
        $logger = new class extends AbstractLogger {
            /** @var list<array{mixed, mixed}> */
            public array $logged = [];

            public function log(mixed $level, string|\Stringable $message, array $context = []): void
            {
                $this->logged[] = [$level, $context['entry'] ?? null];
            }
        };
        // Whatever a refused row left behind is thrown away before the next one is saved
        $manager = $this->createMock(EntityManagerInterface::class);
        $manager->method('isOpen')->willReturn(true);
        $manager->expects(self::exactly(2))->method('clear');
        $doctrine = $this->createStub(ManagerRegistry::class);
        $doctrine->method('getManager')->willReturn($manager);

        $saved = new SaveOfficialTimesTogether($bus, $doctrine, $logger)->save(Uuid::uuid7()->toString(), Uuid::uuid7()->toString(), $choices, []);

        self::assertSame([$choices[0]->key(), $choices[3]->key()], $saved->added);
        self::assertSame([$choices[1]->key(), $choices[2]->key()], $saved->notAdded);
        self::assertSame([['warning', $choices[2]->key()]], $logger->logged);
    }
}
