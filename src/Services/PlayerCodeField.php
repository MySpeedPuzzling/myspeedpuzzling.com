<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services;

use SpeedPuzzling\Web\Exceptions\PlayerNotFound;
use Symfony\Component\Form\FormError;
use Symfony\Component\Form\FormInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * "Somebody else" of the windows that sell or reserve an offer: a name written by hand, or a player's code after a #. A code
 * nobody has is a slip of the finger, said under the field, never saved as a name or as nobody.
 */
readonly final class PlayerCodeField
{
    public function __construct(
        private LendBorrowParticipantParser $participantParser,
        private TranslatorInterface $translator,
    ) {
    }

    /**
     * @param FormInterface<mixed> $field
     */
    public function refuseUnknownCode(FormInterface $field): void
    {
        $typed = $field->getData();

        if ($field->isSubmitted() === false || is_string($typed) === false || str_starts_with($typed, '#') === false) {
            return;
        }

        try {
            $this->participantParser->parseAnybody($typed);
        } catch (PlayerNotFound) {
            $field->addError(new FormError($this->translator->trans('lend_borrow.flash.player_not_found')));
        }
    }
}
