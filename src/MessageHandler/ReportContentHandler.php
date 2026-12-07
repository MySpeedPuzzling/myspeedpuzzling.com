<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\ContentReport;
use SpeedPuzzling\Web\Entity\Player;
use SpeedPuzzling\Web\Exceptions\PlayerNotFound;
use SpeedPuzzling\Web\Exceptions\PuzzleSolvingTimeNotFound;
use SpeedPuzzling\Web\Exceptions\ReportedContentNotFound;
use SpeedPuzzling\Web\Exceptions\SellSwapListItemNotFound;
use SpeedPuzzling\Web\Message\ReportContent;
use SpeedPuzzling\Web\Repository\ContentReportRepository;
use SpeedPuzzling\Web\Repository\PlayerRepository;
use SpeedPuzzling\Web\Repository\PuzzleSolvingTimeRepository;
use SpeedPuzzling\Web\Repository\SellSwapListItemRepository;
use SpeedPuzzling\Web\Value\PlayerDisplayName;
use SpeedPuzzling\Web\Value\ReportedContentType;
use SpeedPuzzling\Web\Value\ReportStatus;
use SpeedPuzzling\Web\Value\SupportContact;
use Symfony\Bridge\Twig\Mime\TemplatedEmail;
use Symfony\Component\Mailer\MailerInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

/**
 * "Report" on a profile, a result or a marketplace listing (docs/features/content-reports.md): stores the report with a
 * copy of what was reported and e-mails the moderation address, so somebody looks at it soon (Apple 1.2: the developer
 * acts on reports). A second report of the same thing by the same player while the first waits changes nothing.
 */
#[AsMessageHandler]
readonly final class ReportContentHandler
{
    // More than this in a day from one player is not somebody reporting what they saw
    public const int MAX_REPORTS_PER_DAY = 20;

    public function __construct(
        private PlayerRepository $playerRepository,
        private PuzzleSolvingTimeRepository $puzzleSolvingTimeRepository,
        private SellSwapListItemRepository $sellSwapListItemRepository,
        private ContentReportRepository $contentReportRepository,
        private ClockInterface $clock,
        private MailerInterface $mailer,
        private UrlGeneratorInterface $urlGenerator,
        private LoggerInterface $logger,
    ) {
    }

    /**
     * @throws PlayerNotFound
     * @throws ReportedContentNotFound
     */
    public function __invoke(ReportContent $message): void
    {
        $reporter = $this->playerRepository->get($message->reporterId);
        [$reportedPlayer, $snapshot] = $this->subject($message->subjectType, $message->subjectId, $reporter);

        if ($this->contentReportRepository->hasPendingFrom($message->reporterId, $message->subjectType, $message->subjectId)) {
            return;
        }

        $now = $this->clock->now();

        if ($this->contentReportRepository->countFromSince($message->reporterId, $now->modify('-1 day')) >= self::MAX_REPORTS_PER_DAY) {
            $this->logger->info('Content report over the daily limit ignored', [
                'reporter_id' => $message->reporterId,
                'subject_type' => $message->subjectType->value,
                'subject_id' => $message->subjectId,
            ]);

            return;
        }

        $details = $message->details !== null ? trim($message->details) : null;

        $report = new ContentReport(
            id: Uuid::uuid7(),
            subjectType: $message->subjectType,
            subjectId: $message->subjectId,
            reportedPlayer: $reportedPlayer,
            reporter: $reporter,
            reason: $message->reason,
            details: $details !== '' ? $details : null,
            contentSnapshot: $snapshot,
            status: ReportStatus::Pending,
            reportedAt: $now,
        );

        $this->contentReportRepository->save($report);

        $email = (new TemplatedEmail())
            ->to(SupportContact::EMAIL)
            ->subject(sprintf('MySpeedPuzzling report: %s (%s)', $message->subjectType->value, $message->reason->value))
            ->htmlTemplate('emails/content_report.html.twig')
            ->context([
                'type' => $message->subjectType->value,
                'reason' => $message->reason->value,
                'details' => $report->details,
                'snapshot' => $snapshot,
                'reporterName' => $reporter->name,
                'reporterCode' => $reporter->code,
                'reportedName' => $reportedPlayer !== null ? PlayerDisplayName::of($reportedPlayer->name, $reportedPlayer->code) : null,
                'adminUrl' => $this->urlGenerator->generate('admin_moderation_dashboard', [], UrlGeneratorInterface::ABSOLUTE_URL),
            ]);
        $email->getHeaders()->addTextHeader('X-Transport', 'transactional');

        $this->mailer->send($email);
    }

    /**
     * @return array{null|Player, string}
     * @throws ReportedContentNotFound
     */
    private function subject(ReportedContentType $type, string $subjectId, Player $reporter): array
    {
        try {
            return match ($type) {
                ReportedContentType::Player => $this->player($subjectId, $reporter),
                ReportedContentType::Result => $this->result($subjectId, $reporter),
                ReportedContentType::Listing => $this->listing($subjectId, $reporter),
            };
        } catch (PlayerNotFound | PuzzleSolvingTimeNotFound | SellSwapListItemNotFound) {
            throw new ReportedContentNotFound();
        }
    }

    /**
     * @return array{Player, string}
     * @throws PlayerNotFound
     */
    private function player(string $playerId, Player $reporter): array
    {
        $player = $this->playerRepository->get($playerId);

        if ($player->id->equals($reporter->id)) {
            throw new ReportedContentNotFound();
        }

        return [$player, self::lines([
            'Player' => self::playerLabel($player),
            'Country / city' => trim(($player->country ?? '') . ' ' . ($player->city ?? '')),
            'Bio' => $player->bio,
            'Avatar' => $player->avatar,
            'Facebook' => $player->facebook,
            'Instagram' => $player->instagram,
            'Twitch' => $player->twitch,
        ])];
    }

    /**
     * @return array{null|Player, string}
     * @throws PuzzleSolvingTimeNotFound
     */
    private function result(string $timeId, Player $reporter): array
    {
        $time = $this->puzzleSolvingTimeRepository->get($timeId);

        if ($time->canBeModifiedBy($reporter) || $time->player?->id->equals($reporter->id) === true) {
            throw new ReportedContentNotFound();
        }

        return [$time->player, self::lines([
            'Result of' => $time->player !== null ? self::playerLabel($time->player) : '(imported event result)',
            'Puzzle' => sprintf('%s (%d pieces)', $time->puzzle->name, $time->puzzle->piecesCount),
            'Time (seconds)' => $time->secondsToSolve !== null ? (string) $time->secondsToSolve : null,
            'Comment' => $time->comment,
            'Finish photo' => $time->finishedPuzzlePhoto,
        ])];
    }

    /**
     * @return array{Player, string}
     * @throws SellSwapListItemNotFound
     */
    private function listing(string $itemId, Player $reporter): array
    {
        $item = $this->sellSwapListItemRepository->get($itemId);

        if ($item->player->id->equals($reporter->id)) {
            throw new ReportedContentNotFound();
        }

        return [$item->player, self::lines([
            'Seller' => self::playerLabel($item->player),
            'Puzzle' => sprintf('%s (%d pieces)', $item->puzzle->name, $item->puzzle->piecesCount),
            'Listing' => sprintf('%s, %s, price %s', $item->listingType->value, $item->condition->value, $item->price ?? '-'),
            'Comment' => $item->comment,
        ])];
    }

    private static function playerLabel(Player $player): string
    {
        return sprintf('%s (#%s, %s)', $player->name ?? '-', $player->code, $player->id->toString());
    }

    /**
     * @param array<string, null|string> $lines
     */
    private static function lines(array $lines): string
    {
        $text = [];

        foreach ($lines as $label => $value) {
            if ($value !== null && trim($value) !== '') {
                $text[] = $label . ': ' . $value;
            }
        }

        return implode("\n", $text);
    }
}
