<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\Conversation;
use SpeedPuzzling\Web\Entity\ConversationReport;
use SpeedPuzzling\Web\Entity\Player;
use SpeedPuzzling\Web\Exceptions\ConversationNotFound;
use SpeedPuzzling\Web\Exceptions\PlayerNotFound;
use SpeedPuzzling\Web\Message\ReportConversation;
use SpeedPuzzling\Web\Repository\ConversationReportRepository;
use SpeedPuzzling\Web\Repository\ConversationRepository;
use SpeedPuzzling\Web\Repository\PlayerRepository;
use SpeedPuzzling\Web\Value\PlayerDisplayName;
use SpeedPuzzling\Web\Value\ReportStatus;
use SpeedPuzzling\Web\Value\SupportContact;
use Symfony\Bridge\Twig\Mime\TemplatedEmail;
use Symfony\Component\Mailer\MailerInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

/**
 * "Report conversation" in a chat (docs/features/content-reports.md): stores the report and e-mails the moderation
 * address the same way as a report of a profile, result or listing (ReportContentHandler). The e-mail carries the
 * reporter's own words and who / what the chat is about - never the messages: they stay on the admin conversation log.
 * Every report is stored; the e-mail is held back while the same reporter has a recent pending report of the same chat
 * (resolving a report closes the reporter's other pending ones of that chat - ResolveReportHandler) and past the daily
 * limit of ReportContentHandler.
 */
#[AsMessageHandler]
readonly final class ReportConversationHandler
{
    // The form's textarea says 500 too - a hand-made POST is cut here
    public const int MAX_REASON_LENGTH = 500;

    // An older report still waiting does not hold the e-mail back - the team hears again, at most once a day
    private const string PENDING_HOLDS_EMAIL_FOR = '-1 day';

    public function __construct(
        private ConversationRepository $conversationRepository,
        private PlayerRepository $playerRepository,
        private ConversationReportRepository $conversationReportRepository,
        private ClockInterface $clock,
        private MailerInterface $mailer,
        private UrlGeneratorInterface $urlGenerator,
        private LoggerInterface $logger,
    ) {
    }

    /**
     * @throws ConversationNotFound
     * @throws PlayerNotFound
     */
    public function __invoke(ReportConversation $message): void
    {
        $conversation = $this->conversationRepository->get($message->conversationId);
        $reporter = $this->playerRepository->get($message->reporterId);

        // Verify reporter is a participant
        $isInitiator = $conversation->initiator?->id->toString() === $message->reporterId;
        $isParticipant = $isInitiator
            || $conversation->recipient?->id->toString() === $message->reporterId;

        if (!$isParticipant) {
            throw new ConversationNotFound();
        }

        $now = $this->clock->now();
        $dayAgo = $now->modify(self::PENDING_HOLDS_EMAIL_FOR);

        // Read before this report is stored: it must not count itself
        $alreadyWaiting = $this->conversationReportRepository->hasPendingFromSince($message->reporterId, $message->conversationId, $dayAgo);
        $overDailyLimit = $this->conversationReportRepository->countFromSince($message->reporterId, $now->modify('-1 day'))
            >= ReportContentHandler::MAX_REPORTS_PER_DAY;

        // Every report is stored and listed for the admins, as before
        $report = new ConversationReport(
            id: Uuid::uuid7(),
            conversation: $conversation,
            reporter: $reporter,
            reason: mb_substr(trim($message->reason), 0, self::MAX_REASON_LENGTH),
            status: ReportStatus::Pending,
            reportedAt: $now,
        );

        $this->conversationReportRepository->save($report);

        // ...but the team gets one e-mail while a recent report of this chat from this player waits, and none past the
        // daily limit of the other reports - re-reporting must not flood the support inbox
        if ($alreadyWaiting) {
            return;
        }

        if ($overDailyLimit) {
            $this->logger->info('Chat report over the daily e-mail limit stored without an e-mail', [
                'reporter_id' => $message->reporterId,
                'conversation_id' => $message->conversationId,
            ]);

            return;
        }

        $reportedPlayer = $isInitiator ? $conversation->recipient : $conversation->initiator;
        $reportedName = $reportedPlayer !== null
            ? PlayerDisplayName::of($reportedPlayer->name, $reportedPlayer->code)
            : self::deletedAccount($isInitiator ? $conversation->recipientName : $conversation->initiatorName);

        // The reporter's free text goes into the body only (escaped there), never into the subject
        $email = (new TemplatedEmail())
            ->to(SupportContact::EMAIL)
            ->subject('MySpeedPuzzling report: chat')
            ->htmlTemplate('emails/content_report.html.twig')
            ->context([
                'type' => 'chat',
                'reason' => null,
                'details' => $report->reason,
                'snapshotHeading' => 'The chat (no messages - read them on the admin conversation log)',
                'snapshot' => self::context($conversation, $reportedPlayer, $reportedName),
                'reporterName' => $reporter->name,
                'reporterCode' => $reporter->code,
                'reportedName' => $reportedName,
                'adminUrl' => $this->urlGenerator->generate(
                    'admin_report_detail',
                    ['reportId' => $report->id->toString()],
                    UrlGeneratorInterface::ABSOLUTE_URL,
                ),
                'linkText' => 'Open the report',
            ]);
        $email->getHeaders()->addTextHeader('X-Transport', 'transactional');

        $this->mailer->send($email);
    }

    private static function deletedAccount(null|string $storedName): string
    {
        return $storedName !== null && trim($storedName) !== ''
            ? $storedName . ' (deleted account)'
            : '(deleted account)';
    }

    /**
     * "Name (#CODE, id)", or "#CODE (id)" for a player without a name - the code once
     */
    private static function playerLabel(Player $player): string
    {
        $code = PlayerDisplayName::code($player->code);

        return $player->name !== null && trim($player->name) !== ''
            ? sprintf('%s (%s, %s)', $player->name, $code, $player->id->toString())
            : sprintf('%s (%s)', $code, $player->id->toString());
    }

    /**
     * Who and what the chat is about - no message text (the admin report page links to the conversation log)
     */
    private static function context(Conversation $conversation, null|Player $reportedPlayer, string $reportedName): string
    {
        $lines = [
            'Chat with: ' . ($reportedPlayer !== null ? self::playerLabel($reportedPlayer) : $reportedName),
            'Conversation: ' . $conversation->id->toString(),
            'Started: ' . $conversation->createdAt->format('Y-m-d'),
        ];

        if ($conversation->boxName !== null) {
            $lines[] = 'About the box: ' . $conversation->boxName;
        } elseif ($conversation->puzzle !== null) {
            $lines[] = sprintf('About the puzzle: %s (%d pieces)', $conversation->puzzle->name, $conversation->puzzle->piecesCount);
        }

        if ($conversation->sellSwapListItem !== null) {
            $lines[] = 'Marketplace listing: ' . $conversation->sellSwapListItem->id->toString();
        }

        return implode("\n", $lines);
    }
}
