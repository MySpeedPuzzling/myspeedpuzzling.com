<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\MessageHandler;

use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use SpeedPuzzling\Web\Message\ChangeOnlineStageSettings;
use SpeedPuzzling\Web\Services\LiveVideo\LiveVideoKeys;
use SpeedPuzzling\Web\Services\OnlineRounds\OnlineAccess;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\LiveVideoTesting;
use SpeedPuzzling\Web\Tests\OnlineStage\OnlineStageScene;
use SpeedPuzzling\Web\Tests\OnlineStage\StageWatchScene;
use SpeedPuzzling\Web\Tests\TestDouble\NullMercureHub;
use SpeedPuzzling\Web\Tests\TestDouble\RealtimeKitHttpMock;
use SpeedPuzzling\Web\Value\StageSwitch;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * "Allow spectators" turned on or off (ChangeOnlineStageSettingsHandler → SpectatorsSwitched, venue-parts.md §3 "As
 * built: S"): every online round's phones hear `online.settings` (their link to "Watch the stage" comes or goes), every
 * day's pages `online.stage` (an open "Watch the stage" reads again and closes); off also empties the day's public stage
 * meeting at RealtimeKit. A change to another switch, or the same value again, tells nobody.
 */
final class SpectatorsSwitchedHandlerTest extends KernelTestCase
{
    use LiveVideoTesting;

    private const string HOST = PlayerFixture::PLAYER_ADMIN;

    private MessageBusInterface $bus;
    private NullMercureHub $hub;

    protected function setUp(): void
    {
        self::resetLiveVideoDoubles();
        $container = self::getContainer();
        $this->bus = $container->get(MessageBusInterface::class);
        $hub = $container->get(NullMercureHub::class); // @phpstan-ignore symfonyContainer.serviceNotFound
        self::assertInstanceOf(NullMercureHub::class, $hub);
        $this->hub = $hub;
        StageWatchScene::open($container, self::HOST, allowed: false);
    }

    protected function tearDown(): void
    {
        $this->restoreLiveVideo();

        parent::tearDown();
    }

    public function testTurningSpectatorsOnAndOffTellsThePagesAndEmptiesTheStageMeeting(): void
    {
        $this->hub->reset();
        $this->switch(StageSwitch::Spectators, true);
        self::assertSame(['online.settings', 'online.stage'], $this->told());
        self::assertSame([], $this->deletes(), 'on takes nobody out');

        // Nora stands on the stage: her key of the public stage meeting (a member of it - the key asks standing again)
        OnlineStageScene::standGuest(self::getContainer(), self::HOST, PlayerFixture::PLAYER_WITH_STRIPE);
        self::getContainer()->get(Connection::class)->executeStatement('UPDATE competition_participant SET online_token = :token WHERE id = :id', ['token' => 'NoraStageGuestTokenAb2', 'id' => OnlineStageScene::GUEST]);
        $access = self::getContainer()->get(OnlineAccess::class)->forToken('NoraStageGuestTokenAb2');
        $key = self::getContainer()->get(LiveVideoKeys::class)->stageGuest($access);
        self::assertSame(StageWatchScene::STAGE_ROOM, $key->room);
        $meeting = self::getContainer()->get(Connection::class)->fetchOne('SELECT provider_meeting_id FROM live_video_room WHERE scope = :scope', ['scope' => StageWatchScene::STAGE_ROOM]);
        self::assertIsString($meeting);

        // The same value again, another switch: nobody is told
        $this->hub->reset();
        $this->switch(StageSwitch::Spectators, true);
        $this->switch(StageSwitch::ScreenShare, true);
        self::assertSame([], $this->told());

        RealtimeKitHttpMock::reset();
        $this->switch(StageSwitch::Spectators, false);
        self::assertSame(['online.settings', 'online.stage'], $this->told());
        $deletes = $this->deletes();
        self::assertCount(1, $deletes, 'the guest leaves the public stage meeting');
        self::assertStringContainsString('/meetings/' . $meeting . '/participants/', $deletes[0]);
    }

    private function switch(StageSwitch $switch, bool $on): void
    {
        self::getContainer()->get(EntityManagerInterface::class)->clear();
        $this->bus->dispatch(new ChangeOnlineStageSettings(StageWatchScene::COMPETITION, self::HOST, $switch, $on));
    }

    /**
     * The message types published since the last reset, each once, in order
     *
     * @return list<string>
     */
    private function told(): array
    {
        $types = [];

        foreach ($this->hub->getPublishedUpdates() as $update) {
            $data = json_decode($update->getData(), true);

            if (is_array($data) && is_string($data['type'] ?? null) && in_array($data['type'], ['online.settings', 'online.stage'], true)) {
                $types[$data['type']] = true;
            }
        }

        return array_keys($types);
    }

    /**
     * @return list<string>
     */
    private function deletes(): array
    {
        return array_values(array_map(
            static fn (array $request): string => $request['url'],
            array_filter(RealtimeKitHttpMock::requests(), static fn (array $request): bool => $request['method'] === 'DELETE'),
        ));
    }
}
