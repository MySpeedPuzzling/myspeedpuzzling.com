<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests;

use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Events\NotificationCreated;
use SpeedPuzzling\Web\Message\AnswerQuietNotice;
use SpeedPuzzling\Web\Message\DeliverPush;
use SpeedPuzzling\Web\MessageHandler\PushOnNotificationCreated;
use SpeedPuzzling\Web\Query\GetNotifications;
use SpeedPuzzling\Web\Results\PlayerNotification;
use SpeedPuzzling\Web\Value\NotificationType;
use SpeedPuzzling\Web\Value\PushMessage;
use SpeedPuzzling\Web\Value\QuietNotice;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\HandledStamp;
use Symfony\Component\Messenger\Transport\InMemory\InMemoryTransport;

/**
 * What a quiet notice says to `$this->reader` (docs/features/quiet-notices.md): in the bell, as its number and on the phone
 */
trait QuietNoticeTesting
{
    private function answer(QuietNotice $notice, bool $isOn): void
    {
        self::getContainer()->get(MessageBusInterface::class)->dispatch(new AnswerQuietNotice($this->reader, $notice, $isOn));
    }

    /**
     * Runs one job of send-reminders
     *
     * @return int how many were told
     */
    private function runJob(object $job): int
    {
        self::getContainer()->get(EntityManagerInterface::class)->clear();
        $handled = self::getContainer()->get(MessageBusInterface::class)->dispatch($job)->last(HandledStamp::class);
        $told = $handled?->getResult();
        self::assertIsInt($told);

        return $told;
    }

    private function later(int $hours = 0, int $minutes = 0): void
    {
        self::getContainer()->get(ClockInterface::class)->sleep($hours * 3600 + $minutes * 60);
    }

    private function read(): void
    {
        self::getContainer()->get(Connection::class)->executeStatement('UPDATE notification SET read_at = notified_at WHERE player_id = ?', [$this->reader]);
    }

    private function unread(): int
    {
        $unread = self::getContainer()->get(GetNotifications::class)->countUnreadForPlayer($this->reader);
        self::assertSame($unread, self::getContainer()->get(GetNotifications::class)->bellForReader($this->reader)->aboutYou);

        return $unread;
    }

    /**
     * @return list<string> the sentences of the bell
     */
    private function said(NotificationType $type): array
    {
        return array_map(static fn (Crawler $line): string => $line->text(), $this->lines($type));
    }

    /**
     * @return list<Crawler> each line's sentence
     */
    private function lines(NotificationType $type): array
    {
        self::getContainer()->get(RequestStack::class)->push(Request::create('/en/notifications'));
        $lines = array_filter(
            self::getContainer()->get(GetNotifications::class)->forPlayer($this->reader, 50),
            static fn (PlayerNotification $line): bool => $line->notificationType === $type,
        );

        return array_values(array_map(static function (PlayerNotification $line): Crawler {
            $row = new Crawler(self::getContainer()->get('twig')->render('notifications/_event.html.twig', ['notification' => $line, 'position' => 1, 'is_new' => false, 'social' => null]));

            return $row->filter('.ntf-sentence');
        }, $lines));
    }

    /**
     * What goes to the phone for everything created since the last time
     *
     * @return list<PushMessage>
     */
    private function pushes(): array
    {
        $async = self::getContainer()->get('messenger.transport.async');
        self::assertInstanceOf(InMemoryTransport::class, $async);
        $created = array_filter(array_map(static fn (Envelope $envelope): object => $envelope->getMessage(), $async->getSent()), static fn (object $message): bool => $message instanceof NotificationCreated);
        $async->reset();

        foreach ($created as $event) {
            self::getContainer()->get(PushOnNotificationCreated::class)($event);
        }

        $pushes = array_map(static fn (Envelope $envelope): object => $envelope->getMessage(), $async->getSent());
        $async->reset();

        return array_values(array_map(static fn (DeliverPush $push): PushMessage => $push->message, array_filter($pushes, static fn (object $message): bool => $message instanceof DeliverPush)));
    }
}
