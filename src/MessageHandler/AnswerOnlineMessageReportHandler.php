<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Exceptions\OnlineMessageNotFound;
use SpeedPuzzling\Web\Message\AnswerOnlineMessageReport;
use SpeedPuzzling\Web\Repository\OnlineMessageReportRepository;
use SpeedPuzzling\Web\Repository\PlayerRepository;
use SpeedPuzzling\Web\Services\Lounge\LoungeLog;
use SpeedPuzzling\Web\Value\OnlineMessageReportAnswer;
use SpeedPuzzling\Web\Value\OnlineModerationActionType;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * A host's answer to a report (venue-parts.md §4 "Moderation", block 4): every open report of the message gets it;
 * Delete and Remove delete the message (Remove: the controller then takes its writer out for the rest of the event -
 * TakePersonOutOfVenue). Keep = the message stays. Logged. Answers the message's writer (participant id) or null.
 */
#[AsMessageHandler]
readonly final class AnswerOnlineMessageReportHandler
{
    public function __construct(
        private OnlineMessageReportRepository $reportRepository,
        private PlayerRepository $playerRepository,
        private LoungeLog $loungeLog,
        private ClockInterface $clock,
    ) {
    }

    /**
     * @throws OnlineMessageNotFound
     */
    public function __invoke(AnswerOnlineMessageReport $message): null|string
    {
        $report = $this->reportRepository->getOfCompetition($message->competitionId, $message->reportId);
        $host = $this->playerRepository->get($message->hostPlayerId);
        $now = $this->clock->now();
        $onlineMessage = $report->message;

        foreach ([$report, ...$this->reportRepository->openOfMessage($onlineMessage->id->toString())] as $open) {
            if ($open->answer === null) {
                $open->answer($message->answer, $host, $now);
            }
        }

        if ($message->answer !== OnlineMessageReportAnswer::Kept && $onlineMessage->deletedAt === null) {
            $onlineMessage->delete($host, $now);
        }

        $this->loungeLog->record(
            $onlineMessage->competition,
            (string) $onlineMessage->scope,
            $message->answer === OnlineMessageReportAnswer::Kept ? OnlineModerationActionType::KeepMessage : OnlineModerationActionType::DeleteMessage,
            $message->hostPlayerId,
            $onlineMessage->participant,
        );

        return $onlineMessage->participant === null ? null : strtolower($onlineMessage->participant->id->toString());
    }
}
