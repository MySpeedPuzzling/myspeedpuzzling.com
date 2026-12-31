<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Twig;

use SpeedPuzzling\Web\Services\NamesInWords;
use Twig\Extension\AbstractExtension;
use Twig\TwigFilter;

/**
 * `{{ people|map(p => p.label)|names_in_words }}` - "Eva, Tom and Ida"
 */
final class NamesInWordsTwigExtension extends AbstractExtension
{
    public function __construct(
        private readonly NamesInWords $namesInWords,
    ) {
    }

    /**
     * @return array<TwigFilter>
     */
    public function getFilters(): array
    {
        return [
            new TwigFilter('names_in_words', $this->inWords(...)),
        ];
    }

    /**
     * @param iterable<string> $names
     */
    public function inWords(iterable $names): string
    {
        return $this->namesInWords->of(iterator_to_array($names, false));
    }
}
