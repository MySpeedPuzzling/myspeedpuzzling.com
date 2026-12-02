<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Exceptions\ContentReportNotFound;
use SpeedPuzzling\Web\Exceptions\PlayerNotFound;
use SpeedPuzzling\Web\Message\ResolveContentReport;
use SpeedPuzzling\Web\Repository\ContentReportRepository;
use SpeedPuzzling\Web\Repository\PlayerRepository;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler]
readonly final class ResolveContentReportHandler
{
    public function __construct(
        private ContentReportRepository $contentReportRepository,
        private PlayerRepository $playerRepository,
        private ClockInterface $clock,
    ) {
    }

    /**
     * @throws ContentReportNotFound
     * @throws PlayerNotFound
     */
    public function __invoke(ResolveContentReport $message): void
    {
        $report = $this->contentReportRepository->get($message->reportId);
        $admin = $this->playerRepository->get($message->adminId);

        $report->resolve($admin, $message->status, $message->adminNote, $this->clock->now());
    }
}
