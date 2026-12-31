<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Twig;

use SpeedPuzzling\Web\Services\ViewerIsKnown;
use Twig\Extension\AbstractExtension;
use Twig\TwigFunction;

/**
 * `viewer_is_known()`: false on an error page made before the sign-in was read - `logged_user.profile is null` means nothing there
 */
final class ViewerTwigExtension extends AbstractExtension
{
    public function __construct(
        readonly private ViewerIsKnown $viewerIsKnown,
    ) {
    }

    /**
     * @return array<TwigFunction>
     */
    public function getFunctions(): array
    {
        return [
            new TwigFunction('viewer_is_known', $this->viewerIsKnown->isKnown(...)),
        ];
    }
}
