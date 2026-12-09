<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Twig;

use SpeedPuzzling\Web\Services\ResultSocial\CommentsFeature;
use SpeedPuzzling\Web\Services\ResultSocial\CommentsVisibility;
use SpeedPuzzling\Web\Services\ResultSocial\ReactionsVisibility;
use Twig\Extension\AbstractExtension;
use Twig\TwigFunction;

/**
 * The Twig decision points of phase 4 (docs/features/home-feed/phase-4-comments.md "The decision points"):
 * `comments_shown()` / `reactions_shown()` = the flag AND the viewer not opted out - every comments / applause surface
 * asks these; `comments_visible()` = the FEED_COMMENTS flag alone (the "Hide comments" switch, "Your comments").
 * `reactions_visible()` (ResultSocialTwigExtension) keeps meaning the FEED_REACTIONS flag (Share, og tags, "faster").
 */
final class ResultCommentsTwigExtension extends AbstractExtension
{
    public function __construct(
        readonly private CommentsFeature $commentsFeature,
        readonly private CommentsVisibility $commentsVisibility,
        readonly private ReactionsVisibility $reactionsVisibility,
    ) {
    }

    /**
     * @return array<TwigFunction>
     */
    public function getFunctions(): array
    {
        return [
            new TwigFunction('comments_visible', $this->commentsFeature->isVisible(...)),
            new TwigFunction('comments_shown', $this->commentsVisibility->forViewer(...)),
            new TwigFunction('reactions_shown', $this->reactionsVisibility->forViewer(...)),
        ];
    }
}
