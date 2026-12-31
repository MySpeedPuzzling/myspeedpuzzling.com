<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Twig;

use SpeedPuzzling\Web\Repository\QuietNoticeAnswerRepository;
use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;
use SpeedPuzzling\Web\Value\ContentDigestFrequency;
use SpeedPuzzling\Web\Value\QuietNotice;
use Twig\Extension\AbstractExtension;
use Twig\TwigFunction;

/**
 * `quiet_notice_to_offer(value)` - the signed-in player never said anything about this notice (docs/features/quiet-notices.md):
 * the only time notifications/_quiet_notice_offer.html.twig offers it
 */
final class QuietNoticeTwigExtension extends AbstractExtension
{
    public function __construct(
        readonly private RetrieveLoggedUserProfile $retrieveLoggedUserProfile,
        readonly private QuietNoticeAnswerRepository $quietNoticeAnswerRepository,
    ) {
    }

    /**
     * @return array<TwigFunction>
     */
    public function getFunctions(): array
    {
        return [
            new TwigFunction('quiet_notice_to_offer', $this->isToOffer(...)),
        ];
    }

    public function isToOffer(string $notice): bool
    {
        $player = $this->retrieveLoggedUserProfile->getProfile();

        if ($player === null) {
            return false;
        }

        $quietNotice = QuietNotice::from($notice);

        // The e-mail of the month says it already. The switch in the settings is there for them all the same
        if ($quietNotice === QuietNotice::MonthReady && $player->contentDigestFrequency === ContentDigestFrequency::Monthly) {
            return false;
        }

        return $this->quietNoticeAnswerRepository->find($player->playerId, $quietNotice) === null;
    }
}
