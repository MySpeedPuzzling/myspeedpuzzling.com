<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use DateTimeImmutable;
use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Entity\Membership;
use SpeedPuzzling\Web\Entity\Player;
use SpeedPuzzling\Web\Exceptions\MembershipNotFound;
use SpeedPuzzling\Web\Message\RecordPlayerActivity;
use SpeedPuzzling\Web\Repository\MembershipRepository;
use SpeedPuzzling\Web\Repository\PlayerActivityDayRepository;
use SpeedPuzzling\Web\Repository\PlayerAppRepository;
use SpeedPuzzling\Web\Repository\PlayerRepository;
use SpeedPuzzling\Web\Value\AppUserType;
use SpeedPuzzling\Web\Value\Platform;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler]
readonly final class RecordPlayerActivityHandler
{
    public function __construct(
        private PlayerRepository $playerRepository,
        private PlayerActivityDayRepository $playerActivityDayRepository,
        private PlayerAppRepository $playerAppRepository,
        private MembershipRepository $membershipRepository,
        private ClockInterface $clock,
    ) {
    }

    public function __invoke(RecordPlayerActivity $message): void
    {
        // Lookup only, never create - a session whose player is gone records nothing
        $player = $this->playerRepository->findByUserId($message->userId);

        if ($player === null) {
            return;
        }

        $now = $this->clock->now();

        // Before today's row below, which would look like an earlier day in the app
        if ($message->platform->isNativeApp()) {
            $this->recordApp($player, $message->platform, $message->appVersion, $now);
        }

        $this->playerActivityDayRepository->recordActivity($player->id, $now, $message->platform, $message->device);
    }

    private function recordApp(Player $player, Platform $platform, null|string $version, DateTimeImmutable $now): void
    {
        $firstSeenAt = $now;
        $startedAs = null;

        if ($this->playerAppRepository->exists($player->id, $platform) === false) {
            // In the app before player_app existed: the true first day, and who they were that day is not known any more
            $earlier = $this->playerActivityDayRepository->firstSeenInApp($player->id, $platform);
            $firstSeenAt = $earlier ?? $now;
            $startedAs = $earlier === null ? AppUserType::of($player, $this->membershipOf($player), $now) : null;
        }

        $this->playerAppRepository->recordSeen($player->id, $platform, $now, $firstSeenAt, $version, $startedAs);
    }

    private function membershipOf(Player $player): null|Membership
    {
        try {
            return $this->membershipRepository->getByPlayerId($player->id->toString());
        } catch (MembershipNotFound) {
            return null;
        }
    }
}
