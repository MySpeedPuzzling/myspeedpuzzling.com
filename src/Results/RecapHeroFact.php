<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

/**
 * One fact under the time on the result page: `kind` names its texts (result_page.fact.<kind>.value / .label)
 */
readonly final class RecapHeroFact
{
    /**
     * @param array<string, int|string> $parameters
     * @param list<float|int> $numbers what its small picture draws (templates/result_page/_fact_picture.html.twig)
     */
    public function __construct(
        public string $kind,
        public array $parameters = [],
        public array $numbers = [],
    ) {
    }
}
