<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use Psr\Clock\ClockInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\OnlineBroadcastSeat;
use SpeedPuzzling\Web\Exceptions\OnlineStageRefused;
use SpeedPuzzling\Web\Message\AddBroadcastSeat;
use SpeedPuzzling\Web\Repository\CompetitionRepository;
use SpeedPuzzling\Web\Repository\OnlineBroadcastSeatRepository;
use SpeedPuzzling\Web\Repository\OnlineStageSettingsRepository;
use SpeedPuzzling\Web\Repository\PlayerRepository;
use SpeedPuzzling\Web\Services\OnlineRounds\OnlinePeopleDirectory;
use SpeedPuzzling\Web\Services\Stage\StageDays;
use SpeedPuzzling\Web\Value\PlayerDisplayName;
use SpeedPuzzling\Web\Value\StageRefusal;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * A commentator seat added (AddBroadcastSeat, venue-parts.md §3 "As built: B" B3). Refused (OnlineStageRefused): an
 * unknown day, "Broadcast" off, the day's seats taken, a host who is not one of the event's hosts in its video rooms
 * (OnlinePeopleDirectory's `hosts` - who ever opened a host page of the event with live video) or who has a seat that
 * day, a seat without a label (a link seat; a host's whose profile is private - their name is never put on a stream
 * unasked). The seat's number in the hall is random (`k:{publicId}`), nothing of ours.
 */
#[AsMessageHandler]
readonly final class AddBroadcastSeatHandler
{
    public const int LABEL_MAX_LENGTH = 60;

    public function __construct(
        private StageDays $stageDays,
        private OnlineStageSettingsRepository $settingsRepository,
        private OnlineBroadcastSeatRepository $seatRepository,
        private OnlinePeopleDirectory $peopleDirectory,
        private CompetitionRepository $competitionRepository,
        private PlayerRepository $playerRepository,
        private ClockInterface $clock,
    ) {
    }

    /**
     * @throws OnlineStageRefused
     */
    public function __invoke(AddBroadcastSeat $message): void
    {
        $day = $this->stageDays->ofScope($message->competitionId, $message->scope)
            ?? throw new OnlineStageRefused(StageRefusal::UnknownDay);

        if ($this->settingsRepository->switchesOf($message->competitionId)->broadcastEnabled === false) {
            throw new OnlineStageRefused(StageRefusal::BroadcastOff);
        }

        $date = StageDays::dateOf($day);
        $seats = $this->seatRepository->activeOfDay($message->competitionId, $date);

        if (count($seats) >= OnlineBroadcastSeatRepository::MAX_SEATS_A_DAY) {
            throw new OnlineStageRefused(StageRefusal::SeatsFull);
        }

        $label = self::label($message->label);
        $host = null;

        if ($message->hostPlayerId !== null) {
            $hostId = strtolower($message->hostPlayerId);
            $known = null;

            foreach ($this->peopleDirectory->of($message->competitionId)['hosts'] as $one) {
                if ($one['playerId'] === $hostId) {
                    $known = $one;
                }
            }

            if ($known === null) {
                throw new OnlineStageRefused(StageRefusal::NotAHost);
            }

            foreach ($seats as $seat) {
                if ($seat->host !== null && strtolower($seat->host->id->toString()) === $hostId) {
                    throw new OnlineStageRefused(StageRefusal::AlreadySeated);
                }
            }

            $label ??= $known['isPrivate'] ? null : PlayerDisplayName::of($known['playerName'], $known['playerCode']);
            $host = $this->playerRepository->get($hostId);
        } elseif ($message->tokenHash === null) {
            throw new OnlineStageRefused(StageRefusal::NotForThisStage);
        }

        if ($label === null) {
            throw new OnlineStageRefused(StageRefusal::SeatLabelMissing);
        }

        $this->seatRepository->save(new OnlineBroadcastSeat(
            Uuid::fromString($message->seatId),
            $this->competitionRepository->get($message->competitionId),
            $date,
            $host,
            $label,
            $host === null ? $message->tokenHash : null,
            bin2hex(random_bytes(8)),
            $this->clock->now(),
        ));
    }

    /**
     * The label as typed, trimmed and cut to LABEL_MAX_LENGTH characters - null when nothing is left
     */
    public static function label(null|string $typed): null|string
    {
        $label = trim(preg_replace('/\s+/u', ' ', (string) $typed) ?? '');

        return $label === '' ? null : mb_substr($label, 0, self::LABEL_MAX_LENGTH);
    }
}
