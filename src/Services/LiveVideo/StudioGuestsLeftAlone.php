<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\LiveVideo;

use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use SpeedPuzzling\Web\Entity\StudioInvite;
use SpeedPuzzling\Web\Exceptions\StudioInviteNotFound;
use SpeedPuzzling\Web\Message\EndStudioGuest;
use SpeedPuzzling\Web\Repository\StudioInviteRepository;
use SpeedPuzzling\Web\Results\EndedStudioGuest;
use SpeedPuzzling\Web\Services\OnlineRounds\OnlinePresence;
use SpeedPuzzling\Web\Value\OnlineEventSigns;
use SpeedPuzzling\Web\Value\RoundClock;
use SpeedPuzzling\Web\Value\StudioInviteStatus;
use SpeedPuzzling\Web\Value\StudioPlace;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\HandledStamp;

/**
 * A guest left alone in the studio (venue.md §2.6 "A host who is gone"): only the host's studio page joins the studio
 * room, and while somebody is on air it reads the round's invitations every 3 s (console_invites.js OPEN_POLL_MS) - that
 * read is the sign of a host in the studio (`?page=studio`, never the control room's console: it is in the hall). Without
 * one for ALONE_AFTER_MS since the later of the guest's Join and the last such read, the guest is ended like after a
 * "Thank you" (EndStudioGuest without a host, StudioLiveUpdates::ended()) - their page says thank you, nothing of a lost
 * connection, and a host back on the page invites again.
 *
 * No cron and no poll of its own: the guest's own stage read (ApiStageController, ≤ 30 s while finished) asks - one read
 * of the signal store per read, a statement only for somebody on air in a studio. Judged like a guest who is gone
 * (OnlineEventSigns): measured until the event's last sign of life, never until now, and an outage gives everybody the
 * whole time again - a silence of everybody is ours. Nothing known of the event (redis-state emptied or down) ends nobody.
 * The signals live in the studio's signal store (StudioInviteSignal) under keys of their own, raised by the Join
 * (ApiStudioAnswerController) and the studio page's read; nothing clears the guest's on an end - the first look at the
 * row does (one statement, once), and it runs out after SIGNAL_SECONDS anyway.
 */
final readonly class StudioGuestsLeftAlone
{
    // Over the studio page's 3 s, a reload, a laptop asleep for a moment and a hidden tab's timers slowed to once a minute
    public const int ALONE_AFTER_MS = 180_000;
    private const int SIGNAL_SECONDS = 12 * 3600;
    private const string PAGE = 'page';

    public function __construct(
        private StudioInviteSignal $studioInviteSignal,
        private StudioInviteRepository $studioInviteRepository,
        private OnlinePresence $onlinePresence,
        private MessageBusInterface $messageBus,
        private StudioLiveUpdates $studioLiveUpdates,
        private ClockInterface $clock,
        private LoggerInterface $logger,
    ) {
    }

    /**
     * The host's studio page read the round's invitations
     */
    public function hostLooked(string $roundId): void
    {
        $this->studioInviteSignal->raise(self::hostKey($roundId), self::PAGE, (string) RoundClock::milliseconds($this->clock->now()), self::SIGNAL_SECONDS);
    }

    /**
     * The guest's page reads the stage: ends them when they are alone in a studio
     */
    public function endIfAlone(string $competitionId, string $participantId): void
    {
        $inviteId = $this->studioInviteSignal->open(self::guestKey($competitionId), $participantId);

        if ($inviteId === null) {
            return;
        }

        try {
            $invite = $this->studioInviteRepository->get($inviteId);
        } catch (StudioInviteNotFound) {
            $this->studioInviteSignal->clear(self::guestKey($competitionId), $participantId, $inviteId);

            return;
        }

        if ($invite->status !== StudioInviteStatus::Joined || $invite->place !== StudioPlace::Studio || $invite->answeredAt === null) {
            $this->studioInviteSignal->clear(self::guestKey($competitionId), $participantId, $inviteId);

            return;
        }

        if ($this->isAlone($invite, $competitionId, $participantId) === false) {
            return;
        }

        try {
            $ended = $this->messageBus->dispatch(new EndStudioGuest($inviteId, null))->last(HandledStamp::class)?->getResult();
        } catch (StudioInviteNotFound) {
            return;
        }

        if ($ended instanceof EndedStudioGuest) {
            $this->studioLiveUpdates->ended($ended->invite, $ended->wasOnAir);
        }
    }

    /**
     * On air in the studio (its Join committed) - the stage read looks for it
     */
    public function joined(StudioInvite $invite): void
    {
        $this->studioInviteSignal->raise(
            self::guestKey($invite->round->competition->id->toString()),
            $invite->participant->id->toString(),
            $invite->id->toString(),
            self::SIGNAL_SECONDS,
        );
    }

    private function isAlone(StudioInvite $invite, string $competitionId, string $participantId): bool
    {
        if ($invite->answeredAt === null) {
            return false;
        }

        $sinceMs = RoundClock::milliseconds($invite->answeredAt);
        $hostMs = $this->studioInviteSignal->open(self::hostKey($invite->round->id->toString()), self::PAGE);

        if ($hostMs !== null && ctype_digit($hostMs)) {
            $sinceMs = max($sinceMs, (int) $hostMs);
        }

        if (RoundClock::milliseconds($this->clock->now()) - $sinceMs <= self::ALONE_AFTER_MS) {
            return false;
        }

        try {
            $signs = $this->onlinePresence->lastSeenOfPeople($competitionId, [$participantId])->signs;
        } catch (\Throwable $e) {
            $this->logger->info('Whether a studio guest is alone could not be read', ['exception' => $e]);

            return false;
        }

        return self::aloneUntil($signs, $sinceMs);
    }

    /**
     * Like OnlineEventSigns::isGone() with ALONE_AFTER_MS: until the event's last sign of life, and every outage that began
     * before the time was over gives it whole again after its end
     */
    private static function aloneUntil(OnlineEventSigns $signs, int $sinceMs): bool
    {
        if ($signs->aliveMs === null) {
            return false;
        }

        $sinceMs = max($sinceMs, $signs->sinceMs ?? $sinceMs);
        $aloneAfterMs = $sinceMs + self::ALONE_AFTER_MS;

        foreach ($signs->outages as [$begin, $end]) {
            if ($end > $sinceMs && $begin < $aloneAfterMs) {
                $aloneAfterMs = $end + self::ALONE_AFTER_MS;
            }
        }

        return $signs->aliveMs > $aloneAfterMs;
    }

    private static function guestKey(string $competitionId): string
    {
        return 'studio-guest:' . strtolower($competitionId);
    }

    private static function hostKey(string $roundId): string
    {
        return 'studio-host:' . strtolower($roundId);
    }
}
