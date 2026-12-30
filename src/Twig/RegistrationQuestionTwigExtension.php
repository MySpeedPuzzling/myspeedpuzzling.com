<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Twig;

use SpeedPuzzling\Web\Services\RegistrationQuestionLabels;
use Twig\Extension\AbstractExtension;
use Twig\TwigFunction;

/**
 * `registration_question_label(asked)`: the words of an organiser's own question; `registration_question_labels(form)`: of all
 * of a form, by field
 */
final class RegistrationQuestionTwigExtension extends AbstractExtension
{
    public function __construct(
        readonly private RegistrationQuestionLabels $labels,
    ) {
    }

    /**
     * @return array<TwigFunction>
     */
    public function getFunctions(): array
    {
        return [
            new TwigFunction('registration_question_label', $this->labels->of(...)),
            new TwigFunction('registration_question_labels', $this->labels->ofForm(...)),
        ];
    }
}
