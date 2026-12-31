<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use DateTimeImmutable;
use Psr\Clock\ClockInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\RoundCard;
use SpeedPuzzling\Web\Message\DeliverRoundCards;
use SpeedPuzzling\Web\Message\LookAtRoundCard;
use SpeedPuzzling\Web\Query\GetRoundCard;
use SpeedPuzzling\Web\Query\GetRoundCardPhones;
use SpeedPuzzling\Web\Repository\CompetitionRoundRepository;
use SpeedPuzzling\Web\Repository\RoundCardRepository;
use SpeedPuzzling\Web\Results\RoundCardFacts;
use SpeedPuzzling\Web\Results\RoundCardPerson;
use SpeedPuzzling\Web\Results\RoundCardPhone;
use SpeedPuzzling\Web\Services\LiveCard\LiveCardPushSwitch;
use SpeedPuzzling\Web\Services\LiveCard\RoundCards;
use SpeedPuzzling\Web\Value\PushPlatform;
use SpeedPuzzling\Web\Value\RoundCardNews;
use SpeedPuzzling\Web\Value\RoundCardPhase;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\DelayStamp;

/**
 * One look at a round (docs/features/mobile-apps/push-notifications.md "The card of a round"). A moved clock and published results are
 * told at once, everything else at most once a minute, nothing when nothing changed. The look plans the next one - in a minute,
 * or right at the start or the end - so a scheduled start, another table, a new name or a joined person need no hook of their
 * own. One chain per round: a look planned before the last one does nothing.
 */
#[AsMessageHandler]
readonly final class LookAtRoundCardHandler
{
    public const int EVERY_SECONDS = 60;

    public function __construct(
        private GetRoundCard $getRoundCard,
        private GetRoundCardPhones $getRoundCardPhones,
        private RoundCardRepository $roundCardRepository,
        private CompetitionRoundRepository $roundRepository,
        private RoundCards $roundCards,
        private LiveCardPushSwitch $switch,
        private MessageBusInterface $messageBus,
        private ClockInterface $clock,
    ) {
    }

    public function __invoke(LookAtRoundCard $message): void
    {
        if ($this->switch->isOn === false) {
            return;
        }

        $facts = $this->getRoundCard->facts($message->roundId);

        if ($facts === null) {
            // Deleted, its row with it: the cards on the iPhones are found by their id
            $this->deliver($message->roundId, RoundCardNews::Over, 0, $this->getRoundCardPhones->of($message->roundId, []));

            return;
        }

        $card = $this->roundCardRepository->findOfRound($facts->roundId);

        if ($message->plannedFor !== null && $card?->nextLookAt?->getTimestamp() !== $message->plannedFor) {
            return;
        }

        $now = $this->clock->now();
        $nowMs = (int) $now->format('Uv');
        $people = $this->getRoundCard->people($facts->roundId);
        $phones = $this->getRoundCardPhones->of($facts->roundId, array_keys($people));

        if ($facts->clock === null || $facts->clock->isGoneAt($nowMs)) {
            $this->end($card, $facts, $phones);

            return;
        }

        $clock = $facts->clock;
        $isReminder = $message->remindedPlayerIds !== [] && $clock->phase === RoundCardPhase::Waiting;
        $isStart = $clock->phase === RoundCardPhase::Running && in_array($card?->saidPhase, [null, RoundCardPhase::Waiting], true);

        if ($card === null) {
            // Nobody has a card yet, and nobody could
            if ($phones === []) {
                return;
            }

            $card = new RoundCard(Uuid::uuid7(), $this->roundRepository->get($facts->roundId));
            $this->roundCardRepository->save($card);
        }

        if ($card->saidPhase === null && $isReminder === false && $isStart === false) {
            // No card before the reminder. A start that is counted down to comes without anybody pressing anything
            if ($clock->startsAtMs !== null && $clock->startsAtMs > $nowMs) {
                $this->lookAgain($card, $now, $clock->startsAtMs);
            } else {
                $card->end();
            }

            return;
        }

        $strangers = array_values(array_filter($phones, static fn (RoundCardPhone $phone): bool => isset($people[$phone->playerId]) === false));
        $theirs = array_values(array_filter($phones, static fn (RoundCardPhone $phone): bool => isset($people[$phone->playerId])));
        $withCard = array_values(array_filter($theirs, static fn (RoundCardPhone $phone): bool => $phone->onlyStarts === false));
        $hash = $this->hashOf($facts, $people, $phones);
        $isClockChange = $card->saidClock !== null && $card->saidClock !== $clock->key();
        $isDetailsChange = $hash !== $card->saidHash
            && ($card->saidAt === null || $now->getTimestamp() - $card->saidAt->getTimestamp() >= self::EVERY_SECONDS);

        $isFirst = $card->saidPhase === null;
        $reminded = $isReminder ? array_map(strtolower(...), $message->remindedPlayerIds) : [];
        $isReminded = static fn (RoundCardPhone $phone): bool => in_array($phone->playerId, $reminded, true);

        if ($isFirst || $isStart || $isClockChange || $isDetailsChange) {
            $card->say($clock, $hash, $now);

            if ($isStart) {
                $this->deliver($facts->roundId, RoundCardNews::Started, $card->revision, $theirs);
            } elseif ($isFirst === false) {
                $this->deliver(
                    $facts->roundId,
                    $isClockChange ? RoundCardNews::Clock : RoundCardNews::Details,
                    $card->revision,
                    array_values(array_filter($withCard, static fn (RoundCardPhone $phone): bool => $isReminded($phone) === false)),
                );
            }
        }

        $this->deliver($facts->roundId, RoundCardNews::Reminder, $card->revision, array_values(array_filter($theirs, $isReminded)));

        // Not in the round any more, switched off, or the event is not public now
        $this->deliver($facts->roundId, RoundCardNews::Over, $card->revision, $strangers);

        $this->lookAgain($card, $now, $clock->nextTurnMs($nowMs));
    }

    /**
     * @param list<RoundCardPhone> $phones
     */
    private function end(null|RoundCard $card, RoundCardFacts $facts, array $phones): void
    {
        if ($card === null) {
            return;
        }

        $wasSaid = $card->saidPhase !== null;
        $card->end();

        if ($wasSaid) {
            // Android takes a card away whose time is over; one that lost its clock it has to be told of
            $this->deliver($facts->roundId, RoundCardNews::Over, $card->revision, array_values(array_filter(
                $phones,
                static fn (RoundCardPhone $phone): bool => $phone->onlyStarts === false && ($phone->platform === PushPlatform::Ios || $facts->clock === null),
            )));
        }
    }

    private function lookAgain(RoundCard $card, DateTimeImmutable $now, int $turnMs): void
    {
        $isWatched = $card->saidPhase === null;
        $at = $isWatched ? intdiv($turnMs, 1000) : min($now->getTimestamp() + self::EVERY_SECONDS, intdiv($turnMs, 1000));

        $card->lookAgainAt(new DateTimeImmutable('@' . $at));
        // Whole seconds, like the queue's and the column's: it never comes before its moment
        $this->messageBus->dispatch(new LookAtRoundCard($card->round->id->toString(), $at), [new DelayStamp(max(0, $at - $now->getTimestamp()) * 1000)]);
    }

    /**
     * @param array<string, RoundCardPerson> $people
     * @param list<RoundCardPhone> $phones
     */
    private function hashOf(RoundCardFacts $facts, array $people, array $phones): string
    {
        $official = $this->roundCards->official($facts);
        $cards = [];

        foreach ($phones as $phone) {
            $person = $people[$phone->playerId] ?? null;

            if ($person !== null) {
                $cards[$phone->playerId] ??= $this->roundCards->compose($facts, $person, $official, 0);
            }
        }

        ksort($cards);

        return sha1(json_encode($cards, JSON_THROW_ON_ERROR));
    }

    /**
     * @param list<RoundCardPhone> $phones
     */
    private function deliver(string $roundId, RoundCardNews $news, int $revision, array $phones): void
    {
        foreach (array_chunk($phones, DeliverRoundCards::PHONES_AT_ONCE) as $chunk) {
            $this->messageBus->dispatch(new DeliverRoundCards(
                $roundId,
                $news,
                $revision,
                self::targets($chunk, PushPlatform::Ios),
                self::targets($chunk, PushPlatform::Android),
                $this->clock->now(),
            ));
        }
    }

    /**
     * @param list<RoundCardPhone> $phones
     * @return list<string>
     */
    private static function targets(array $phones, PushPlatform $platform): array
    {
        return array_values(array_map(
            static fn (RoundCardPhone $phone): string => $phone->targetId,
            array_filter($phones, static fn (RoundCardPhone $phone): bool => $phone->platform === $platform),
        ));
    }
}
