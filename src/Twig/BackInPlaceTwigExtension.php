<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Twig;

use SpeedPuzzling\Web\Services\Sandbox\SandboxMode;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Twig\Extension\AbstractExtension;
use Twig\TwigFunction;

/**
 * Back on the web returns to the old place in a list (assets/back_in_place.js): everywhere but on production, until it was
 * tried on a real iPhone on the sandbox (docs/features/feature_flags.md "Back on the web").
 */
final class BackInPlaceTwigExtension extends AbstractExtension
{
    public function __construct(
        readonly private SandboxMode $sandboxMode,
        #[Autowire(param: 'kernel.environment')]
        readonly private string $environment,
    ) {
    }

    /**
     * @return array<TwigFunction>
     */
    public function getFunctions(): array
    {
        return [
            new TwigFunction('back_in_place', $this->backInPlace(...)),
        ];
    }

    public function backInPlace(): bool
    {
        return $this->sandboxMode->on || $this->environment !== 'prod';
    }
}
