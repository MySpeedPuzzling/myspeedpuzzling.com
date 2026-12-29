<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use Psr\Clock\ClockInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\OnlineGiveaway;
use SpeedPuzzling\Web\Entity\OnlineGiveawayPrize;
use SpeedPuzzling\Web\Entity\OnlineGiveawayWinner;
use SpeedPuzzling\Web\Exceptions\OnlineGiveawayNotFound;
use SpeedPuzzling\Web\Exceptions\OnlineGiveawayRefused;
use SpeedPuzzling\Web\Message\SaveOnlineGiveaway;
use SpeedPuzzling\Web\Repository\CompetitionRepository;
use SpeedPuzzling\Web\Repository\OnlineGiveawayRepository;
use SpeedPuzzling\Web\Repository\PlayerRepository;
use SpeedPuzzling\Web\Services\OnlineGiveaways\OnlineGiveawayTurns;
use SpeedPuzzling\Web\Value\OnlineGiveawayPool;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * A giveaway created or changed (docs/features/online-competitions/venue-parts.md §6 "Steps" 1-2). Everything is
 * checked before the first write (OnlineGiveawayRefused, nothing written): a title, 1-20 prizes with a name and 1-999
 * pieces; a prize somebody was drawn with (also a replaced winner - the history) is never deleted, and no prize falls
 * below the pieces its winners hold. A change of the pool or the names taken out counts for the next draws only.
 */
#[AsMessageHandler]
readonly final class SaveOnlineGiveawayHandler
{
    public function __construct(
        private OnlineGiveawayRepository $giveawayRepository,
        private CompetitionRepository $competitionRepository,
        private PlayerRepository $playerRepository,
        private ClockInterface $clock,
    ) {
    }

    /**
     * @throws OnlineGiveawayRefused
     * @throws OnlineGiveawayNotFound
     */
    public function __invoke(SaveOnlineGiveaway $message): void
    {
        $competition = $this->competitionRepository->get($message->competitionId);
        $competitionId = $competition->id->toString();
        $title = trim($message->title);

        if ($title === '') {
            throw new OnlineGiveawayRefused('no_title');
        }

        if (mb_strlen($title) > OnlineGiveaway::TITLE_MAX_LENGTH) {
            throw new OnlineGiveawayRefused('title_too_long');
        }

        $prizes = self::prizes($message->prizes);
        $pool = OnlineGiveawayPool::tryFrom($message->pool) ?? OnlineGiveawayPool::Came;
        $excluded = array_values(array_unique(array_map(
            strtolower(...),
            array_filter($message->excludedParticipantIds, static fn (string $id): bool => Uuid::isValid($id)),
        )));
        sort($excluded);

        $giveaway = $this->giveawayRepository->find($message->giveawayId);

        if ($giveaway !== null && $giveaway->competition->id->toString() !== $competitionId) {
            throw new OnlineGiveawayNotFound();
        }

        if ($giveaway?->isRemoved() === true) {
            throw new OnlineGiveawayRefused('removed');
        }

        $existing = [];
        $winners = [];

        if ($giveaway !== null) {
            foreach ($this->giveawayRepository->prizesOf($giveaway) as $prize) {
                $existing[$prize->id->toString()] = $prize;
            }

            $winners = $this->giveawayRepository->winnersOf($giveaway);
        }

        // Every check before the first write
        $kept = [];

        foreach ($prizes as $prize) {
            if ($prize['id'] !== null && isset($existing[$prize['id']])) {
                $kept[$prize['id']] = true;
                $held = $existing[$prize['id']]->pieces - OnlineGiveawayTurns::piecesLeft($existing[$prize['id']], $winners);

                if ($prize['pieces'] < $held) {
                    throw new OnlineGiveawayRefused('prize_in_use');
                }
            }
        }

        foreach ($existing as $id => $prize) {
            if (!isset($kept[$id]) && array_any($winners, static fn (OnlineGiveawayWinner $winner): bool => $winner->prize !== null && $winner->prize->id->toString() === $id)) {
                throw new OnlineGiveawayRefused('prize_in_use');
            }
        }

        if ($giveaway === null) {
            $giveaway = new OnlineGiveaway(
                id: Uuid::isValid($message->giveawayId) ? Uuid::fromString(strtolower($message->giveawayId)) : Uuid::uuid7(),
                competition: $competition,
                title: $title,
                pool: $pool,
                repeatWinners: $message->repeatWinners,
                excludedParticipantIds: $excluded,
                createdAt: $this->clock->now(),
                createdBy: $this->playerRepository->get($message->hostPlayerId),
                includeOffline: $message->includeOffline,
            );
            $this->giveawayRepository->save($giveaway);
        } else {
            $giveaway->change($title, $pool, $message->repeatWinners, $excluded, $message->includeOffline);
        }

        foreach ($existing as $id => $prize) {
            if (!isset($kept[$id])) {
                $this->giveawayRepository->deletePrize($prize);
            }
        }

        foreach ($prizes as $position => $prize) {
            if ($prize['id'] !== null && isset($existing[$prize['id']])) {
                $existing[$prize['id']]->change($prize['label'], $prize['pieces'], $position);

                continue;
            }

            $this->giveawayRepository->savePrize(new OnlineGiveawayPrize(
                id: Uuid::uuid7(),
                giveaway: $giveaway,
                label: $prize['label'],
                pieces: $prize['pieces'],
                position: $position,
            ));
        }
    }

    /**
     * @param list<array{id: null|string, label: string, pieces: int}> $prizes
     * @return list<array{id: null|string, label: string, pieces: int}>
     * @throws OnlineGiveawayRefused
     */
    private static function prizes(array $prizes): array
    {
        $checked = [];

        foreach ($prizes as $prize) {
            $label = trim($prize['label']);

            if ($label === '') {
                continue;
            }

            if (mb_strlen($label) > OnlineGiveawayPrize::LABEL_MAX_LENGTH) {
                throw new OnlineGiveawayRefused('prize_name');
            }

            if ($prize['pieces'] < 1 || $prize['pieces'] > OnlineGiveawayPrize::MAX_PIECES) {
                throw new OnlineGiveawayRefused('prize_pieces');
            }

            $checked[] = [
                'id' => $prize['id'] !== null && Uuid::isValid($prize['id']) ? strtolower($prize['id']) : null,
                'label' => $label,
                'pieces' => $prize['pieces'],
            ];
        }

        if ($checked === []) {
            throw new OnlineGiveawayRefused('no_prize');
        }

        if (count($checked) > OnlineGiveawayPrize::MAX_PRIZES) {
            throw new OnlineGiveawayRefused('too_many_prizes');
        }

        return $checked;
    }
}
