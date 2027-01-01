<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Twig;

use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Query\GetYearAgoResults;
use SpeedPuzzling\Web\Repository\QuietNoticeAnswerRepository;
use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;
use SpeedPuzzling\Web\Value\ContentDigestFrequency;
use SpeedPuzzling\Web\Value\QuietNotice;
use SpeedPuzzling\Web\Value\TimezoneIdentifier;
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
        readonly private GetYearAgoResults $getYearAgoResults,
        readonly private ClockInterface $clock,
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

        if ($this->quietNoticeAnswerRepository->find($player->playerId, $quietNotice) !== null) {
            return false;
        }

        // Nothing to remember yet: asked once there is
        return $quietNotice !== QuietNotice::YearAgo
            || $this->getYearAgoResults->hasAnyBefore($player->playerId, $this->clock->now()->setTimezone(TimezoneIdentifier::daysOf($player->timezone, $player->country))->modify('-1 year'));
    }
}
