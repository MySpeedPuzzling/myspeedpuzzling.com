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
use SpeedPuzzling\Web\Value\LiveVideoIdentity;
use SpeedPuzzling\Web\Value\LiveVideoRoomKind;
use SpeedPuzzling\Web\Value\LiveVideoKey;
use SpeedPuzzling\Web\Value\LiveVideoRole;
use SpeedPuzzling\Web\Value\LiveVideoScope;
use SpeedPuzzling\Web\Value\OnlineAccessContext;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * The keys of the live video rooms (docs/features/online-competitions/venue.md §2.3-2.4) - what the key endpoints call
 * once they checked the right to a key. RealtimeKitKeys makes them: the hall of the event day, the round's studio,
 * `p:{random}` for every device of a participant (the page tells the camera device by what it publishes), `h:{random}` for
 * hosts, `s:` for viewers. No name goes there.
 * A participant a host kept out (LiveVideoBan) gets no key. The ban is looked at once more when the key is made: a ban of
 * the same moment deleted the participants it knew, not the one this request was making.
 * Who is behind an id - a name, or nobody for somebody the viewer blocked - the pages read from us (OnlinePeople).
 */
final readonly class LiveVideoKeys
{
    public function __construct(
        private LiveVideoSettings $settings,
        private RealtimeKitKeys $realtimeKitKeys,
        private LiveVideoVoices $liveVideoVoices,
        private LiveVideoBanRepository $liveVideoBanRepository,
        private LiveVideoMemberRepository $liveVideoMemberRepository,
        private MessageBusInterface $messageBus,
        private ClockInterface $clock,
    ) {
    }

    /**
     * @throws LiveVideoBanned
     * @throws RealtimeKitRequestFailed
     */
    public function participant(OnlineAccessContext $context, LiveVideoRoomKind $room): LiveVideoKey
    {
        $round = $context->round ?? throw new LogicException('A video key needs the round the personal link is about');
        $participant = $context->participant;

        if ($this->isBanned($context)) {
            throw new LiveVideoBanned();
        }

        $scope = LiveVideoScope::of($room, $round);
        // The voices of the room as they are stored - also of somebody who solves (LoungeAccess::countingAmong()). It decides
        // nothing: a page plays participants' voices only by a list it was given since (compete_video_runtime.js waits for
        // the `heard` of its first venue answer, the hosts' pages start with the hosts alone), and what nobody sends is not heard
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
     * A participant's key of a lounge's table (F3, venue-parts.md §4 "As built: F3") - the caller checked the seat
     * (LoungeTables, read fresh) and asks again after the key is made: the same participant number as in the day's hall,
     * everybody of the table heard (`*`)
     *
     * @throws LiveVideoBanned
     * @throws RealtimeKitRequestFailed
     */
    public function atTable(OnlineAccessContext $context, string $tableId): LiveVideoKey
    {
        $round = $context->round ?? throw new LogicException('A video key needs the round the personal link is about');

        if ($this->isBanned($context)) {
            throw new LiveVideoBanned();
        }

        $scope = LiveVideoScope::table($tableId);

        return $this->realtimeKitKeys->participantKey($round, $scope, $context->participant->id->toString(), $this->liveVideoVoices->of($scope));
    }

    /**
     * A host's key of a table they visit (F3) - the caller recorded the visit first, so the table sees "A moderator is here"
     * before the host can hear anything
     *
     * @throws RealtimeKitRequestFailed
     */
    public function moderatorAtTable(string $playerId, CompetitionRound $round, string $tableId): LiveVideoKey
    {
        $scope = LiveVideoScope::table($tableId);

        return $this->realtimeKitKeys->key(
            $round,
            $scope,
            $this->realtimeKitKeys->hostIdentity($round->competition, $playerId),
            LiveVideoRole::Host,
            $this->liveVideoVoices->of($scope),
        );
    }

    /**
     * Whether the link's person can be in the hall's video at all - the conditions of the hall key
     * (ApiVideoTokenController: live video on, the link's round online with video, an entry in it). Without it the lounge
     * is chat only for them (venue-parts.md §4): no microphone, no hand - a simple-timer round has no video, so nobody
     * would hear them.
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
     * them (`not_in_room`)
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
        return $this->liveVideoMemberRepository->numberOf($participantId, new DateTimeImmutable(LiveVideoScope::day($round)));
    }

    /**
     * A host's id in the event's video rooms - null when they never had a key there (a table's Leave has nobody to take out)
     */
    public function hostIdentityOf(string $competitionId, string $playerId): null|string
    {
        return $this->realtimeKitKeys->knownHostIdentity($competitionId, $playerId);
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
     * @param bool $calls the page calls the hall (the control room): its microphone is heard also while the stage is off
     *     air or somebody solves (LiveVideoIdentity::call()). Not said = the stage's
     *
     * @throws RealtimeKitRequestFailed
     */
    public function moderator(string $playerId, CompetitionRound $round, LiveVideoRoomKind $room, bool $calls = false): LiveVideoKey
    {
        $scope = LiveVideoScope::of($room, $round);
        $identity = $this->realtimeKitKeys->hostIdentity($round->competition, $playerId);

        return $this->realtimeKitKeys->key(
            $round,
            $scope,
            $calls && $room === LiveVideoRoomKind::Hall ? LiveVideoIdentity::call($identity) : $identity,
            LiveVideoRole::Host,
            $this->liveVideoVoices->of($scope),
        );
    }

    /**
     * @throws RealtimeKitRequestFailed
     */
    public function spectator(CompetitionRound $round): LiveVideoKey
    {
        return $this->realtimeKitKeys->viewer($round);
    }
}
