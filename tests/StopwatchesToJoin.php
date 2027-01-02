<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests;

use Symfony\Component\Messenger\Transport\InMemory\InMemoryTransport;
use Symfony\Component\Messenger\Stamp\ReceivedStamp;
use Symfony\Component\Messenger\Envelope;
use SpeedPuzzling\Web\Message\InviteToStopwatch;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Message\ChooseStopwatchKind;
use SpeedPuzzling\Web\Message\JoinStopwatch;
use SpeedPuzzling\Web\Message\PrepareStopwatch;
use SpeedPuzzling\Web\Message\ShowStopwatchJoinCode;
use SpeedPuzzling\Web\Message\StartStopwatch;
use SpeedPuzzling\Web\Message\TapSharedStopwatch;
use SpeedPuzzling\Web\Services\StopwatchJoinCode;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleSolvingTimeFixture;
use SpeedPuzzling\Web\Value\StopwatchKind;
use SpeedPuzzling\Web\Value\StopwatchTapAction;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * Stopwatches with several people in them: a clock for each, or one clock on several phones
 */
trait StopwatchesToJoin
{
    /**
     * @param list<string> $people as in the window: "#CODE" or a name
     * @return array{string, string} its id and its code
     */
    private function stopwatchToJoin(string $ownerId, array $people = [], null|string $puzzleId = null): array
    {
        $database = self::getContainer()->get(Connection::class);
        $bus = self::getContainer()->get(MessageBusInterface::class);
        $owner = $database->fetchOne('SELECT user_id FROM player WHERE id = ?', [$ownerId]);
        self::assertIsString($owner);
        $id = Uuid::uuid7();

        $bus->dispatch(new PrepareStopwatch($id, $owner, $puzzleId, $people));
        $bus->dispatch(new ChooseStopwatchKind($id, $owner, StopwatchKind::Each));
        self::getContainer()->get(EntityManagerInterface::class)->clear();
        $bus->dispatch(new ShowStopwatchJoinCode($id, $owner));

        return [$id->toString(), $this->joinCodeOf($id->toString())];
    }

    /**
     * It runs, and everybody has their own clock
     *
     * @param list<string> $joining the players who came with the code
     * @param list<string> $guests
     */
    private function stopwatchForEach(string $ownerId, array $joining, array $guests = []): string
    {
        $database = self::getContainer()->get(Connection::class);
        $bus = self::getContainer()->get(MessageBusInterface::class);
        [$id, $code] = $this->stopwatchToJoin($ownerId, $guests);

        foreach ($joining as $playerId) {
            $user = $database->fetchOne('SELECT user_id FROM player WHERE id = ?', [$playerId]);
            self::assertIsString($user);
            $bus->dispatch(new JoinStopwatch(Uuid::fromString($id), $user, StopwatchJoinCode::hashOf($code)));
        }

        $owner = $database->fetchOne('SELECT user_id FROM player WHERE id = ?', [$ownerId]);
        self::assertIsString($owner);
        $bus->dispatch(new StartStopwatch(Uuid::fromString($id), $owner, null, 60_000));

        return $id;
    }

    /**
     * One clock on several phones (StopwatchKind::Together). The switch STOPWATCH_SAME_CLOCK has to be on for its owner
     *
     * @param list<string> $joining the players who came with the code
     * @param list<string> $people as in the window: "#CODE" or a name
     */
    private function stopwatchOnPhones(string $ownerId, array $joining, array $people = [], null|string $puzzleId = null): string
    {
        $database = self::getContainer()->get(Connection::class);
        $bus = self::getContainer()->get(MessageBusInterface::class);
        $owner = $database->fetchOne('SELECT user_id FROM player WHERE id = ?', [$ownerId]);
        self::assertIsString($owner);
        $id = Uuid::uuid7();

        $bus->dispatch(new PrepareStopwatch($id, $owner, $puzzleId, $people));
        $bus->dispatch(new ShowStopwatchJoinCode($id, $owner));

        foreach ($joining as $playerId) {
            $user = $database->fetchOne('SELECT user_id FROM player WHERE id = ?', [$playerId]);
            self::assertIsString($user);
            $bus->dispatch(new JoinStopwatch($id, $user, StopwatchJoinCode::hashOf($this->joinCodeOf($id->toString()))));
        }

        return $id->toString();
    }

    /**
     * What one of them reads about the others: the row under their clock, and the window behind it
     */
    private function othersOnTheirPace(KernelBrowser $browser, string $stopwatchId): string
    {
        $content = '';

        foreach (['stopwatch-party', 'modal-frame'] as $frame) {
            $browser->request('GET', '/en/stopwatch-party/' . $stopwatchId, server: ['HTTP_TURBO_FRAME' => $frame]);
            self::assertSame(200, $browser->getResponse()->getStatusCode());
            $content .= $browser->getResponse()->getContent();
        }

        return $content;
    }

    /**
     * Runs the invitations that wait in the queue, as the worker does
     *
     * @return int how many were asked for, whether a message went out or not
     */
    private function sendInvitations(): int
    {
        $async = self::getContainer()->get('messenger.transport.async');
        self::assertInstanceOf(InMemoryTransport::class, $async);
        $asked = array_filter(array_map(static fn (Envelope $envelope): object => $envelope->getMessage(), $async->getSent()), static fn (object $message): bool => $message instanceof InviteToStopwatch);
        $async->reset();

        foreach ($asked as $message) {
            self::getContainer()->get(EntityManagerInterface::class)->clear();
            self::getContainer()->get(MessageBusInterface::class)->dispatch($message, [new ReceivedStamp('async')]);
        }

        return count($asked);
    }

    /**
     * Somebody stops a clock several phones share and then saves its result: every page that shows who it was
     *
     * @return array<string, string> the address and what stands there
     */
    private function pagesAfterStopAndSavingBy(KernelBrowser $browser, string $playerId, string $stopwatchId): array
    {
        $database = self::getContainer()->get(Connection::class);
        $user = $database->fetchOne('SELECT user_id FROM player WHERE id = ?', [$playerId]);
        $last = $database->fetchOne('SELECT tap_id FROM stopwatch WHERE id = ?', [$stopwatchId]);
        self::assertIsString($user);
        self::getContainer()->get(MessageBusInterface::class)->dispatch(new TapSharedStopwatch(Uuid::fromString($stopwatchId), $user, Uuid::uuid7(), is_string($last) ? Uuid::fromString($last) : null, StopwatchTapAction::Stop, null, 0));
        self::assertSame([$playerId, 'paused'], $database->fetchNumeric('SELECT tapped_by_id, status FROM stopwatch WHERE id = ?', [$stopwatchId]));
        $pages = [];

        foreach (['/en/stopwatch/' . $stopwatchId, '/en/stopwatch-people/' . $stopwatchId, '/en/stopwatch?new=1'] as $address) {
            $browser->request('GET', $address);
            self::assertSame(200, $browser->getResponse()->getStatusCode(), $address);
            $pages[$address] = (string) $browser->getResponse()->getContent();
            self::assertStringContainsString($stopwatchId, $pages[$address], $address);
        }

        // Saved, seen on its page and by somebody who opens the form too late ("... saved it already")
        $database->executeStatement("UPDATE stopwatch SET status = 'finished', saved_by_id = ?, saved_time_id = ? WHERE id = ?", [$playerId, PuzzleSolvingTimeFixture::TIME_01, $stopwatchId]);

        foreach (['/en/save-stopwatch/' . $stopwatchId, '/en/stopwatch-people/' . $stopwatchId] as $address) {
            $browser->request('GET', $address);

            if ($browser->getResponse()->isRedirect()) {
                self::assertSame('/en/stopwatch/' . $stopwatchId, $browser->getResponse()->headers->get('Location'));
                $browser->followRedirect();
                self::assertStringContainsString('data-testid="stopwatch-together-saved"', (string) $browser->getResponse()->getContent());
            }

            self::assertSame(200, $browser->getResponse()->getStatusCode(), $address);
            $pages['saved: ' . $address] = (string) $browser->getResponse()->getContent();
        }

        return $pages;
    }

    private function joinCodeOf(string $stopwatchId): string
    {
        $nonce = self::getContainer()->get(Connection::class)->fetchOne('SELECT join_nonce FROM stopwatch WHERE id = ?', [$stopwatchId]);
        self::assertIsString($nonce);

        return self::getContainer()->get(StopwatchJoinCode::class)->fromNonce($nonce);
    }
}
