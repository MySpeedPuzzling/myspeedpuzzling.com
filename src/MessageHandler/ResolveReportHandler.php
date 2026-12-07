<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Exceptions\ConversationReportNotFound;
use SpeedPuzzling\Web\Exceptions\PlayerNotFound;
use SpeedPuzzling\Web\Message\ResolveReport;
use SpeedPuzzling\Web\Repository\ConversationReportRepository;
use SpeedPuzzling\Web\Repository\PlayerRepository;
use SpeedPuzzling\Web\Value\ReportStatus;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler]
readonly final class ResolveReportHandler
{
    public function __construct(
        private ConversationReportRepository $conversationReportRepository,
        private PlayerRepository $playerRepository,
        private ClockInterface $clock,
    ) {
    }

    /**
     * @throws ConversationReportNotFound
     * @throws PlayerNotFound
     */
    public function __invoke(ResolveReport $message): void
    {
        $report = $this->conversationReportRepository->get($message->reportId);
        $admin = $this->playerRepository->get($message->adminId);
        $now = $this->clock->now();

        // The same player's other reports of this chat that still wait are the same case: closed with it, so the queue
        // stays clean and no leftover holds back the e-mail of a later report (ReportConversationHandler)
        $sameCase = [$report, ...$this->conversationReportRepository->otherPendingOfSameReporterAndChat($report)];

        foreach ($sameCase as $toClose) {
            if ($message->status === ReportStatus::Dismissed) {
                $toClose->dismiss($admin, $message->adminNote, $now);
            } else {
                $toClose->resolve($admin, $message->status, $message->adminNote, $now);
            }
        }
    }
}
