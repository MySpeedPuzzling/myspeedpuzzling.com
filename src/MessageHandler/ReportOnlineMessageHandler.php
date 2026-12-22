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
use SpeedPuzzling\Web\Repository\CompetitionParticipantRoundRepository;
use SpeedPuzzling\Web\Repository\CompetitionRoundRepository;
use SpeedPuzzling\Web\Services\Lounge\LoungeAccess;
use SpeedPuzzling\Web\Services\Lounge\LoungeDays;
use SpeedPuzzling\Web\Repository\ContentReportRepository;
use SpeedPuzzling\Web\Repository\OnlineMessageReportRepository;
use SpeedPuzzling\Web\Repository\OnlineMessageRepository;
use SpeedPuzzling\Web\Repository\OnlineTableRepository;
use SpeedPuzzling\Web\Value\ContentReportReason;
use SpeedPuzzling\Web\Value\ReportedContentType;
use SpeedPuzzling\Web\Value\ReportStatus;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * "Report" on a lounge message (venue-parts.md §4 "Chat", "Reports and the app stores"): one online_message_report per
 * message and reporter with a copy of the text, for the hosts' Reports block. A reporter whose link is their player's
 * also files a content_report for MySpeedPuzzling's admins at once (the stores ask that reports reach whoever runs the
 * app); a guest's waits a day for a host (EscalateOnlineMessageReportsHandler). Answers `reported` or `already` (a
 * repeat changes nothing).
 *
 * Refused: a message of another lounge day or a deleted one (not found - the reporter cannot see it), one's own
 * (`own`), a reporter who may not be in the lounge now (LoungeAccess: `closed`, `taken_out`, `still_solving`), and more
 * than MAX_PER_DAY reports of one person in 24 hours (`too_many` - every row of the same player counts, guests too):
 * a report reaches the admins, so it must not be a way to flood them.
 */
#[AsMessageHandler]
readonly final class ReportOnlineMessageHandler
{
    public const string REPORTED = 'reported';
    public const string ALREADY = 'already';
    public const int MAX_PER_DAY = 20;

    public function __construct(
        private LoungeDays $loungeDays,
        private LoungeAccess $loungeAccess,
        private CompetitionRoundRepository $roundRepository,
        private CompetitionParticipantRoundRepository $participantRoundRepository,
        private OnlineMessageRepository $messageRepository,
        private OnlineMessageReportRepository $reportRepository,
        private CompetitionParticipantRepository $participantRepository,
        private ContentReportRepository $contentReportRepository,
        private ClockInterface $clock,
        private OnlineTableRepository $onlineTableRepository,
    ) {
    }

    /**
     * @throws OnlineMessageNotFound
     * @throws LoungeRefused
     */
    public function __invoke(ReportOnlineMessage $message): string
    {
        $onlineMessage = $this->messageRepository->getLoungeMessage($message->competitionId, $message->messageId);
        $reporter = $this->participantRepository->getOfCompetition($message->competitionId, $message->reporterParticipantId);

        // A line of the day's chat or of one of its tables (F3)
        if ($onlineMessage->deletedAt !== null || !$this->onlineTableRepository->isOfDay($onlineMessage->scope, $message->scope)) {
            throw new OnlineMessageNotFound();
        }

        if ($onlineMessage->participant !== null && $onlineMessage->participant->id->equals($reporter->id)) {
            throw new LoungeRefused('own');
        }

        $day = $this->loungeDays->ofScope($message->competitionId, $message->scope) ?? throw new LoungeRefused('closed');
        $round = $this->roundRepository->get($message->roundId);
        $entered = $this->participantRoundRepository->findOfParticipantInRound($reporter->id->toString(), $round->id->toString()) !== null;
        $refusal = $this->loungeAccess->refusalOf($day, $reporter, $round, $entered, fresh: true);

        if ($refusal !== null) {
            throw new LoungeRefused($refusal);
        }

        if ($this->reportRepository->ofMessageAndReporter($onlineMessage->id->toString(), $reporter->id->toString()) !== null) {
            return self::ALREADY;
        }

        $now = $this->clock->now();

        if ($this->reportRepository->countOfReporterSince($reporter, $now->modify('-24 hours')) >= self::MAX_PER_DAY) {
            throw new LoungeRefused('too_many');
        }

        $report = new OnlineMessageReport(
            id: Uuid::fromString($message->reportId),
            message: $onlineMessage,
            reporter: $reporter,
            text: (string) $onlineMessage->text,
            reportedAt: $now,
        );
        $this->reportRepository->save($report);

        if ($reporter->player === null) {
            return self::REPORTED;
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

        return self::REPORTED;
    }
}
