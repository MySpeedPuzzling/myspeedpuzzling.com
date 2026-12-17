<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use SpeedPuzzling\Web\Message\ForgetLiveVideoMember;
use SpeedPuzzling\Web\Repository\LiveVideoMemberRepository;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler]
readonly final class ForgetLiveVideoMemberHandler
{
    public function __construct(
        private LiveVideoMemberRepository $liveVideoMemberRepository,
    ) {
    }

    public function __invoke(ForgetLiveVideoMember $message): void
    {
        $member = $this->liveVideoMemberRepository->find($message->memberId);

        if ($member !== null) {
            $this->liveVideoMemberRepository->delete($member);
        }
    }
}
