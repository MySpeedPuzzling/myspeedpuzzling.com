<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Entity\LiveCardToken;
use SpeedPuzzling\Web\Entity\PushDevice;
use SpeedPuzzling\Web\Message\DeliverRoundCards;
use SpeedPuzzling\Web\Message\RemindOfRoundWithoutCard;
use SpeedPuzzling\Web\Message\RemoveLiveCardToken;
use SpeedPuzzling\Web\Message\RemovePushDevice;
use SpeedPuzzling\Web\Query\GetRoundCard;
use SpeedPuzzling\Web\Repository\LiveCardTokenRepository;
use SpeedPuzzling\Web\Repository\PushDeviceRepository;
use SpeedPuzzling\Web\Repository\RoundCardRepository;
use SpeedPuzzling\Web\Results\OfficialRoundEntrants;
use SpeedPuzzling\Web\Results\RoundCardFacts;
use SpeedPuzzling\Web\Results\RoundCardPerson;
use SpeedPuzzling\Web\Services\LiveCard\LiveCardPushSwitch;
use SpeedPuzzling\Web\Services\LiveCard\RoundCards;
use SpeedPuzzling\Web\Services\Push\ApnsClient;
use SpeedPuzzling\Web\Services\Push\FcmClient;
use SpeedPuzzling\Web\Value\LiveCardDelivery;
use SpeedPuzzling\Web\Value\LiveCardEvent;
use SpeedPuzzling\Web\Value\LiveCardPush;
use SpeedPuzzling\Web\Services\Push\PushDeliveryResult;
use SpeedPuzzling\Web\Value\RoundCardNews;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\DelayStamp;

/**
 * News of a round's card to many phones at once, each in the words of its player and by the rules of this moment. A busy provider
 * is tried again for the phones that failed only - a second start would be a second alert on all the others.
 */
#[AsMessageHandler]
readonly final class DeliverRoundCardsHandler
{
    // Apple ends a card after 8 hours by itself; a phone that was offline takes the newest change within that
    private const string EXPIRES_IN = '+8 hours';

    // Seconds until each further try
    private const array TRIED_AGAIN_AFTER = [30, 120, 480];

    public function __construct(
        private GetRoundCard $getRoundCard,
        private RoundCards $roundCards,
        private RoundCardRepository $roundCardRepository,
        private LiveCardTokenRepository $liveCardTokenRepository,
        private PushDeviceRepository $pushDeviceRepository,
        private LiveCardPushSwitch $switch,
        private ApnsClient $apnsClient,
        private FcmClient $fcmClient,
        private MessageBusInterface $messageBus,
        private ClockInterface $clock,
    ) {
    }

    public function __invoke(DeliverRoundCards $message): void
    {
        $expiresAt = $message->createdAt->modify(self::EXPIRES_IN);

        if ($this->switch->isOn === false || $expiresAt <= $this->clock->now()) {
            return;
        }

        $revision = $this->roundCardRepository->findOfRound($message->roundId)->revision ?? $message->revision;

        // Changed again since: that change has a message of its own. A start is never left out, an update brings no card
        if ($revision > $message->revision && in_array($message->news, [RoundCardNews::Clock, RoundCardNews::Details], true)) {
            return;
        }

        $tokens = $this->liveCardTokenRepository->findAllByIds($message->cardTokenIds);
        $devices = $this->pushDeviceRepository->findAllByIds($message->deviceIds);
        $facts = $this->getRoundCard->facts($message->roundId);
        $people = $facts !== null ? $this->getRoundCard->people($message->roundId, array_values(array_unique(array_map(
            static fn (LiveCardToken|PushDevice $phone): string => $phone->player->id->toString(),
            [...$tokens, ...$devices],
        )))) : [];
        $official = $facts !== null ? $this->roundCards->official($facts) : null;

        $toApple = [];
        $toGoogle = [];

        foreach ($tokens as $token) {
            $push = $this->push($message, $facts, $people, $official, $token, $token->cardId === LiveCardToken::STARTS_CARDS, $revision);

            if ($push !== null) {
                $toApple[$token->id->toString()] = new LiveCardDelivery($token->token, $token->environment, $push);
            }
        }

        foreach ($devices as $device) {
            $push = $this->push($message, $facts, $people, $official, $device, $message->news->starts(), $revision);

            if ($push !== null) {
                $toGoogle[$device->id->toString()] = new LiveCardDelivery($device->token, $device->environment, $push);
            }
        }

        $failedTokens = $this->settleTokens($message, $tokens, $toApple, $this->apnsClient->sendLiveCards($toApple, $expiresAt));
        $failedDevices = $this->settleDevices($toGoogle, $this->fcmClient->sendLiveCards($toGoogle, $expiresAt));
        $wait = self::TRIED_AGAIN_AFTER[$message->attempt] ?? null;

        if ($wait !== null && ($failedTokens !== [] || $failedDevices !== [])) {
            $this->messageBus->dispatch(
                new DeliverRoundCards($message->roundId, $message->news, $message->revision, $failedTokens, $failedDevices, $message->createdAt, $message->attempt + 1),
                [new DelayStamp($wait * 1000)],
            );
        }
    }

    /**
     * @param array<string, RoundCardPerson> $people
     * @param bool $isNew the phone has no card of this round yet, or may have none
     */
    private function push(DeliverRoundCards $message, null|RoundCardFacts $facts, array $people, null|OfficialRoundEntrants $official, LiveCardToken|PushDevice $phone, bool $isNew, int $revision): null|LiveCardPush
    {
        $person = $people[strtolower($phone->player->id->toString())] ?? null;
        $card = $facts !== null && $person !== null && $message->news !== RoundCardNews::Over
            ? $this->roundCards->compose($facts, $person, $official, $revision)
            : null;

        if ($facts !== null && $person !== null && $card !== null) {
            return $isNew && $message->news->starts() === false ? null : $this->roundCards->push($card, $facts, $person, $message->news, $isNew);
        }

        if ($isNew) {
            return null;
        }

        // Android keeps an end in mind and would not take the card of a round that is started again: its time is over instead
        return new LiveCardPush(
            $phone instanceof PushDevice ? LiveCardEvent::Update : LiveCardEvent::End,
            $this->roundCards->gone($message->roundId, $facts, $phone->player->locale, $revision),
        );
    }

    /**
     * @param list<LiveCardToken> $tokens
     * @param array<string, LiveCardDelivery> $sent
     * @param array<string, PushDeliveryResult> $results
     * @return list<string> to be tried again
     */
    private function settleTokens(DeliverRoundCards $message, array $tokens, array $sent, array $results): array
    {
        $failed = [];
        $isLastTry = isset(self::TRIED_AGAIN_AFTER[$message->attempt]) === false;

        foreach ($tokens as $token) {
            $id = $token->id->toString();
            $result = $results[$id] ?? null;

            if ($result === null) {
                continue;
            }

            if ($result === PushDeliveryResult::Transient && $isLastTry === false) {
                $failed[] = $id;
                continue;
            }

            if ($result === PushDeliveryResult::DeadToken || ($result === PushDeliveryResult::Delivered && $sent[$id]->push->event === LiveCardEvent::End)) {
                $this->messageBus->dispatch(new RemoveLiveCardToken($id, $token->token));
            }

            if ($message->news === RoundCardNews::Reminder && in_array($result, [PushDeliveryResult::DeadToken, PushDeliveryResult::Refused, PushDeliveryResult::Transient], true)) {
                $this->messageBus->dispatch(new RemindOfRoundWithoutCard($message->roundId, $token->player->id->toString(), $token->installationId));
            }
        }

        return $failed;
    }

    /**
     * @param array<string, LiveCardDelivery> $sent
     * @param array<string, PushDeliveryResult> $results
     * @return list<string> to be tried again
     */
    private function settleDevices(array $sent, array $results): array
    {
        $failed = [];

        foreach ($results as $id => $result) {
            if ($result === PushDeliveryResult::Transient) {
                $failed[] = $id;
            } elseif ($result === PushDeliveryResult::DeadToken) {
                $this->messageBus->dispatch(new RemovePushDevice($id, $sent[$id]->token));
            }
        }

        return $failed;
    }
}
