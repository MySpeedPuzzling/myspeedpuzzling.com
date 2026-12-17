<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\LiveVideo;

use DateTimeImmutable;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\Competition;
use SpeedPuzzling\Web\Entity\CompetitionRound;
use SpeedPuzzling\Web\Entity\LiveVideoMember;
use SpeedPuzzling\Web\Entity\LiveVideoRoom;
use SpeedPuzzling\Web\Exceptions\RealtimeKitRequestFailed;
use SpeedPuzzling\Web\Message\ForgetLiveVideoMember;
use SpeedPuzzling\Web\Message\RecordLiveVideoHost;
use SpeedPuzzling\Web\Message\RecordLiveVideoMember;
use SpeedPuzzling\Web\Message\RecordLiveVideoMemberName;
use SpeedPuzzling\Web\Repository\LiveVideoHostRepository;
use SpeedPuzzling\Web\Repository\LiveVideoMemberRepository;
use SpeedPuzzling\Web\Value\LiveVideoIdentity;
use SpeedPuzzling\Web\Value\LiveVideoKey;
use SpeedPuzzling\Web\Value\LiveVideoProvider;
use SpeedPuzzling\Web\Value\LiveVideoRole;
use SpeedPuzzling\Web\Value\LiveVideoScope;
use SpeedPuzzling\Web\Value\RoundClock;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\HandledStamp;

/**
 * The RealtimeKit keys of the live video rooms (docs/features/online-competitions/venue.md §2.3): one participant per
 * person and room (LiveVideoMember, made on the first need under a lock), one key per device - each ask gets a key of
 * its own from the refresh endpoint. Every key expires: the round's end + KEY_AFTER_ROUND_SECONDS, at least
 * KEY_MIN_SECONDS and at most KEY_MAX_SECONDS from now (a connected page stays in after its key expired, a reconnect
 * needs a new key - venue.md §2.1). The callers checked the right to the key first (LiveVideoKeys).
 *
 * - A participant or a meeting RealtimeKit no longer knows (deleted there, another app) is forgotten here and made once
 *   more in the same request - once, so a 404 with another reason stays a failure.
 * - The name goes out again when it changed since (somebody turned their profile private) - before the key, so a key
 *   never comes with a name that may not be shown any more.
 * - Nobody waits long: an API that did not answer is not asked again for a few seconds (RealtimeKitPause).
 */
final readonly class RealtimeKitKeys
{
    public const int KEY_AFTER_ROUND_SECONDS = 3 * 3600;
    public const int KEY_MIN_SECONDS = 30 * 60;
    public const int KEY_MAX_SECONDS = 12 * 3600;
    // A round without a time limit is counted as this long
    public const int ROUND_WITHOUT_LIMIT_SECONDS = 3 * 3600;

    public function __construct(
        private LiveVideoRooms $liveVideoRooms,
        private LiveVideoMemberRepository $liveVideoMemberRepository,
        private LiveVideoHostRepository $liveVideoHostRepository,
        private RealtimeKitApi $realtimeKitApi,
        private MessageBusInterface $messageBus,
        private LiveVideoLocks $locks,
        private RealtimeKitPause $pause,
        private ClockInterface $clock,
        private LoggerInterface $logger,
    ) {
    }

    /**
     * @param list<string> $voices
     *
     * @throws RealtimeKitRequestFailed
     */
    public function key(
        CompetitionRound $round,
        LiveVideoScope $scope,
        string $identity,
        LiveVideoRole $role,
        string $name,
        array $voices,
    ): LiveVideoKey {
        $expiresOn = $this->expiryFor($round);
        $token = $this->inRoom(
            $round->competition,
            $scope,
            fn (LiveVideoRoom $room): string => $this->memberKey($room, $identity, $role, $name, $expiresOn),
        );

        return new LiveVideoKey(
            provider: LiveVideoProvider::RealtimeKit,
            token: $token,
            identity: $identity,
            room: $scope->value,
            expiresAtMs: RoundClock::milliseconds($expiresOn),
            voices: $voices,
        );
    }

    /**
     * A hidden viewer of the round's studio (the public watch page): a participant of its own every time
     *
     * @throws RealtimeKitRequestFailed
     */
    public function viewer(CompetitionRound $round): LiveVideoKey
    {
        $scope = LiveVideoScope::studio($round->id->toString());
        $expiresOn = $this->expiryFor($round);
        $identity = LiveVideoIdentity::viewer(bin2hex(random_bytes(8)));
        $token = $this->inRoom(
            $round->competition,
            $scope,
            fn (LiveVideoRoom $room): string => $this->realtimeKitApi->addParticipant($room->providerMeetingId, LiveVideoRole::Viewer->value, $identity, LiveVideoNames::VIEWER, $expiresOn)->key,
        );

        return new LiveVideoKey(
            provider: LiveVideoProvider::RealtimeKit,
            token: $token,
            identity: $identity,
            room: $scope->value,
            expiresAtMs: RoundClock::milliseconds($expiresOn),
            voices: ['*'],
        );
    }

    /**
     * The id a moderator or host of the event carries in its rooms (`h:{random}`), made the first time - one at a time:
     * the console asks for the hall and the studio at once
     *
     * @throws RealtimeKitRequestFailed
     */
    public function hostIdentity(Competition $competition, string $playerId): string
    {
        $host = $this->liveVideoHostRepository->of($competition->id->toString(), $playerId);

        if ($host !== null) {
            return LiveVideoIdentity::host($host->publicId);
        }

        $lock = $this->locks->take('hostIdentity', 'host-' . $competition->id->toString() . '-' . strtolower($playerId), LiveVideoLocks::SHORT_WAIT_TRIES);

        try {
            // Answers with the stored id when another request made it meanwhile
            /** @var string $publicId */
            $publicId = $this->messageBus->dispatch(new RecordLiveVideoHost(
                hostId: Uuid::uuid7()->toString(),
                competitionId: $competition->id->toString(),
                playerId: $playerId,
                publicId: bin2hex(random_bytes(8)),
            ))->last(HandledStamp::class)?->getResult();
        } finally {
            $lock->release();
        }

        return LiveVideoIdentity::host($publicId);
    }

    public function expiryFor(CompetitionRound $round): DateTimeImmutable
    {
        $now = $this->clock->now();
        $roundSeconds = $round->minutesLimit !== null ? $round->minutesLimit * 60 : self::ROUND_WITHOUT_LIMIT_SECONDS;
        $until = $round->startsAt->getTimestamp() + $roundSeconds + self::KEY_AFTER_ROUND_SECONDS;
        $until = max($now->getTimestamp() + self::KEY_MIN_SECONDS, min($now->getTimestamp() + self::KEY_MAX_SECONDS, $until));

        return $now->setTimestamp($until);
    }

    /**
     * The key asked for in the scope's room - once more in a new one when RealtimeKit does not know the meeting any more
     *
     * @param callable(LiveVideoRoom): string $key
     *
     * @throws RealtimeKitRequestFailed
     */
    private function inRoom(Competition $competition, LiveVideoScope $scope, callable $key): string
    {
        $this->pause->check('key', RealtimeKitPause::ANY);

        try {
            $room = $this->liveVideoRooms->roomOf($competition, $scope);

            try {
                return $key($room);
            } catch (RealtimeKitRequestFailed $e) {
                $room = $e->isNotFound() ? $this->liveVideoRooms->replace($competition, $scope, $room) : null;

                return $room === null ? throw $e : $key($room);
            }
        } catch (RealtimeKitRequestFailed $e) {
            if ($e->isUnreachable) {
                $this->pause->start(RealtimeKitPause::ANY);
            }

            throw $e;
        }
    }

    /**
     * @throws RealtimeKitRequestFailed
     */
    private function memberKey(LiveVideoRoom $room, string $identity, LiveVideoRole $role, string $name, DateTimeImmutable $expiresOn): string
    {
        $member = $this->liveVideoMemberRepository->ofRoom($room, $identity);

        if ($member === null) {
            return $this->newMember($room, $identity, $role, $name, $expiresOn);
        }

        try {
            return $this->anotherKey($room, $member, $name, $expiresOn);
        } catch (RealtimeKitRequestFailed $e) {
            if ($e->isNotFound() === false) {
                throw $e;
            }
        }

        $this->messageBus->dispatch(new ForgetLiveVideoMember($member->id->toString()));

        return $this->newMember($room, $identity, $role, $name, $expiresOn);
    }

    /**
     * @throws RealtimeKitRequestFailed
     */
    private function anotherKey(LiveVideoRoom $room, LiveVideoMember $member, string $name, DateTimeImmutable $expiresOn): string
    {
        if ($member->isNamed($name) === false) {
            $this->realtimeKitApi->renameParticipant($room->providerMeetingId, $member->providerParticipantId, $name);
            $this->messageBus->dispatch(new RecordLiveVideoMemberName($member->id->toString(), $name));
        }

        return $this->realtimeKitApi->refreshKey($room->providerMeetingId, $member->providerParticipantId, $expiresOn);
    }

    /**
     * @throws RealtimeKitRequestFailed
     */
    private function newMember(LiveVideoRoom $room, string $identity, LiveVideoRole $role, string $name, DateTimeImmutable $expiresOn): string
    {
        $lock = $this->locks->take('newMember', 'member-' . $room->id->toString() . '-' . $identity, LiveVideoLocks::SHORT_WAIT_TRIES);

        try {
            // Another device of theirs made it while this one waited for the lock
            $member = $this->liveVideoMemberRepository->ofRoom($room, $identity);

            if ($member !== null) {
                return $this->anotherKey($room, $member, $name, $expiresOn);
            }

            $participant = $this->realtimeKitApi->addParticipant($room->providerMeetingId, $role->value, $identity, $name, $expiresOn);
            $stored = $this->messageBus->dispatch(new RecordLiveVideoMember(
                memberId: Uuid::uuid7()->toString(),
                roomId: $room->id->toString(),
                customParticipantId: $identity,
                providerParticipantId: $participant->id,
                role: $role->value,
                name: $name,
            ))->last(HandledStamp::class)?->getResult();

            if ($stored !== true) {
                // Never two participants of one person in a room: a ban would miss the twin
                $this->realtimeKitApi->deleteParticipant($room->providerMeetingId, $participant->id);
                $this->logger->info('A second participant of somebody in a live video room was made and deleted again', ['room_id' => $room->id->toString()]);

                throw RealtimeKitRequestFailed::unexpected('newMember');
            }

            return $participant->key;
        } finally {
            $lock->release();
        }
    }
}
