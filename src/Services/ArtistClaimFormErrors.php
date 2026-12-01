<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services;

use SpeedPuzzling\Web\Entity\ArtistClaim;
use SpeedPuzzling\Web\Exceptions\ArtistClaimRefused;
use SpeedPuzzling\Web\FormData\ArtistClaimFormData;
use Symfony\Component\Form\FormError;
use Symfony\Component\Form\FormInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * A handler's refusal of a claim / a request of an artist page (ArtistClaimRefused) as an error on the form field it
 * is about - the form then answers 422 (docs/features/artists/README.md "P6").
 */
final class ArtistClaimFormErrors
{
    /**
     * @param FormInterface<ArtistClaimFormData> $form
     */
    public static function add(FormInterface $form, ArtistClaimRefused $refused, TranslatorInterface $translator): void
    {
        $field = match ($refused->reason) {
            ArtistClaimRefused::NOTE_REQUIRED, ArtistClaimRefused::NOTE_TOO_LONG => 'note',
            ArtistClaimRefused::PROOF_URL_INVALID => 'proofUrl',
            ArtistClaimRefused::NAME_REQUIRED, ArtistClaimRefused::NAME_TOO_LONG => 'name',
            default => null,
        };

        $error = new FormError($translator->trans($refused->reason, ['%limit%' => ArtistClaim::MAX_PENDING_PER_PLAYER]));

        if ($field !== null && $form->has($field)) {
            $form->get($field)->addError($error);

            return;
        }

        $form->addError($error);
    }
}
