<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\Stage;

use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use SpeedPuzzling\Web\Entity\CompetitionRound;
use SpeedPuzzling\Web\Entity\LiveVideoMember;
use SpeedPuzzling\Web\Message\RemoveFromLiveVideo;
use SpeedPuzzling\Web\Message\TidyStageMeeting;
use SpeedPuzzling\Web\Repository\LiveVideoMemberRepository;
use SpeedPuzzling\Web\Repository\OnlineStageSettingsRepository;
use SpeedPuzzling\Web\Services\LiveVideo\LiveVideoSettings;
use SpeedPuzzling\Web\Services\Lounge\LoungeAccess;
use SpeedPuzzling\Web\Services\Lounge\LoungeDays;
use SpeedPuzzling\Web\Value\LiveVideoScope;
use SpeedPuzzling\Web\Value\RoundClock;
use SpeedPuzzling\Web\Value\RoundStopwatchStatus;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\DelayStamp;

/**
 * Who no longer stands on the Stage is out of the day's public stage meeting `stage:{event}:{day}` (venue-parts.md §3
 * "As built: S") - the server's half; the guest's page leaves by itself too (stage_public_room.js), and nothing relies
 * on it: an old page, a page that went wrong, keeps publishing its puzzle camera where a spectator's key can subscribe.
 *
 * **A reconcile, not "remove this person"**: standing is derived, never written (StageGuests - their joined invitation,
 * their page there, their round's clock; never the voice: muted, they stand on), so a round's start has no write that says "the guest left". tidy() asks
 * StageGuests who of the meeting's participant members stands now and deletes the others there (RemoveFromLiveVideo with
 * the stage scope - the hall and every other room stay). So a stale or second Thank you never takes out somebody who
 * stands again on a newer invitation, and a caller need not know why standing ended.
 *
 * Called after the commit, never inside a handler (the hall's key and the stage cache are told first):
 * - a host's Thank you (StageGuestActs::thank() - also the lounge's moderation lists and RemovedGuestsLeave);
 * - the guest's own Leave the stage (ApiStageAnswerController);
 * - a round's clock moved - a start now or a countdown (RoundStopwatchLiveUpdates, the website's and API v1's), and for a
 *   start further ahead than LoungeAccess::SOLVING_BEFORE_START_MS once more when standing ends by the clock alone
 *   (TidyStageMeeting, delayed to that moment);
 * - a host's mute (OnlineModerationActController), a mute from the control room (OnlineLiveVideoVoiceController) - both
 *   end the stage invitation (RemovedGuestsLeave, `stageOnly`); a Done taken back thanks them (LoungeSolvingAgain →
 *   StageGuestActs). "Mute everyone" and closing the lounge tidy too and leave the guests in, as their own microphone
 *   off or "Raise hand" does (ApiLoungeVoiceController, no tidy);
 * - the guest's own key, right after its participant was made (LiveVideoKeys::stageGuest(), `$asItIsNow`: a Thank you
 *   or a countdown meanwhile).
 * A ban or a take-out deletes their participants in every room already (LoungeRemoval, the ban), "Allow spectators" off
 * empties the meeting (SpectatorsSwitchedHandler). The key of the meeting is refused to anybody not standing at that
 * moment (ApiStagePublicKeyController `not_standing`).
 *
 * A delete RealtimeKit refused is tried again from the queue (RetryLiveVideoRemoval) while staysOut() says so: a guest who
 * does not stand, anybody at all while spectators are off. Nothing here fails the caller: without live video it does
 * nothing, a failure is logged (warning - a guest may still be seen by spectators).
 */
final readonly class StageMeetingRemoval
{
    public function __construct(
        private LiveVideoSettings $liveVideoSettings,
        private LiveVideoMemberRepository $liveVideoMemberRepository,
        private LoungeDays $loungeDays,
        private StageGuests $stageGuests,
        private MessageBusInterface $messageBus,
        private ClockInterface $clock,
        private LoggerInterface $logger,
        private OnlineStageSettingsRepository $onlineStageSettingsRepository,
        private EntityManagerInterface $entityManager,
    ) {
    }

    /**
     * A member of a day's public stage meeting whose delete is tried again (RetryLiveVideoRemovalHandler): still out while
     * spectators are off (hosts too), or while a guest does not stand on the Stage - one who stands again keeps it.
     * False for a member of any other room
     */
    public function staysOut(LiveVideoMember $member): bool
    {
        $scope = LiveVideoScope::fromValue($member->room->scope);

        if ($scope->kind !== LiveVideoScope::STAGE) {
            return false;
        }

        $competitionId = $member->room->competition->id->toString();

        if ($this->onlineStageSettingsRepository->switchesOf($competitionId)->spectatorsAllowed === false) {
            return true;
        }

        if ($member->participant === null) {
            return false;
        }

        // `stage:{event}:{day}` is the day of `hall:{event}:{day}`
        $day = $this->loungeDays->ofScope($competitionId, LiveVideoScope::HALL . substr($scope->value, strlen(LiveVideoScope::STAGE)));
        $participantId = strtolower($member->participant->id->toString());

        return $day === null || $this->stageGuests->shownAmong($day, [$participantId]) === [];
    }

    /**
     * Everybody in the meeting of the round's day who does not stand on the Stage now leaves it
     *
     * `$asItIsNow`: the day's rounds and lounge are read again from the database first - for a caller whose request
     * loaded them before a slow call (LiveVideoKeys::stageGuest()), while another request may have started a countdown
     * or closed the lounge; every other caller runs after its own commit and sees what it wrote
     *
     * @return list<string> the participants taken out (lower case)
     */
    public function tidy(CompetitionRound $round, bool $asItIsNow = false): array
    {
        if ($this->liveVideoSettings->isAvailable() === false) {
            return [];
        }

        $scope = LiveVideoScope::stage($round)->value;

        try {
            if ($asItIsNow) {
                $this->readTheDayAgain($round);
            }

            $inMeeting = [];

            foreach ($this->liveVideoMemberRepository->ofScope($scope, null) as $member) {
                if ($member->participant !== null) {
                    $inMeeting[strtolower($member->participant->id->toString())] = true;
                }
            }

            if ($inMeeting === []) {
                return [];
            }

            $day = $this->loungeDays->ofRound($round);
            $standing = $day === null ? [] : $this->stageGuests->shownAmong($day, array_keys($inMeeting));
            $gone = array_values(array_diff(array_keys($inMeeting), $standing));

            if ($gone === []) {
                return [];
            }

            $this->messageBus->dispatch(new RemoveFromLiveVideo(
                competitionId: $round->competition->id->toString(),
                participantIds: $gone,
                scope: $scope,
            ));

            return $gone;
        } catch (\Throwable $e) {
            $this->logger->warning('Taking people who no longer stand on the stage out of the public stage meeting failed', [
                'round_id' => $round->id->toString(),
                'exception' => $e,
            ]);

            return [];
        }
    }

    private function readTheDayAgain(CompetitionRound $round): void
    {
        $day = $this->loungeDays->ofRound($round);

        foreach ([$round, ...($day->rounds ?? []), $day?->lounge] as $loaded) {
            if ($loaded !== null && $this->entityManager->contains($loaded)) {
                $this->entityManager->refresh($loaded);
            }
        }
    }

    /**
     * The round's clock moved (a start, a countdown, a cancel, a reset): tidy now - somebody about to solve stands no
     * more - and, for a start still further ahead than the lounge counts as solving, once more at that moment
     */
    public function clockMoved(CompetitionRound $round): void
    {
        if ($this->liveVideoSettings->isAvailable() === false) {
            return;
        }

        $this->tidy($round);

        $now = $this->clock->now();

        if ($round->stopwatchStartedAt === null || $round->stopwatchStatusAt($now) !== RoundStopwatchStatus::SCHEDULED) {
            return;
        }

        $inMs = RoundClock::milliseconds($round->stopwatchStartedAt) - LoungeAccess::SOLVING_BEFORE_START_MS - RoundClock::milliseconds($now);

        if ($inMs <= 0) {
            return;
        }

        try {
            // A second after the moment, so the lounge's rule surely counts them as solving then
            $this->messageBus->dispatch(new TidyStageMeeting($round->id->toString()), [new DelayStamp($inMs + 1000)]);
        } catch (\Throwable $e) {
            $this->logger->warning('Could not plan the public stage meeting\'s tidy before a round\'s start', [
                'round_id' => $round->id->toString(),
                'exception' => $e,
            ]);
        }
    }
}
