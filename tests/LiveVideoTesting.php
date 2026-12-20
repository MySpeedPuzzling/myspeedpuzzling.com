<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests;

use Doctrine\DBAL\Connection;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\CompetitionRound;
use SpeedPuzzling\Web\Tests\DataFixtures\OnlineRoundsFixture;
use SpeedPuzzling\Web\Tests\TestDouble\InMemoryStudioInviteSignal;
use SpeedPuzzling\Web\Tests\TestDouble\RealtimeKitHttpMock;
use SpeedPuzzling\Web\Value\LiveVideoScope;

/**
 * Live video in tests (docs/features/online-competitions/venue.md §2): .env.test turns it on with made-up REALTIMEKIT_*
 * values, RealtimeKit's REST API answers from RealtimeKitHttpMock and the studio invitation signal is in-process
 * (config/services_test.php). The Online Test Cup's round has its video off (OnlineRoundsFixture) - turnRoundVideoOn()
 * switches it on in the test's transaction.
 */
trait LiveVideoTesting
{
    /** @var false|null|string the env value before turnLiveVideoOff() - false: unset, null: not changed */
    private null|false|string $originalRealtimeKitAppId = null;

    private static function resetLiveVideoDoubles(): void
    {
        RealtimeKitHttpMock::reset();
        InMemoryStudioInviteSignal::reset();
    }

    private static function turnRoundVideoOn(Connection $connection, bool $seeEachOther = false): void
    {
        $connection->update('online_round', [
            'video_enabled' => true,
            'participants_see_each_other' => $seeEachOther,
        ], ['id' => OnlineRoundsFixture::ONLINE_ROUND_SOLO], ['video_enabled' => 'boolean', 'participants_see_each_other' => 'boolean']);
    }

    /**
     * The number a participant got with their first key of the day's hall (RealtimeKitKeys::participantKey()) - without
     * one nobody can see or hear them
     */
    private static function giveVideoNumber(Connection $connection, CompetitionRound $round, string $participantId, string $number): void
    {
        $scope = LiveVideoScope::hall($round)->value;
        $competitionId = $round->competition->id->toString();
        $roomId = $connection->fetchOne('SELECT id FROM live_video_room WHERE competition_id = :competition AND scope = :scope', ['competition' => $competitionId, 'scope' => $scope]);

        if (!is_string($roomId)) {
            $roomId = Uuid::uuid7()->toString();
            $connection->insert('live_video_room', [
                'id' => $roomId,
                'competition_id' => $competitionId,
                'scope' => $scope,
                'kind' => 'hall',
                'provider_app_id' => 'test-app',
                'provider_meeting_id' => 'meeting-' . $roomId,
                'created_at' => TestClock::now()->format('Y-m-d H:i:s'),
            ]);
        }

        $connection->insert('live_video_member', [
            'id' => Uuid::uuid7()->toString(),
            'room_id' => $roomId,
            'custom_participant_id' => $number,
            'provider_participant_id' => 'provider-' . $number,
            'role' => 'puzzler',
            'name_hash' => 'x',
            'created_at' => TestClock::now()->format('Y-m-d H:i:s'),
            'participant_id' => $participantId,
            'day' => LiveVideoScope::day($round),
        ]);
    }

    /**
     * No live video on this server (an empty REALTIMEKIT_APP_ID) - for the kernels booted from now on, until
     * restoreLiveVideo() (call it in tearDown())
     */
    private function turnLiveVideoOff(): void
    {
        if ($this->originalRealtimeKitAppId === null) {
            $original = $_ENV['REALTIMEKIT_APP_ID'] ?? false;
            $this->originalRealtimeKitAppId = is_string($original) ? $original : false;
        }

        $_ENV['REALTIMEKIT_APP_ID'] = '';
        $_SERVER['REALTIMEKIT_APP_ID'] = '';
    }

    private function restoreLiveVideo(): void
    {
        if ($this->originalRealtimeKitAppId === null) {
            return;
        }

        if ($this->originalRealtimeKitAppId === false) {
            unset($_ENV['REALTIMEKIT_APP_ID'], $_SERVER['REALTIMEKIT_APP_ID']);
        } else {
            $_ENV['REALTIMEKIT_APP_ID'] = $this->originalRealtimeKitAppId;
            $_SERVER['REALTIMEKIT_APP_ID'] = $this->originalRealtimeKitAppId;
        }

        $this->originalRealtimeKitAppId = null;
    }
}
