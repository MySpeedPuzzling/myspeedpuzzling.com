<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Twig;

use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;
use SpeedPuzzling\Web\Value\LineUpKind;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Twig\Extension\AbstractExtension;
use Twig\TwigFunction;

/**
 * Links that say which tab the puzzle page's estimate card opens on (docs/features/pair-team-predictions/README.md "Which
 * tab opens").
 */
final class EstimateCardTwigExtension extends AbstractExtension
{
    public function __construct(
        readonly private RetrieveLoggedUserProfile $retrieveLoggedUserProfile,
        readonly private UrlGeneratorInterface $urlGenerator,
    ) {
    }

    /**
     * @return array<TwigFunction>
     */
    public function getFunctions(): array
    {
        return [
            new TwigFunction('puzzle_path_from_result', $this->puzzlePathFromResult(...)),
            new TwigFunction('estimates_at', $this->estimatesAt(...)),
        ];
    }

    /**
     * The puzzle of a result, the card on that result's kind - only for a member with pairs/teams, the plain address for
     * everybody else (guests and crawlers included).
     *
     * @param null|int|string $result the result's puzzling type ('solo', 'duo', 'team') or how many people solved it
     */
    public function puzzlePathFromResult(string $puzzleId, null|int|string $result): string
    {
        $viewer = $this->retrieveLoggedUserProfile->getProfile();
        $kind = match (true) {
            is_int($result) => LineUpKind::ofSize($result),
            $result === 'solo' => LineUpKind::Solo,
            $result === 'duo' => LineUpKind::Pair,
            $result === 'team' => LineUpKind::Team,
            default => null,
        };

        if ($kind === null || $viewer === null || $viewer->activeMembership === false || $viewer->hasLineUps === false || $viewer->timePredictionsOptedOut) {
            return $this->urlGenerator->generate('puzzle_detail', ['puzzleId' => $puzzleId]);
        }

        return $this->urlGenerator->generate('puzzle_detail', [
            'puzzleId' => $puzzleId,
            'estimates_result' => $kind->value,
            'estimates_at' => $this->estimatesAt(),
        ]);
    }

    /**
     * The viewer's last choice of a tab a link knows about (EstimateCardRequest::isOver()) - not the time of the render, so
     * a page stays the same between two loads
     */
    public function estimatesAt(): int
    {
        return $this->retrieveLoggedUserProfile->getProfile()?->estimateCardTabChosenAt?->getTimestamp() ?? 0;
    }
}
