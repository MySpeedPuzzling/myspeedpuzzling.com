<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Twig;

use SpeedPuzzling\Web\Services\OnlineRounds\OnlineMediaStores;
use SpeedPuzzling\Web\Services\OnlineRounds\OnlineTimelapseSettings;
use SpeedPuzzling\Web\Value\DarkModeAudience;
use SpeedPuzzling\Web\Value\LegalTextParts;
use Twig\Extension\AbstractExtension;
use Twig\TwigFilter;

/**
 * `{{ 'privacy_policy.content_v2'|trans({…})|legal_text_parts|raw }}` - the legal text with only the passages that are
 * true on this server (LegalTextParts): the privacy policy and the data deletion page.
 */
final class LegalTextTwigExtension extends AbstractExtension
{
    public function __construct(
        readonly private OnlineTimelapseSettings $onlineTimelapseSettings,
        readonly private OnlineMediaStores $onlineMediaStores,
        readonly private string $darkMode,
    ) {
    }

    /**
     * @return array<TwigFilter>
     */
    public function getFilters(): array
    {
        return [
            new TwigFilter('legal_text_parts', $this->parts(...)),
        ];
    }

    public function parts(string $text): string
    {
        return LegalTextParts::keep($text, [
            ...($this->onlineTimelapseSettings->isOn() ? [LegalTextParts::TIMELAPSE] : []),
            ...($this->onlineMediaStores->isDedicatedInCloudflareEu() ? [LegalTextParts::CLOUDFLARE_STORAGE] : []),
            ...(DarkModeAudience::fromSetting($this->darkMode) === DarkModeAudience::Everybody ? [LegalTextParts::DARK_LOOK] : []),
        ]);
    }
}
