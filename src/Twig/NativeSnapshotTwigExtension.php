<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Twig;

use SpeedPuzzling\Web\Services\Native\NativeSnapshotPolicy;
use Twig\Extension\AbstractExtension;
use Twig\TwigFunction;

/**
 * `native_snapshot_cache_control()`: the page's `turbo-cache-control` value (base.html.twig) - `no-cache` on the web and
 * for every page not in class A or B (NativeSnapshotPolicy); `native_snapshot_refresh_meta()`: the refresh meta of a class B
 * page in the apps, nothing elsewhere (an expression, not an `if` block: Twig drops the newline after a block tag, and the
 * web's bytes must stay as they were). Functions, not globals: worker mode serves many requests.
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
            new TwigFunction('native_snapshot_refresh_meta', $this->refreshMeta(...), ['is_safe' => ['html']]),
        ];
    }

    private function refreshMeta(): string
    {
        return $this->policy->refreshesInPlace() ? NativeSnapshotPolicy::REFRESH_META : '';
    }
}
