<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use Psr\Clock\ClockInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\ContentReport;
use SpeedPuzzling\Web\Message\EscalateOnlineMessageReports;
use SpeedPuzzling\Web\Repository\ContentReportRepository;
use SpeedPuzzling\Web\Repository\OnlineMessageReportRepository;
use SpeedPuzzling\Web\Value\ContentReportReason;
use SpeedPuzzling\Web\Value\ReportedContentType;
use SpeedPuzzling\Web\Value\ReportStatus;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * A guest's report of a lounge message no host answered within AFTER goes to MySpeedPuzzling's admins
 * (venue-parts.md §4 "Reports and the app stores"): a content_report with the copy of the text and no reporter.
 * Answers how many went. At most LIMIT per run (the daily prune runs it).
 */
#[AsMessageHandler]
readonly final class EscalateOnlineMessageReportsHandler
{
    public const string AFTER = '-1 day';
    public const int LIMIT = 500;

    public function __construct(
        private OnlineMessageReportRepository $reportRepository,
        private ContentReportRepository $contentReportRepository,
        private ClockInterface $clock,
    ) {
    }

    public function __invoke(EscalateOnlineMessageReports $message): int
    {
        $now = $this->clock->now();
        $count = 0;

        foreach ($this->reportRepository->unansweredGuestReportsBefore($now->modify(self::AFTER), self::LIMIT) as $report) {
            $contentReportId = Uuid::uuid7();
            $this->contentReportRepository->save(new ContentReport(
                id: $contentReportId,
                subjectType: ReportedContentType::OnlineMessage,
                subjectId: $report->message->id->toString(),
                reportedPlayer: $report->message->participant?->player,
                reporter: null,
                reason: ContentReportReason::Other,
                details: null,
                contentSnapshot: $report->text,
                status: ReportStatus::Pending,
                reportedAt: $now,
            ));
            $report->escalated($contentReportId, $now);
            $count++;
        }

        return $count;
    }
}
