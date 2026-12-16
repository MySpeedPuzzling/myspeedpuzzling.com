<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\ProfileLink;

use SpeedPuzzling\Web\Results\ProfileCardFacts;
use SpeedPuzzling\Web\Services\Card\CardVersion;
use SpeedPuzzling\Web\Services\PuzzlingTimeFormatter;
use SpeedPuzzling\Web\Value\CountryCode;
use SpeedPuzzling\Web\Value\PlainNumber;
use SpeedPuzzling\Web\Value\PlayerDisplayName;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * The words and the card address of a profile link's preview (docs/features/profile-link.md) - the same on the profile
 * page, on the small page chat apps get and on the card itself.
 */
readonly final class ProfileLinkPreview
{
    public function __construct(
        private TranslatorInterface $translator,
        private UrlGeneratorInterface $urlGenerator,
        private PuzzlingTimeFormatter $timeFormatter,
    ) {
    }

    public function title(ProfileCardFacts $facts, string $locale): string
    {
        $name = $facts->isPrivate
            ? $this->translator->trans('secret_puzzler_name', locale: $locale) . ' ' . PlayerDisplayName::code($facts->code)
            : $facts->displayName();

        return $this->translator->trans('player_profile.meta.title', ['%name%' => $name], locale: $locale);
    }

    public function description(ProfileCardFacts $facts, string $locale): string
    {
        if ($facts->isPrivate) {
            return $this->translator->trans('profile_link.private', locale: $locale) . ' · MySpeedPuzzling';
        }

        $country = CountryCode::fromCode($facts->country)?->localizedName($locale);
        $parts = [$country === null ? $facts->displayName() : sprintf('%s (%s)', $facts->displayName(), $country)];

        if ($facts->isNewcomer()) {
            $parts[] = $this->translator->trans('profile_link.newcomer', locale: $locale);
        }

        foreach ($this->figures($facts, $locale) as [$figure, $label]) {
            $parts[] = $figure . ' ' . $label;
        }

        if ($facts->median500Seconds !== null) {
            $parts[] = $this->translator->trans('profile_link.median', locale: $locale) . ' ' . $this->timeFormatter->plainTime($facts->median500Seconds);
        }

        return implode(' · ', [...$parts, 'MySpeedPuzzling']);
    }

    /**
     * @return list<array{string, string}> figure and label
     */
    public function cardFacts(ProfileCardFacts $facts, string $locale): array
    {
        $shown = $this->figures($facts, $locale);

        if ($facts->median500Seconds !== null) {
            $shown[] = [$this->timeFormatter->plainTime($facts->median500Seconds), $this->translator->trans('profile_link.median', locale: $locale)];
        }

        return $shown;
    }

    public function cardUrl(ProfileCardFacts $facts, string $locale): string
    {
        return $this->urlGenerator->generate('profile_card', [
            'playerId' => $facts->playerId,
            'cardLocale' => $locale,
            'version' => self::version($facts, $locale),
        ], UrlGeneratorInterface::ABSOLUTE_URL);
    }

    /**
     * What the card shows as a hash: another name, photo, code, number or privacy setting is another address
     */
    public static function version(ProfileCardFacts $facts, string $locale): string
    {
        $shown = $facts->isPrivate
            ? [ProfileCardRenderer::DRAWING, $locale, 'private']
            : [
                ProfileCardRenderer::DRAWING, $locale, $facts->displayName(), $facts->code, $facts->country, $facts->avatar,
                $facts->puzzles, $facts->pieces, $facts->median500Seconds,
            ];

        return substr(hash('xxh128', json_encode($shown, JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE)), 0, CardVersion::LENGTH);
    }

    /**
     * @return list<array{string, string}>
     */
    private function figures(ProfileCardFacts $facts, string $locale): array
    {
        if ($facts->isNewcomer()) {
            return [];
        }

        return [
            [PlainNumber::format($facts->puzzles, $locale), $this->translator->trans('profile_link.puzzles', ['%count%' => $facts->puzzles], locale: $locale)],
            [PlainNumber::format($facts->pieces, $locale), $this->translator->trans('profile_link.pieces', ['%count%' => $facts->pieces], locale: $locale)],
        ];
    }
}
