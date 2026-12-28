<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Exceptions\ModerationItemWithTheTeam;
use SpeedPuzzling\Web\Exceptions\PlayerNotFound;
use SpeedPuzzling\Web\Exceptions\SuspiciousTimeCaseChanged;
use SpeedPuzzling\Web\Exceptions\SuspiciousTimeCaseNotFound;
use SpeedPuzzling\Web\Message\KeepSolvingTimeSuspicious;
use SpeedPuzzling\Web\Message\RecalculateKarma;
use SpeedPuzzling\Web\Repository\PlayerRepository;
use SpeedPuzzling\Web\Repository\SuspiciousTimeCaseRepository;
use SpeedPuzzling\Web\Repository\SuspiciousTimeNoticeRepository;
use SpeedPuzzling\Web\Services\ModerationEscalationGuard;
use SpeedPuzzling\Web\Services\SuspiciousTimes\SuspicionFingerprint;
use SpeedPuzzling\Web\Services\SuspiciousTimes\SuspiciousTimeDecisionRecorder;
use SpeedPuzzling\Web\Value\EscalationSubject;
use SpeedPuzzling\Web\Value\SuspiciousTimeDecisionKind;
use SpeedPuzzling\Web\Value\SuspiciousTimeReplyAnswer;
use SpeedPuzzling\Web\Value\TimeVerificationPrivacy;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * "Keep it marked" on the "Player replied" tab (docs/features/suspicious-time-review.md, "Moderator queue"): the
 * time stays marked, every open reply of this mark - "The time is correct", or an edit that still looked off - is
 * answered "Stays marked" with the moderator's note (the review page and the next "Your results" e-mail show it), and
 * an edit is taken as reviewed.
 */
#[AsMessageHandler]
readonly final class KeepSolvingTimeSuspiciousHandler
{
    public function __construct(
        private SuspiciousTimeCaseRepository $suspiciousTimeCaseRepository,
        private SuspiciousTimeNoticeRepository $suspiciousTimeNoticeRepository,
        private ModerationEscalationGuard $moderationEscalationGuard,
        private PlayerRepository $playerRepository,
        private SuspiciousTimeDecisionRecorder $suspiciousTimeDecisionRecorder,
        private ClockInterface $clock,
        private MessageBusInterface $messageBus,
    ) {
    }

    /**
     * @throws SuspiciousTimeCaseNotFound
     * @throws PlayerNotFound
     * @throws SuspiciousTimeCaseChanged
     * @throws ModerationItemWithTheTeam
     */
    public function __invoke(KeepSolvingTimeSuspicious $message): void
    {
        // Read under the case's row lock: the scan or an edit holding it has written by then
        $case = $this->suspiciousTimeCaseRepository->getForUpdate($message->caseId);
        $moderator = $this->playerRepository->get($message->decidedById);

        // A private player's time is for admins only - a moderator never saw it (docs/features/suspicious-time-review.md)
        TimeVerificationPrivacy::assertShownTo($moderator, $case->time);
        $time = $case->time;
        $fingerprint = SuspicionFingerprint::ofTime($time);
        $now = $this->clock->now();

        if ($case->isMarked() === false || $fingerprint !== $message->seenFingerprint) {
            throw new SuspiciousTimeCaseChanged();
        }

        $openReplies = [];

        foreach ($this->suspiciousTimeNoticeRepository->findOfCase($case) as $notice) {
            if ($notice->isAbout($case) && $notice->awaitsAnswer()) {
                $openReplies[] = $notice;
            }
        }

        // Nothing waits for an answer any more - another moderator answered meanwhile
        if ($openReplies === [] && $case->playerEditedAt === null) {
            throw new SuspiciousTimeCaseChanged();
        }

        // Passed to the team by a moderator ("Not sure" on the "Player replied" tab) - only an admin answers it now
        $this->moderationEscalationGuard->assertDecidable(EscalationSubject::TimeCase, $message->caseId, $moderator);

        foreach ($openReplies as $notice) {
            $notice->answer(SuspiciousTimeReplyAnswer::Kept, $message->note, $now);
        }

        $case->keptAfterReply($fingerprint);

        $this->suspiciousTimeDecisionRecorder->recordAboutTime(
            SuspiciousTimeDecisionKind::KeptAfterReply,
            $time,
            $case,
            $moderator,
            $case->reasonsShown(),
            $message->note,
        );

        $this->messageBus->dispatch(RecalculateKarma::forPlayers($moderator));
    }
}
