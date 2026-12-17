<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use SpeedPuzzling\Web\Message\RecordLiveVideoMemberName;
use SpeedPuzzling\Web\Repository\LiveVideoMemberRepository;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler]
readonly final class RecordLiveVideoMemberNameHandler
{
    public function __construct(
        private LiveVideoMemberRepository $liveVideoMemberRepository,
    ) {
    }

    public function __invoke(RecordLiveVideoMemberName $message): void
    {
        $this->liveVideoMemberRepository->find($message->memberId)?->renamed($message->name);
    }
}
