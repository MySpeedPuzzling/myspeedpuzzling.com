<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Twig;

use SpeedPuzzling\Web\Services\Sentry\SentryErrorCode;
use Twig\Extension\AbstractExtension;
use Twig\TwigFunction;

/**
 * `sentry_error_code()` - the id of the Sentry event this request sent, for the error pages (SentryErrorCode), or null.
 */
final class SentryErrorCodeTwigExtension extends AbstractExtension
{
    public function __construct(
        readonly private SentryErrorCode $errorCode,
    ) {
    }

    /**
     * @return array<TwigFunction>
     */
    public function getFunctions(): array
    {
        return [
            new TwigFunction('sentry_error_code', $this->errorCode->ofThisRequest(...)),
        ];
    }
}
