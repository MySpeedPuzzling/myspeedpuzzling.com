<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use League\Flysystem\Filesystem;
use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Exceptions\PlayerNotFound;
use SpeedPuzzling\Web\Message\EditProfile;
use SpeedPuzzling\Web\Repository\PlayerRepository;
use SpeedPuzzling\Web\Services\ImageOptimizer;
use SpeedPuzzling\Web\Value\BirthYear;
use SpeedPuzzling\Web\Value\TimezoneIdentifier;
use SpeedPuzzling\Web\Value\UsState;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler]
readonly final class EditProfileHandler
{
    public function __construct(
        private PlayerRepository $playerRepository,
        private Filesystem $filesystem,
        private ClockInterface $clock,
        private ImageOptimizer $imageOptimizer,
    ) {
    }

    /**
     * @throws PlayerNotFound
     */
    public function __invoke(EditProfile $message): void
    {
        $player = $this->playerRepository->get($message->playerId);
        $avatarPath = $player->avatar;

        if ($message->avatar !== null) {
            $extension = $message->avatar->guessExtension();
            $timestamp = $this->clock->now()->getTimestamp();
            $avatarPath = "avatars/{$player->id->toString()}-$timestamp.$extension";

            $this->imageOptimizer->optimize($message->avatar->getPathname());

            // Stream is better because it is memory safe
            $stream = fopen($message->avatar->getPathname(), 'rb');
            $this->filesystem->writeStream($avatarPath, $stream);

            if (is_resource($stream)) {
                fclose($stream);
            }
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
            state: UsState::forCountry($message->country, $message->subdivisionCode),
        );

        // Cleared on purpose, or a listed zone; anything else leaves the stored value as it was
        if ($message->timezone === null || trim($message->timezone) === '') {
            $player->changeTimezone(null);
        } else {
            $timezone = TimezoneIdentifier::normalize($message->timezone);

            if ($timezone !== null) {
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
