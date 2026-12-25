<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\FormData;

use Symfony\Component\Validator\Constraints as Assert;

final class GenerateTableLayoutFormData
{
    public function __construct(
        #[Assert\NotNull(message: 'organizer_form.number_required')]
        #[Assert\Range(notInRangeMessage: 'organizer_form.number_range', min: 1, max: 20)]
        public null|int $numberOfRows = null,
        #[Assert\NotNull(message: 'organizer_form.number_required')]
        #[Assert\Range(notInRangeMessage: 'organizer_form.number_range', min: 1, max: 20)]
        public null|int $tablesPerRow = null,
        #[Assert\NotNull(message: 'organizer_form.number_required')]
        #[Assert\Range(notInRangeMessage: 'organizer_form.number_range', min: 1, max: 10)]
        public null|int $spotsPerTable = null,
    ) {
    }
}
