<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

/**
 * Where a store purchase was made. App Review and TestFlight buy in Apple's sandbox against our production server,
 * Google's license testers make `testPurchase` purchases - both are recorded as `sandbox` (H §12.2, V1-PLAN §5.2).
 */
enum StoreEnvironment: string
{
    case Production = 'production';
    case Sandbox = 'sandbox';
}
