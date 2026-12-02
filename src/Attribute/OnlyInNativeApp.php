<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Attribute;

use Attribute;

/**
 * The mirror of #[NotInNativeApp]: a route only an app may call - the in-app purchase endpoints (H §12.1, §16.1).
 * NativeAppPurchaseGuardSubscriber answers 404 to a web browser, and to an app whose user agent does not advertise
 * `$bridgeComponent` (an older binary that cannot buy) - the gate is the reviewed binary's user agent, never a server
 * flag (Apple 2.5.19, D7).
 */
#[Attribute(Attribute::TARGET_CLASS | Attribute::TARGET_METHOD)]
final readonly class OnlyInNativeApp
{
    public function __construct(
        public null|string $bridgeComponent = null,
    ) {
    }
}
