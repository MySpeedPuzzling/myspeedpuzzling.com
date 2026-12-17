<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use SpeedPuzzling\Web\Exceptions\PlayerNotFound;
use SpeedPuzzling\Web\Message\EditFeaturesOptions;
use SpeedPuzzling\Web\Repository\NotificationRepository;
use SpeedPuzzling\Web\Repository\PlayerRepository;
use SpeedPuzzling\Web\Value\NotificationType;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler]
readonly final class EditFeaturesOptionsHandler
{
    public function __construct(
        private PlayerRepository $playerRepository,
        private NotificationRepository $notificationRepository,
    ) {
    }

    /**
     * @throws PlayerNotFound
     */
    public function __invoke(EditFeaturesOptions $message): void
    {
        $player = $this->playerRepository->get($message->playerId);

        if ($message->streakOptedOut !== null) {
            $player->changeStreakOptedOut($message->streakOptedOut);
        }

        if ($message->rankingOptedOut !== null) {
            $player->changeRankingOptedOut($message->rankingOptedOut);
        }

        if ($message->timePredictionsOptedOut !== null) {
            $player->changeTimePredictionsOptedOut($message->timePredictionsOptedOut);
        }

        if ($message->experienceSystemOptedOut !== null) {
            $player->changeExperienceSystemOptedOut($message->experienceSystemOptedOut);
        }

        if ($message->karmaOptedOut !== null) {
            $player->changeKarmaOptedOut($message->karmaOptedOut);
        }

        if ($message->achievementsOptedOut !== null) {
            $player->changeAchievementsOptedOut($message->achievementsOptedOut);
        }

        // "Hide comments" / "Hide applause" (docs/features/home-feed/phase-4-comments.md "The opt-out rules"): nothing
        // is deleted; switching one back on brings that type's rows back read (D-switch-on-read)
        if ($message->commentsOptedOut !== null && $message->commentsOptedOut !== $player->commentsOptedOut) {
            if ($message->commentsOptedOut === false) {
                $this->notificationRepository->markTypesReadForPlayer($message->playerId, [NotificationType::ResultComments, NotificationType::ResultCommentReplies]);
            }

            $player->changeCommentsOptedOut($message->commentsOptedOut);
        }

        if ($message->reactionsOptedOut !== null && $message->reactionsOptedOut !== $player->reactionsOptedOut) {
            if ($message->reactionsOptedOut === false) {
                $this->notificationRepository->markTypesReadForPlayer($message->playerId, [NotificationType::ResultReactions]);
            }

            $player->changeReactionsOptedOut($message->reactionsOptedOut);
        }
    }
}
