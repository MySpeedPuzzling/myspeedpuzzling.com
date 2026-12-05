<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Twig;

use SpeedPuzzling\Web\Services\Native\NativeSnapshotPolicy;
use Twig\Extension\AbstractExtension;
use Twig\TwigFunction;

/**
 * `native_snapshot_cache_control()`: the page's `turbo-cache-control` value (base.html.twig) - `no-cache` on the web and
 * for every page not in class A (NativeSnapshotPolicy). A function, not a global: worker mode serves many requests.
 */
final class NativeSnapshotTwigExtension extends AbstractExtension
{
    public function __construct(
        readonly private NativeSnapshotPolicy $policy,
    ) {
    }

    /**
     * @return array<TwigFunction>
     */
    public function getFunctions(): array
    {
        return [
            new TwigFunction('native_snapshot_cache_control', $this->policy->turboCacheControl(...)),
        ];
    }
}
