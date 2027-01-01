<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services;

use SpeedPuzzling\Web\Results\PlayerProfile;
use SpeedPuzzling\Web\Services\LiveCard\LiveCardPushSwitch;
use SpeedPuzzling\Web\Services\PuzzleQa\PuzzleQaFeature;
use SpeedPuzzling\Web\Services\ResultSocial\CommentsVisibility;
use SpeedPuzzling\Web\Services\ResultSocial\ReactionsVisibility;
use SpeedPuzzling\Web\Services\Xp\XpFeatureGate;
use SpeedPuzzling\Web\Value\NotificationKind;
use SpeedPuzzling\Web\Value\NotificationTopic;

/**
 * The kinds of notifications a player has settings for (docs/features/notifications.md "Settings"): all but those of a
 * feature that is hidden from them - they switched applause or comments off, it is not there yet, or not on this device
 * (the lock screen's cards are the apps'). What is not shown is
 * not saved either, its stored value stays (docs/features/home-feed/phase-4-comments.md).
 */
readonly final class ShownNotificationKinds
{
    public function __construct(
        private ReactionsVisibility $reactionsVisibility,
        private CommentsVisibility $commentsVisibility,
        private PuzzleQaFeature $puzzleQaFeature,
        private XpFeatureGate $xpFeatureGate,
        private PlatformDetector $platformDetector,
        private LiveCardPushSwitch $liveCardPushSwitch,
    ) {
    }

    /**
     * @return list<NotificationKind>
     */
    public function of(PlayerProfile $player, null|NotificationTopic $topic = null): array
    {
        $reactionsShown = $this->reactionsVisibility->forViewer();
        $commentsShown = $this->commentsVisibility->forViewer();
        $puzzleQaVisible = $this->puzzleQaFeature->isVisible();
        $activityEmailShown = $this->xpFeatureGate->isVisibleFor($player);
        $sendsCards = $this->liveCardPushSwitch->isOn;
        $appHasCards = $this->platformDetector->hasBridgeComponent(PlatformDetector::LIVE_CARD_COMPONENT);

        return array_values(array_filter(
            NotificationKind::cases(),
            static fn (NotificationKind $kind): bool => ($topic === null || $kind->topic() === $topic)
                && match (true) {
                    $kind === NotificationKind::ActivityEmail => $activityEmailShown,
                    // Only our pushes bring the card of a round
                    $kind === NotificationKind::LockScreenCompetitions => $appHasCards && $sendsCards,
                    $kind->lockScreen() !== null => $appHasCards,
                    default => $kind->push()?->shownFor($reactionsShown, $commentsShown, $puzzleQaVisible) ?? true,
                },
        ));
    }
}
