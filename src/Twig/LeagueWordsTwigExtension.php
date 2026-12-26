<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Twig;

use SpeedPuzzling\Web\Services\Leagues\LeagueWords;
use SpeedPuzzling\Web\Value\League\LeagueSeasonWord;
use SpeedPuzzling\Web\Value\ShortNames;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Contracts\Translation\TranslatableInterface;
use Twig\Error\RuntimeError;
use Twig\Extension\AbstractExtension;
use Twig\TwigFilter;
use Twig\TwigFunction;

/**
 * `league_trans` - `|trans` for a league text that may name a date of the season (LeagueWords, moving-divisions.md
 * Part 4): `{{ 'league_public.week'|league_trans({'%number%': 3}) }}`, `{{ line|league_trans }}` for a message. The
 * league's word comes from `season_word` (LeagueSeasonWord) in the template's context, or `word: …`. A template that
 * forgot it fails in debug (tests); in production it says week, as before.
 *
 * `names_fit_the_switch(names)` - a league's divisions or sides: the shared switch, or a button with the list (ShortNames).
 */
final class LeagueWordsTwigExtension extends AbstractExtension
{
    public function __construct(
        private readonly LeagueWords $leagueWords,
        #[Autowire('%kernel.debug%')]
        private readonly bool $debug,
    ) {
    }

    public function getFilters(): array
    {
        return [
            new TwigFilter('league_trans', $this->trans(...), ['needs_context' => true]),
        ];
    }

    public function getFunctions(): array
    {
        return [
            new TwigFunction('names_fit_the_switch', ShortNames::fitTheSwitch(...)),
        ];
    }

    /**
     * @param array<string, mixed> $context
     * @param array<string, mixed> $arguments
     *
     * @throws RuntimeError
     */
    public function trans(array $context, null|string|TranslatableInterface $message, array $arguments = [], null|string $domain = null, null|string $locale = null, null|LeagueSeasonWord $word = null): string
    {
        if ($message === null || $message === '') {
            return '';
        }

        $word ??= $context['season_word'] ?? null;

        if (!$word instanceof LeagueSeasonWord) {
            if ($this->debug) {
                throw new RuntimeError('league_trans needs the league\'s season_word (LeagueSeasonWord) in the context, or word: …');
            }

            $word = LeagueSeasonWord::Week;
        }

        return $this->leagueWords->trans($message, $word, $arguments, $domain, $locale);
    }
}
