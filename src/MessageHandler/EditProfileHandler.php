<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Exceptions\PlayerAvatarUnreadable;
use SpeedPuzzling\Web\Exceptions\PlayerNotFound;
use SpeedPuzzling\Web\Message\EditProfile;
use SpeedPuzzling\Web\Message\SignalOnlinePeopleChanged;
use SpeedPuzzling\Web\Repository\PlayerRepository;
use SpeedPuzzling\Web\Services\PlayerAvatarStorage;
use SpeedPuzzling\Web\Value\BirthYear;
use SpeedPuzzling\Web\Value\TimezoneIdentifier;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\DispatchAfterCurrentBusStamp;

#[AsMessageHandler]
readonly final class EditProfileHandler
{
    public function __construct(
        private PlayerRepository $playerRepository,
        private ClockInterface $clock,
        private PlayerAvatarStorage $avatarStorage,
        private MessageBusInterface $messageBus,
    ) {
    }

    /**
     * @throws PlayerNotFound
     * @throws PlayerAvatarUnreadable
     */
    public function __invoke(EditProfile $message): void
    {
        $player = $this->playerRepository->get($message->playerId);
        $avatarPath = $player->avatar;

        if ($message->avatar !== null) {
            $avatarPath = $this->avatarStorage->store($player, $message->avatar);
        }

        $player->changeProfile(
            name: $message->name,
            city: $message->city,
            country: $message->country,
            avatar: $avatarPath,
            bio: $message->bio,
            facebook: $message->facebook,
            instagram: $message->instagram,
            twitch: $message->twitch,
        );

        // An online event's open pages
        $this->messageBus->dispatch(new SignalOnlinePeopleChanged($player->id->toString()), [new DispatchAfterCurrentBusStamp()]);

        // Cleared on purpose, or a listed zone; anything else leaves the stored value as it was
        if ($message->timezone === null || trim($message->timezone) === '') {
            $player->changeTimezone(null);
        } else {
            $timezone = TimezoneIdentifier::normalize($message->timezone);

            // Unchanged: the field shows a stored zone ICU does not know as its same-clock one - the exact one stays
            if ($timezone !== null && $timezone !== TimezoneIdentifier::normalize($player->timezone)) {
                $player->changeTimezone($timezone);
            }
        }

        // Removed on purpose, or an allowed year; anything else leaves the stored value as it was
        $now = $this->clock->now();

        if ($message->birthYear === null || BirthYear::isAllowed($message->birthYear, $now)) {
            $player->changeBirthYear($message->birthYear, $now);
        }
    }
}
