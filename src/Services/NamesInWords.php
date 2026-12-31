<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services;

use IntlListFormatter;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * "Eva, Tom and Ida", in the language of the page. English the British way, as its dates are (DateLocale)
 */
readonly final class NamesInWords
{
    public function __construct(
        private TranslatorInterface $translator,
    ) {
    }

    /**
     * @param list<string> $names
     */
    public function of(array $names): string
    {
        return $names === [] ? '' : (string) new IntlListFormatter(DateLocale::of($this->translator->getLocale()))->format($names);
    }
}
