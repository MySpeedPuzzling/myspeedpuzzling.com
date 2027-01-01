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
use SpeedPuzzling\Web\Repository\LiveVideoHostRepository;
use SpeedPuzzling\Web\Repository\LiveVideoMemberRepository;
use SpeedPuzzling\Web\Services\OnlineRounds\OnlinePeopleDirectory;
use SpeedPuzzling\Web\Value\LiveVideoIdentity;
use SpeedPuzzling\Web\Value\LiveVideoKey;
use SpeedPuzzling\Web\Value\LiveVideoProvider;
use SpeedPuzzling\Web\Value\LiveVideoRole;
use SpeedPuzzling\Web\Value\LiveVideoScope;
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
 * - RealtimeKit gets a number, never a name: a participant of the event is `p:{random}`, one per person and event day
 *   (participantKey(), kept in LiveVideoMember), a host `h:{random}`. The pages learn who a number is from our own read
 *   (OnlinePeople) - so the read's cached directory is forgotten as soon as somebody gets a new number. Who only listens
 *   (listenerKey()) has a second number, `l:{random}`, which nobody is told.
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
        private OnlinePeopleDirectory $onlinePeopleDirectory,
        private ClockInterface $clock,
        private LoggerInterface $logger,
    ) {
    }

    /**
     * A participant's key. Their number of the event day is found first - another device of theirs, another room of the
     * day -, else made under a lock: the hall and the studio asked for at the same moment must not give one person two
     * numbers. Held while RealtimeKit answers, so the other one may find it busy for a moment (503, the page asks again).
     *
     * @param list<string> $voices
     *
     * @throws RealtimeKitRequestFailed
     */
    public function participantKey(CompetitionRound $round, LiveVideoScope $scope, string $participantId, array $voices): LiveVideoKey
    {
        return $this->personKey($round, $scope, $participantId, $voices, LiveVideoRole::Puzzler);
    }

    /**
     * The key of a participant who only hears and sees the hosts (OnlineRound::puzzlersOnlyListen()): RealtimeKit itself
     * takes no camera and no microphone from it. A participant of its own there, beside the one of participantKey(): a
     * participant keeps the role it was made with, whatever key is asked for later - so the two never share one, and the
     * person's next round with Live video on gets its own.
     *
     * @param list<string> $voices
     *
     * @throws RealtimeKitRequestFailed
     */
    public function listenerKey(CompetitionRound $round, LiveVideoScope $scope, string $participantId, array $voices): LiveVideoKey
    {
        return $this->personKey($round, $scope, $participantId, $voices, LiveVideoRole::Viewer);
    }

    /**
     * @param list<string> $voices
     *
     * @throws RealtimeKitRequestFailed
     */
    private function personKey(CompetitionRound $round, LiveVideoScope $scope, string $participantId, array $voices, LiveVideoRole $role): LiveVideoKey
    {
        $participantId = strtolower($participantId);
        $day = LiveVideoScope::day($round);
        $number = $this->liveVideoMemberRepository->numberOf($participantId, new DateTimeImmutable($day), $role);

        if ($number !== null) {
            return $this->key($round, $scope, $number, $role, $voices, $participantId, $day);
        }

        $lock = $this->locks->take('participantNumber', ($role === LiveVideoRole::Viewer ? 'listener-' : 'number-') . $participantId . '-' . $day, LiveVideoLocks::SHORT_WAIT_TRIES);

        try {
            $number = $this->liveVideoMemberRepository->numberOf($participantId, new DateTimeImmutable($day), $role)
                ?? ($role === LiveVideoRole::Viewer ? LiveVideoIdentity::newListener() : LiveVideoIdentity::newParticipant());

            return $this->key($round, $scope, $number, $role, $voices, $participantId, $day);
        } finally {
            $lock->release();
        }
    }

    /**
     * @param list<string> $voices
     * @param null|string $participantId whose number $identity is, with $day - null for a host
     * @param null|DateTimeImmutable $expiresOn sooner than the round's own expiry (the program page's key) - null: expiryFor()
     *
     * @throws RealtimeKitRequestFailed
     */
    public function key(
        CompetitionRound $round,
        LiveVideoScope $scope,
        string $identity,
        LiveVideoRole $role,
        array $voices,
        null|string $participantId = null,
        null|string $day = null,
        null|DateTimeImmutable $expiresOn = null,
    ): LiveVideoKey {
        $expiresOn ??= $this->expiryFor($round);
        $token = $this->inRoom(
            $round->competition,
            $scope,
            fn (LiveVideoRoom $room): string => $this->memberKey($room, $identity, $role, $expiresOn, $participantId, $day),
        );

        return new LiveVideoKey(
            provider: LiveVideoProvider::RealtimeKit,
            token: $token,
            identity: $identity,
            room: $scope->value,
            voices: $voices,
        );
    }

    /**
     * A hidden viewer: a participant of its own every time - of the round's studio (the public watch page) unless another
     * room is said (the day's public stage meeting for a spectator, the hall for the program page), hearing `$voices`
     *
     * @param list<string> $voices
     *
     * @throws RealtimeKitRequestFailed
     */
    public function viewer(CompetitionRound $round, null|LiveVideoScope $scope = null, array $voices = ['*']): LiveVideoKey
    {
        $scope ??= LiveVideoScope::studio($round->id->toString());
        $expiresOn = $this->expiryFor($round);
        $identity = LiveVideoIdentity::viewer(bin2hex(random_bytes(8)));
        $token = $this->inRoom(
            $round->competition,
            $scope,
            fn (LiveVideoRoom $room): string => $this->realtimeKitApi->addParticipant($room->providerMeetingId, LiveVideoRole::Viewer->value, $identity, $expiresOn)->key,
        );

        return new LiveVideoKey(
            provider: LiveVideoProvider::RealtimeKit,
            token: $token,
            identity: $identity,
            room: $scope->value,
            voices: $voices,
        );
    }

    /**
     * The id a moderator or host of the event carries in its rooms (`h:{random}`), made the first time - one at a time:
     * the console asks for the hall and the studio at once
     *
     * @throws RealtimeKitRequestFailed
     */
    /**
     * The host's id in the event's video rooms if they ever had one - never made here (no call to RealtimeKit)
     */
    public function knownHostIdentity(string $competitionId, string $playerId): null|string
    {
        $host = $this->liveVideoHostRepository->of($competitionId, $playerId);

        return $host === null ? null : LiveVideoIdentity::host($host->publicId);
    }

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

        $this->onlinePeopleDirectory->forget($competition->id->toString());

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
    private function memberKey(
        LiveVideoRoom $room,
        string $identity,
        LiveVideoRole $role,
        DateTimeImmutable $expiresOn,
        null|string $participantId,
        null|string $day,
    ): string {
        $member = $this->liveVideoMemberRepository->ofRoom($room, $identity);

        if ($member === null) {
            return $this->newMember($room, $identity, $role, $expiresOn, $participantId, $day);
        }

        try {
            return $this->anotherKey($room, $member, $expiresOn);
        } catch (RealtimeKitRequestFailed $e) {
            if ($e->isNotFound() === false) {
                throw $e;
            }
        }

        $this->messageBus->dispatch(new ForgetLiveVideoMember($member->id->toString()));

        return $this->newMember($room, $identity, $role, $expiresOn, $participantId, $day);
    }

    /**
     * @throws RealtimeKitRequestFailed
     */
    private function anotherKey(LiveVideoRoom $room, LiveVideoMember $member, DateTimeImmutable $expiresOn): string
    {
        return $this->realtimeKitApi->refreshKey($room->providerMeetingId, $member->providerParticipantId, $expiresOn);
    }

    /**
     * @throws RealtimeKitRequestFailed
     */
    private function newMember(
        LiveVideoRoom $room,
        string $identity,
        LiveVideoRole $role,
        DateTimeImmutable $expiresOn,
        null|string $participantId,
        null|string $day,
    ): string {
        $lock = $this->locks->take('newMember', 'member-' . $room->id->toString() . '-' . $identity, LiveVideoLocks::SHORT_WAIT_TRIES);

        try {
            // Another device of theirs made it while this one waited for the lock
            $member = $this->liveVideoMemberRepository->ofRoom($room, $identity);

            if ($member !== null) {
                return $this->anotherKey($room, $member, $expiresOn);
            }

            $participant = $this->realtimeKitApi->addParticipant($room->providerMeetingId, $role->value, $identity, $expiresOn);
            $stored = $this->messageBus->dispatch(new RecordLiveVideoMember(
                memberId: Uuid::uuid7()->toString(),
                roomId: $room->id->toString(),
                customParticipantId: $identity,
                providerParticipantId: $participant->id,
                role: $role->value,
                participantId: $participantId,
                day: $day,
            ))->last(HandledStamp::class)?->getResult();

            if ($stored !== true) {
                // Never two participants of one person in a room: a ban would miss the twin
                $this->realtimeKitApi->deleteParticipant($room->providerMeetingId, $participant->id);
                $this->logger->info('A second participant of somebody in a live video room was made and deleted again', ['room_id' => $room->id->toString()]);

                throw RealtimeKitRequestFailed::unexpected('newMember');
            }

            // Committed: the others learn who the new number is at their next read - a hidden viewer is nobody to them
            if ($role !== LiveVideoRole::Viewer) {
                $this->onlinePeopleDirectory->forget($room->competition->id->toString());
            }

            return $participant->key;
        } finally {
            $lock->release();
        }
    }
}
