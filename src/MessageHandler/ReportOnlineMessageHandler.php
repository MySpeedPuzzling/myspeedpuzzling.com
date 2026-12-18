<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use Psr\Clock\ClockInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\ContentReport;
use SpeedPuzzling\Web\Entity\OnlineMessageReport;
use SpeedPuzzling\Web\Exceptions\LoungeRefused;
use SpeedPuzzling\Web\Exceptions\OnlineMessageNotFound;
use SpeedPuzzling\Web\Message\ReportOnlineMessage;
use SpeedPuzzling\Web\Repository\CompetitionParticipantRepository;
use SpeedPuzzling\Web\Repository\ContentReportRepository;
use SpeedPuzzling\Web\Repository\OnlineMessageReportRepository;
use SpeedPuzzling\Web\Repository\OnlineMessageRepository;
use SpeedPuzzling\Web\Value\ContentReportReason;
use SpeedPuzzling\Web\Value\ReportedContentType;
use SpeedPuzzling\Web\Value\ReportStatus;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * "Report" on a lounge message (venue-parts.md §4 "Chat", "Reports and the app stores"): one online_message_report per
 * message and reporter (a repeat changes nothing) with a copy of the text, for the hosts' Reports block. A reporter whose
 * link is their player's also files a content_report for MySpeedPuzzling's admins at once (the stores ask that reports
 * reach whoever runs the app); a guest's waits a day for a host (EscalateOnlineMessageReportsHandler). One's own
 * message: `own`.
 */
#[AsMessageHandler]
readonly final class ReportOnlineMessageHandler
{
    public function __construct(
        private OnlineMessageRepository $messageRepository,
        private OnlineMessageReportRepository $reportRepository,
        private CompetitionParticipantRepository $participantRepository,
        private ContentReportRepository $contentReportRepository,
        private ClockInterface $clock,
    ) {
    }

    /**
     * @throws OnlineMessageNotFound
     * @throws LoungeRefused
     */
    public function __invoke(ReportOnlineMessage $message): void
    {
        $onlineMessage = $this->messageRepository->getLoungeMessage($message->competitionId, $message->messageId);
        $reporter = $this->participantRepository->getOfCompetition($message->competitionId, $message->reporterParticipantId);

        if ($onlineMessage->participant !== null && $onlineMessage->participant->id->equals($reporter->id)) {
            throw new LoungeRefused('own');
        }

        if ($this->reportRepository->ofMessageAndReporter($onlineMessage->id->toString(), $reporter->id->toString()) !== null) {
            return;
        }

        $now = $this->clock->now();
        $report = new OnlineMessageReport(
            id: Uuid::fromString($message->reportId),
            message: $onlineMessage,
            reporter: $reporter,
            text: (string) $onlineMessage->text,
            reportedAt: $now,
        );
        $this->reportRepository->save($report);

        if ($reporter->player === null) {
            return;
        }

        $contentReportId = Uuid::uuid7();
        $this->contentReportRepository->save(new ContentReport(
            id: $contentReportId,
            subjectType: ReportedContentType::OnlineMessage,
            subjectId: $onlineMessage->id->toString(),
            reportedPlayer: $onlineMessage->participant?->player,
            reporter: $reporter->player,
            reason: ContentReportReason::Other,
            details: null,
            contentSnapshot: (string) $onlineMessage->text,
            status: ReportStatus::Pending,
            reportedAt: $now,
        ));
        $report->escalated($contentReportId, $now);
    }
}
