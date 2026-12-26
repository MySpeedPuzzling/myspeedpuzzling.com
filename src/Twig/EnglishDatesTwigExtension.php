<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Twig;

use DateTimeInterface;
use DateTimeZone;
use Locale;
use SpeedPuzzling\Web\Services\DateLocale;
use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Twig\Environment;
use Twig\Extension\AbstractExtension;
use Twig\Extra\Intl\IntlExtension;
use Twig\TwigFilter;

/**
 * Twig's own `format_date`, `format_datetime` and `format_time`, with English dates the British way (DateLocale): the page
 * says `|format_date('medium')` as before and prints "8 Oct 2026". Registered after Twig's, so these are the ones used.
 */
#[AutoconfigureTag('twig.extension', ['priority' => -100])]
final class EnglishDatesTwigExtension extends AbstractExtension
{
    public function __construct(
        #[Autowire(service: 'twig.extension.intl')]
        readonly private IntlExtension $intl,
        readonly private DateLocale $dateLocale,
    ) {
    }

    /**
     * @return array<TwigFilter>
     */
    public function getFilters(): array
    {
        return [
            new TwigFilter('format_datetime', $this->formatDateTime(...), ['needs_environment' => true]),
            new TwigFilter('format_date', $this->formatDate(...), ['needs_environment' => true]),
            new TwigFilter('format_time', $this->formatTime(...), ['needs_environment' => true]),
        ];
    }

    public function formatDateTime(Environment $env, null|DateTimeInterface|string|int $date, null|string $dateFormat = null, null|string $timeFormat = null, string $pattern = '', null|DateTimeZone|string|false $timezone = null, null|string $calendar = null, null|string $locale = null): string
    {
        return $this->intl->formatDateTime($env, is_int($date) ? (string) $date : $date, $dateFormat, $timeFormat, $pattern, $timezone, $calendar, $this->dateLocale->shown($locale ?? Locale::getDefault()));
    }

    public function formatDate(Environment $env, null|DateTimeInterface|string|int $date, null|string $dateFormat = null, string $pattern = '', null|DateTimeZone|string|false $timezone = null, null|string $calendar = null, null|string $locale = null): string
    {
        return $this->formatDateTime($env, $date, $dateFormat, 'none', $pattern, $timezone, $calendar, $locale);
    }

    public function formatTime(Environment $env, null|DateTimeInterface|string|int $date, null|string $timeFormat = null, string $pattern = '', null|DateTimeZone|string|false $timezone = null, null|string $calendar = null, null|string $locale = null): string
    {
        return $this->formatDateTime($env, $date, 'none', $timeFormat, $pattern, $timezone, $calendar, $locale);
    }
}
