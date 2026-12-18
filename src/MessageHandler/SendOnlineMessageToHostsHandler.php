<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use Psr\Clock\ClockInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\OnlineMessage;
use SpeedPuzzling\Web\Exceptions\OnlineMessageRefused;
use SpeedPuzzling\Web\Message\SendOnlineMessageToHosts;
use SpeedPuzzling\Web\Repository\CompetitionParticipantRepository;
use SpeedPuzzling\Web\Repository\CompetitionParticipantRoundRepository;
use SpeedPuzzling\Web\Repository\CompetitionRoundRepository;
use SpeedPuzzling\Web\Repository\OnlineMessageRepository;
use SpeedPuzzling\Web\Repository\OnlineRoundRepository;
use SpeedPuzzling\Web\Value\OnlineMessageChannel;
use SpeedPuzzling\Web\Value\OnlineMessageKind;
use SpeedPuzzling\Web\Value\RoundClock;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * A puzzler's message to the hosts (docs/features/online-competitions/venue-parts.md §2 "Message the hosts"). It writes
 * one online_message row and nothing else - **never a result**: no entry, no online entry, no event of the round; a host
 * reads it and saves in the review or at the results desk.
 *
 * - A repeat of the same id by the same participant changes nothing (the page sends a message kept offline again) and
 *   counts against no limit; the id of somebody else's message is refused (`taken`).
 * - The round must be one of the event's online rounds; the participant one of the event's.
 * - `text` only for a typed message: trimmed, not empty, at most OnlineMessage::MAX_TEXT_LENGTH characters - never cut.
 * - Limits per participant and round, so a phone cannot flood the hosts: MAX_PER_MINUTE within a minute
 *   (`too_many_now` - the page keeps it and tries later), MAX_PER_ROUND in all (`too_many_in_round` - given up).
 * - The claimed moment is kept as the page sent it (a message kept offline keeps its moment - not ClickMoment's 5 s
 *   bound): only one ahead of the server's time (a wrong clock) or older than MAX_CLAIM_AGE_MS is no moment (null).
 */
#[AsMessageHandler]
readonly final class SendOnlineMessageToHostsHandler
{
    public const int MAX_PER_MINUTE = 5;
    public const int MAX_PER_ROUND = 30;
    public const int MAX_CLAIM_AGE_MS = 12 * 3_600_000;
    // A tap a hair ahead of the arrival: the two clocks' estimates differ by a few milliseconds
    public const int CLAIM_AHEAD_TOLERANCE_MS = 1_000;

    public function __construct(
        private OnlineMessageRepository $messageRepository,
        private CompetitionRoundRepository $roundRepository,
        private OnlineRoundRepository $onlineRoundRepository,
        private CompetitionParticipantRepository $participantRepository,
        private CompetitionParticipantRoundRepository $participantRoundRepository,
        private ClockInterface $clock,
    ) {
    }

    /**
     * @return bool true for a new message, false for a repeat
     * @throws OnlineMessageRefused
     */
    public function __invoke(SendOnlineMessageToHosts $message): bool
    {
        if (Uuid::isValid($message->messageId) === false) {
            throw new OnlineMessageRefused('invalid');
        }

        $existing = $this->messageRepository->find($message->messageId);

        if ($existing !== null) {
            if ($existing->participant?->id->toString() !== strtolower($message->participantId)) {
                throw new OnlineMessageRefused('taken');
            }

            return false;
        }

        $kind = OnlineMessageKind::tryFrom($message->kind) ?? throw new OnlineMessageRefused('invalid');
        $text = self::text($kind, $message->text);

        $round = $this->roundRepository->get($message->roundId);
        $competitionId = strtolower($message->competitionId);

        if ($round->competition->id->toString() !== $competitionId || $this->onlineRoundRepository->ofRound($round->id->toString()) === null) {
            throw new OnlineMessageRefused('not_in_round');
        }

        $participant = $this->participantRepository->getOfCompetition($competitionId, $message->participantId);
        $roundId = $round->id->toString();
        $participantId = $participant->id->toString();
        $now = $this->clock->now();

        if ($this->messageRepository->countToHostsSince($participantId, $roundId, null) >= self::MAX_PER_ROUND) {
            throw new OnlineMessageRefused('too_many_in_round');
        }

        if ($this->messageRepository->countToHostsSince($participantId, $roundId, $now->modify('-60 seconds')) >= self::MAX_PER_MINUTE) {
            throw new OnlineMessageRefused('too_many_now');
        }

        $entry = $message->entryId !== null ? $this->participantRoundRepository->find($message->entryId) : null;

        if ($entry === null || $entry->round->id->toString() !== $roundId) {
            $entry = $this->participantRoundRepository->findOfParticipantInRound($participantId, $roundId);
        }

        $this->messageRepository->save(new OnlineMessage(
            id: Uuid::fromString($message->messageId),
            competition: $round->competition,
            round: $round,
            channel: OnlineMessageChannel::ToHosts,
            kind: $kind,
            participant: $participant,
            entry: $entry,
            author: null,
            text: $text,
            claimedMs: self::claimedMs($message->claimedMs, RoundClock::milliseconds($now)),
            receivedAt: $now,
        ));

        return true;
    }

    /**
     * @throws OnlineMessageRefused
     */
    public static function text(OnlineMessageKind $kind, null|string $text): null|string
    {
        if ($kind !== OnlineMessageKind::Text) {
            return null;
        }

        $text = trim((string) $text);

        if ($text === '') {
            throw new OnlineMessageRefused('empty');
        }

        if (mb_strlen($text) > OnlineMessage::MAX_TEXT_LENGTH) {
            throw new OnlineMessageRefused('too_long');
        }

        return $text;
    }

    private static function claimedMs(null|int $claimedMs, int $nowMs): null|int
    {
        if ($claimedMs === null || $claimedMs > $nowMs + self::CLAIM_AHEAD_TOLERANCE_MS || $claimedMs < $nowMs - self::MAX_CLAIM_AGE_MS) {
            return null;
        }

        return min($claimedMs, $nowMs);
    }
}
