<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use Psr\Log\LoggerInterface;
use SpeedPuzzling\Web\Exceptions\RealtimeKitRequestFailed;
use SpeedPuzzling\Web\Message\ForgetLiveVideoMember;
use SpeedPuzzling\Web\Message\RemoveFromLiveVideo;
use SpeedPuzzling\Web\Message\RetryLiveVideoRemoval;
use SpeedPuzzling\Web\Repository\LiveVideoMemberRepository;
use SpeedPuzzling\Web\Results\LiveVideoRemoval;
use SpeedPuzzling\Web\Services\LiveVideo\RealtimeKitApi;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * Deletes the people's participants in every room of the event at RealtimeKit, then forgets them here. A deletion that
 * fails is a warning (a banned person may still be connected), that participant stays stored, and the queue tries it again
 * (RetryLiveVideoRemoval: whoever is banned or no studio guest any more) - so does a host who asks again; the ban itself
 * keeps every new key away.
 */
#[AsMessageHandler]
readonly final class RemoveFromLiveVideoHandler
{
    public function __construct(
        private LiveVideoMemberRepository $liveVideoMemberRepository,
        private RealtimeKitApi $realtimeKitApi,
        private MessageBusInterface $messageBus,
        private LoggerInterface $logger,
    ) {
    }

    public function __invoke(RemoveFromLiveVideo $message): LiveVideoRemoval
    {
        $removed = 0;
        $failed = 0;

        $members = $this->liveVideoMemberRepository->ofParticipants($message->participantIds);

        if ($message->scope !== null && ($message->hostIdentities !== [] || $message->everybody)) {
            $members = [...$members, ...$this->liveVideoMemberRepository->ofScope($message->scope, $message->everybody ? null : $message->hostIdentities)];
        }

        $byId = [];

        foreach ($members as $member) {
            $byId[$member->id->toString()] = $member;
        }

        foreach ($byId as $member) {
            if ($message->scope !== null && $member->room->scope !== $message->scope) {
                continue;
            }

            try {
                $this->realtimeKitApi->deleteParticipant($member->room->providerMeetingId, $member->providerParticipantId);
            } catch (RealtimeKitRequestFailed $e) {
                $this->logger->warning('Taking somebody out of a live video room failed - they may still be connected', [
                    'competition_id' => $message->competitionId,
                    'room_id' => $member->room->id->toString(),
                    'exception' => $e,
                ]);
                $this->messageBus->dispatch(new RetryLiveVideoRemoval($member->id->toString()));
                $failed++;

                continue;
            }

            $this->messageBus->dispatch(new ForgetLiveVideoMember($member->id->toString()));
            $removed++;
        }

        return new LiveVideoRemoval($removed, $failed);
    }
}
