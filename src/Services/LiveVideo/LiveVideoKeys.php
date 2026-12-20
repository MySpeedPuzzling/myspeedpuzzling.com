<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\LiveVideo;

use DateTimeImmutable;
use LogicException;
use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Entity\CompetitionRound;
use SpeedPuzzling\Web\Exceptions\LiveVideoBanned;
use SpeedPuzzling\Web\Exceptions\RealtimeKitRequestFailed;
use SpeedPuzzling\Web\Message\RemoveFromLiveVideo;
use SpeedPuzzling\Web\Repository\LiveVideoBanRepository;
use SpeedPuzzling\Web\Repository\LiveVideoMemberRepository;
use SpeedPuzzling\Web\Services\LiveKit\LiveKitTokens;
use SpeedPuzzling\Web\Services\OnlineRounds\OnlinePeople;
use SpeedPuzzling\Web\Value\LiveVideoDeviceRole;
use SpeedPuzzling\Web\Value\LiveVideoRoomKind;
use SpeedPuzzling\Web\Value\LiveKitIdentity;
use SpeedPuzzling\Web\Value\LiveVideoKey;
use SpeedPuzzling\Web\Value\LiveVideoRole;
use SpeedPuzzling\Web\Value\LiveVideoScope;
use SpeedPuzzling\Web\Value\OnlineAccessContext;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * The keys of the live video rooms, whoever carries the video (LiveVideoSettings, docs/features/online-competitions/
 * venue.md §2.3-2.4) - what the key endpoints call once they checked the right to a key:
 * - LiveKit: LiveKitTokens' JWTs, as before (rooms per round, identities `p:` / `p:…:screen` / `m:` / `s:`);
 * - RealtimeKit: RealtimeKitKeys - the hall of the event day, the round's studio, `p:{random}` for every device of a
 *   participant (the page tells the camera device by what it publishes), `h:{random}` for hosts, `s:` for viewers. No
 *   name goes there.
 * A participant a host kept out (LiveVideoBan) gets no key from either. With RealtimeKit the ban is looked at once more
 * when the key is made: a ban of the same moment deleted the participants it knew, not the one this request was making.
 * Who is behind an id - a name, or nobody for somebody the viewer blocked - the pages read from us (OnlinePeople).
 */
final readonly class LiveVideoKeys
{
    public function __construct(
        private LiveVideoSettings $settings,
        private LiveKitTokens $liveKitTokens,
        private RealtimeKitKeys $realtimeKitKeys,
        private LiveVideoVoices $liveVideoVoices,
        private LiveVideoBanRepository $liveVideoBanRepository,
        private LiveVideoMemberRepository $liveVideoMemberRepository,
        private OnlinePeople $onlinePeople,
        private MessageBusInterface $messageBus,
        private ClockInterface $clock,
    ) {
    }

    /**
     * @throws LiveVideoBanned
     * @throws RealtimeKitRequestFailed
     */
    public function participant(
        OnlineAccessContext $context,
        string $deviceId,
        LiveVideoRoomKind $room,
        LiveVideoDeviceRole $role,
    ): LiveVideoKey {
        $round = $context->round ?? throw new LogicException('A video key needs the round the personal link is about');
        $participant = $context->participant;

        if ($this->isBanned($context)) {
            throw new LiveVideoBanned();
        }

        if ($this->settings->isRealtimeKit() === false) {
            return LiveVideoKey::fromLiveKit($this->liveKitTokens->participant($context, $deviceId, $room, $role), $this->liveVideoVoices->of(LiveVideoScope::of($room, $round)))
                ->hiding($this->onlinePeople->blockedIdentitiesOf($context));
        }

        $scope = LiveVideoScope::of($room, $round);
        $key = $this->realtimeKitKeys->participantKey($round, $scope, $participant->id->toString(), $this->liveVideoVoices->of($scope));

        if ($this->isBanned($context)) {
            $this->messageBus->dispatch(new RemoveFromLiveVideo(
                competitionId: $context->competition->id->toString(),
                participantIds: [$participant->id->toString()],
            ));

            throw new LiveVideoBanned();
        }

        return $key;
    }

    /**
     * Whether the link's person can be in the hall's video at all - the conditions of the hall key
     * (ApiVideoTokenController: live video on, the link's round online with video, an entry in it). Without it the lounge
     * is chat only for them (venue-parts.md §4): no microphone, no hand - a simple-timer round has no video, so nobody
     * would hear them. The same for both providers.
     */
    public function mayBeInTheHall(OnlineAccessContext $context): bool
    {
        return $this->settings->isAvailable()
            && $context->onlineRound !== null
            && $context->onlineRound->videoEnabled
            && $context->entry !== null;
    }

    /**
     * The one rule of a lounge voice (venue-parts.md §4), for the person's own Microphone (AskToSpeak) and a host's Let
     * speak alike: decided by the round of the person's personal link (OnlineAccess - the round they are entered in that
     * day), its video and their entry there (mayBeInTheHall()) - their id in the hall's video, or null = nobody could hear
     * them (`not_in_room`, both providers)
     */
    public function hallIdentityOf(OnlineAccessContext $context): null|string
    {
        if ($context->round === null || !$this->mayBeInTheHall($context)) {
            return null;
        }

        return $this->identityOf($context->round, $context->participant->id->toString());
    }

    /**
     * The id a participant of the round carries in the video rooms of its day (a voice is allowed by it) - null before
     * their first key: nobody is there to be heard yet
     */
    public function identityOf(CompetitionRound $round, string $participantId): null|string
    {
        if ($this->settings->isRealtimeKit() === false) {
            return LiveKitIdentity::participant($participantId);
        }

        return $this->liveVideoMemberRepository->numberOf($participantId, new DateTimeImmutable(LiveVideoScope::day($round)));
    }

    /**
     * Asked twice on purpose: a host may ban them while the key is being made
     *
     * @phpstan-impure
     */
    private function isBanned(OnlineAccessContext $context): bool
    {
        return $this->liveVideoBanRepository->isBanned(
            $context->competition->id->toString(),
            $context->participant->id->toString(),
            $context->participant->player?->id->toString(),
            $this->clock->now(),
        );
    }

    /**
     * @throws RealtimeKitRequestFailed
     */
    public function moderator(string $playerId, CompetitionRound $round, LiveVideoRoomKind $room, null|string $name): LiveVideoKey
    {
        if ($this->settings->isRealtimeKit() === false) {
            return LiveVideoKey::fromLiveKit($this->liveKitTokens->moderator($playerId, $round->id->toString(), $room, $name), $this->liveVideoVoices->of(LiveVideoScope::of($room, $round)));
        }

        $scope = LiveVideoScope::of($room, $round);

        return $this->realtimeKitKeys->key(
            $round,
            $scope,
            $this->realtimeKitKeys->hostIdentity($round->competition, $playerId),
            LiveVideoRole::Host,
            $this->liveVideoVoices->of($scope),
        );
    }

    /**
     * @throws RealtimeKitRequestFailed
     */
    public function spectator(CompetitionRound $round): LiveVideoKey
    {
        if ($this->settings->isRealtimeKit() === false) {
            return LiveVideoKey::fromLiveKit($this->liveKitTokens->spectator($round->id->toString()), [LiveVideoVoices::EVERYBODY]);
        }

        return $this->realtimeKitKeys->viewer($round);
    }
}
