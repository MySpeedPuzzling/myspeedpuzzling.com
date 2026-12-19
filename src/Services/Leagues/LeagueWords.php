<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\Leagues;

use SpeedPuzzling\Web\Value\League\LeagueSeasonWord;
use Symfony\Component\Translation\TranslatableMessage;
use Symfony\Contracts\Translation\TranslatableInterface;
use Symfony\Contracts\Translation\TranslatorInterface;
use Symfony\Component\Translation\TranslatorBagInterface;

/**
 * The one way to a league text that names a date of the season (docs/features/leagues/moving-divisions.md Part 4):
 * a league calls it a week (default) or a round (`league.rules` `seasonWord`). Every text that says week has a twin under
 * `league_round.<its key>` in every locale - a closed choice, never a typed word (Czech, Japanese … decline it). Here the
 * twin is picked when the league says round and the key has one; any other key (and every key of a week league) stays
 * as it is, so a week league renders exactly as before. Strategies' messages (explain(), summary() …) never know the
 * league: message() maps them, and the messages in their parameters, after the fact.
 *
 * Twig: `league_trans` (LeagueWordsTwigExtension). LeagueSeasonWordTest checks the twins (same placeholders and plural
 * parts in every locale) and that league templates never translate a twinned key directly.
 */
readonly final class LeagueWords
{
    public const string ROUND_ROOT = 'league_round';
    private const string DOMAIN = 'messages';
    // The twins are written in English first: a key twinned there is twinned in every locale (LeagueSeasonWordTest)
    private const string SOURCE_LOCALE = 'en';

    public function __construct(
        private TranslatorInterface $translator,
    ) {
    }

    /**
     * The key to translate for this league - its `round` twin when it has one.
     */
    public function id(string $id, LeagueSeasonWord $word, null|string $domain = null): string
    {
        if ($word === LeagueSeasonWord::Week || ($domain ?? self::DOMAIN) !== self::DOMAIN || !$this->translator instanceof TranslatorBagInterface) {
            return $id;
        }

        $twin = self::ROUND_ROOT . '.' . $id;

        return $this->translator->getCatalogue(self::SOURCE_LOCALE)->defines($twin, self::DOMAIN) ? $twin : $id;
    }

    /**
     * The same message in the league's word - its parameters that are messages too.
     */
    public function message(TranslatableMessage $message, LeagueSeasonWord $word): TranslatableMessage
    {
        if ($word === LeagueSeasonWord::Week) {
            return $message;
        }

        $parameters = array_map(
            fn (mixed $parameter): mixed => $parameter instanceof TranslatableMessage ? $this->message($parameter, $word) : $parameter,
            $message->getParameters(),
        );

        return new TranslatableMessage($this->id($message->getMessage(), $word, $message->getDomain()), $parameters, $message->getDomain());
    }

    /**
     * A key or a message translated in the league's word.
     *
     * @param array<string, mixed> $parameters for a key
     */
    public function trans(string|TranslatableInterface $message, LeagueSeasonWord $word, array $parameters = [], null|string $domain = null, null|string $locale = null): string
    {
        if ($message instanceof TranslatableMessage) {
            return $this->message($message, $word)->trans($this->translator, $locale);
        }

        if ($message instanceof TranslatableInterface) {
            return $message->trans($this->translator, $locale);
        }

        return $this->translator->trans($this->id($message, $word, $domain), $parameters, $domain, $locale);
    }
}
